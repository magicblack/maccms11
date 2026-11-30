<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\Admin;
use app\common\service\PageCacheInvalidator;
use app\common\service\seo\StaticWarmTaskService;
use app\common\util\ApiResponse;
use app\common\validate\AdminStaticBuildValidate;
use app\common\validate\Pagination;
use think\App;
use think\Response;

/**
 * 页面缓存清除 + 预热（docs/contracts/openapi.yaml admin-page-cache 标签，
 * 阶段 14「SEO、静态化、多域名」计划任务包 14B「清除」+ 阶段 18「部署
 * 编排」计划任务包 18U「静态生成」「预热」，v11 取舍 2）。
 *
 * `purge()` 只做「校验请求体形状 → 调用 `PageCacheInvalidator` →
 * ApiResponse」——按标签精确清除还是全量清除全在该 Service，本类不含
 * 任何业务判断；`warm()`/`warmIndex()`/`warmShow()` 同理，业务逻辑全在
 * `app\common\service\seo\StaticWarmTaskService`（写法照抄 12D
 * `app\admin\controller\Database`「登记任务 + 轮询」的既定范式）。两组
 * 方法收在同一个控制器：`purge`（清空）与 `warm`（填充）是同一个
 * `page-cache` 资源上方向相反的两个动作，不新开顶层资源。
 */
final class PageCache extends BaseController
{
    public function __construct(
        App $app,
        private readonly PageCacheInvalidator $pageCacheInvalidator,
        private readonly StaticWarmTaskService $staticWarmTaskService,
    ) {
        parent::__construct($app);
    }

    /**
     * 请求体恰好二选一：`{"tags": ["content:vod:1", ...]}`（按标签，`tags`
     * 必须是非空字符串数组，元素不能是空串）或 `{"all": true}`（全量）。
     * 两者都不传、都传、`tags` 为空数组、`all` 不是 `true`（如 `all: false`）
     * 一律 422 `validation_failed`；未登记的查询键同样 422（本端点不接受
     * 任何查询参数）。
     */
    public function purge(): Response
    {
        $query = $this->request->get();
        if ($query !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $data = (array) $this->request->post();
        if (array_diff_key($data, ['tags' => true, 'all' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $hasTags = array_key_exists('tags', $data);
        $hasAll  = array_key_exists('all', $data);
        if ($hasTags === $hasAll) {
            // 都没传或都传了，二选一约束不满足。
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if ($hasAll) {
            if ($data['all'] !== true) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }

            $purged = $this->pageCacheInvalidator->purgeAll();

            return ApiResponse::ok(['mode' => 'all', 'purged' => $purged], (string) $this->request->traceId);
        }

        $tags = $data['tags'];
        if (!is_array($tags) || $tags === [] || !array_is_list($tags)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        foreach ($tags as $tag) {
            if (!is_string($tag) || trim($tag) === '') {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        $purged = $this->pageCacheInvalidator->purgeByTags($tags);

        return ApiResponse::ok(['mode' => 'tags', 'tags' => $tags, 'purged' => $purged], (string) $this->request->traceId);
    }

    /**
     * `POST /admin/page-cache/warm`：登记一次预热任务，返回任务详情
     * （`201`），真正的渲染在队列 `static.warm` 里异步执行。
     */
    public function warm(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, AdminStaticBuildValidate::class);

        /** @var Admin $admin */
        $admin = $this->request->authUser;

        /** @var array<int, string>|null $pageTypes */
        $pageTypes = array_key_exists('page_types', $data) ? $data['page_types'] : null;
        /** @var array<int, int>|null $typeIds */
        $typeIds      = array_key_exists('type_ids', $data) ? array_map('intval', (array) $data['type_ids']) : null;
        $forceRefresh = array_key_exists('force_refresh', $data) ? (bool) $data['force_refresh'] : false;
        /** @var array<int, string>|null $devices */
        $devices = array_key_exists('devices', $data) ? $data['devices'] : null;
        /** @var array<int, int>|null $siteIds */
        $siteIds = array_key_exists('site_ids', $data) ? array_map('intval', (array) $data['site_ids']) : null;
        // `AdminStaticBuildValidate` 的 `boolean` 规则是 think-validate 的宽松版（接受 true/false/0/1/'0'/'1'/'true'/'false'），
        // 不能直接 `(bool)` 强转：`(bool) 'false'` 是 true，会把「不限定当日」误变成「只预热当日」。
        $today = array_key_exists('today', $data) && filter_var($data['today'], FILTER_VALIDATE_BOOLEAN);

        // ：分类限定、自定义页名、RSS 变体；页型配对与取值规则在 `registerTask()`。
        /** @var array<int, int>|null $categoryIds */
        $categoryIds = array_key_exists('category_ids', $data) ? array_map('intval', (array) $data['category_ids']) : null;
        /** @var array<int, string>|null $labels */
        $labels = array_key_exists('labels', $data) ? (array) $data['labels'] : null;
        /** @var array<int, string>|null $rssVariants */
        $rssVariants = array_key_exists('rss_variants', $data) ? (array) $data['rss_variants'] : null;

        // ：未生成、影片附带页、接着预热分类页；同样宽松布尔按字面解析。
        $unmade    = array_key_exists('unmade', $data)     && filter_var($data['unmade'], FILTER_VALIDATE_BOOLEAN);
        $thenTypes = array_key_exists('then_types', $data) && filter_var($data['then_types'], FILTER_VALIDATE_BOOLEAN);
        /** @var array<int, string>|null $vodPages */
        $vodPages = array_key_exists('vod_pages', $data) ? (array) $data['vod_pages'] : null;

        $result = $this->staticWarmTaskService->registerTask((int) $admin->id, $pageTypes, $typeIds, $forceRefresh, $devices, $siteIds, $today, $categoryIds, $labels, $rssVariants, $unmade, $vodPages, $thenTypes);

        return ApiResponse::ok($result, (string) $this->request->traceId, 201);
    }

    /**
     * `GET /admin/page-cache/warms`：预热任务列表（分页）。
     */
    public function warmIndex(): Response
    {
        $page    = (int) $this->request->get('page', 1);
        $perPage = (int) $this->request->get('per_page', 20);
        $this->validate(['page' => $page, 'per_page' => $perPage], Pagination::class);

        $result = $this->staticWarmTaskService->list($page, $perPage);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    /**
     * `GET /admin/page-cache/warms/{id}`：任务详情/进度——前端轮询用。
     */
    public function warmShow(int $id): Response
    {
        return ApiResponse::ok($this->staticWarmTaskService->detail($id), (string) $this->request->traceId);
    }
}
