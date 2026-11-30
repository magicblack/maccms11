<?php

declare(strict_types=1);

namespace app\web\controller;

use app\BaseController;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\service\LiveCategoryPublicService;
use app\common\service\LivePublicService;
use app\common\service\PageCacheInvalidator;
use app\common\service\PageCacheService;
use app\common\service\UrlRuleService;
use app\common\util\PageCacheGate;
use app\common\util\ThemeRenderer;
use app\common\validate\LivePublicListValidate;
use think\App;
use think\exception\HttpException;
use think\exception\ValidateException;
use think\Response;

/**
 * 前台直播详情页/列表页（docs/contracts/theme-data.md「直播详情页」「直播
 * 列表页」，详情页见阶段 4D「前台与计数」计划，列表页见阶段 19「前台内容
 * 列表页」计划任务包 19T，对齐总表 P1-2）。
 *
 * 路由 `/live/{id}`（默认语言，不带前缀）与 `/{lang}/live/{id}`——带
 * `:lang` 前缀的路由仍然存在（5 个页面统一要求），但 `live` 不支持多语言
 * （见 `LivePublicService` 类注释），`:lang` 段只影响 URL 与
 * `page.canonical`/`alternates` 的展现，不影响返回的 `live` 数据本身
 * （所有语言前缀下数据相同）。规范 11.2：未启用的语言前缀 404，不做静默
 * 回退。数据与 `GET /api/lives/{id}` 同源（同一个 `LivePublicService`），
 * 主题模板未落地时由 `ThemeRenderer` 以 JSON 输出同一份数据。
 *
 * **`page.canonical`/`page.alternates` 改走 `UrlRuleService`（阶段 19
 * 「伪静态路由引擎」设计批次四验收返工第二轮，2026-09-25）**：内容路径段
 * 改用 `UrlRuleService::build('live', …)` 按当前 `url_rule.live` 规则
 * 生成，不再硬编码字面路径——理由与一致性回归见 `Vod` 控制器类文档同一节。
 *
 * **`index()`（19T 新增）**：路由 `/live`（默认语言）与 `/{lang}/live`，
 * `:lang` 段同上——只影响 URL 展现，`LivePublicService::list()` 不支持
 * 多语言（无 `$lang` 参数）。数据与 `GET /api/lives` 同源，筛选
 * （`cate_id`）/分页参数与校验规则复用既有 `LivePublicListValidate`，不
 * 新写一套查询。地址/页面缓存做法均同 `Actor::index()`（见该类文档）。
 * **验证码墙（照 v10 v11 验收返工，2026-09-25）**：v10 `topic`/`live`
 * 各自独立的 `index()` 源码里没有调用 `check_show()`，与 actor/role/
 * website 落到 `show()`/`mac_label_type()` 分支才挂验证码墙不是同一件
 * 事——19T 首版曾统一施加，验收返工按 v10 原样改回：本方法不接验证码墙，
 * 不注入 `ContentListGateService`，不解析 `verify_token`；详情见 `Topic`
 * 控制器类文档同一节。**失效**：请求带 `cate_id` 筛选时登记
 * `PageCacheInvalidator::categoryTag('live', $cateId)`（同 `show()` 既有
 * 处置，`live` 分类是 `cate_id`）；不带 `cate_id` 的结果依赖
 * `ttl_category`（出厂 3600 秒）兜底过期。
 *
 * **分类标签与选台器**：列表页没传 `cate_id` 时取第一个启用分类
 * （v10 `live-show.js` 默认选中第一个），每页 48（v10 `data-page-size`），频道按分类内 `sort DESC, id ASC`；播放页带上
 * 频道所在分类的标签与同分类频道（100 条，v10 选台器 `limit=100`）。v10 的标签切换是纯前端请求，这里服务端渲染（偏离类别 1，
 * 可缓存、可收录），结果相同。
 */
final class Live extends BaseController
{
    /** @var array<int, string> */
    private const LIST_QUERY_KEYS = ['cate_id', 'page', 'per_page'];

    /** v10 `live/show.html` 的 `data-page-size`。 */
    private const LIST_SIZE = 48;

    /** v10 `live-play.js` 选台器 `limit=100`。 */
    private const PICKER_SIZE = 100;

    public function __construct(
        App $app,
        private readonly LivePublicService $livePublicService,
        private readonly ConfigService $configService,
        private readonly PageCacheService $pageCacheService,
        private readonly UrlRuleService $urlRuleService,
        private readonly LiveCategoryPublicService $liveCategoryPublicService,
    ) {
        parent::__construct($app);
    }

    public function show(int $id, string $lang = ''): Response
    {
        $activeLang = $this->resolveLang($lang);

        // 本页不读取任何登录态/身份信息，恒按游客身份缓存；`live` 的分类列
        // 是 `cate_id`（同 `PageCacheInvalidator` 类文档「标签体系」一节，
        // `<domain>` 传 `live`）。真正的查库（`webDetail()`）留在闭包里，
        // 只在缓存未命中时才执行，见 `PageCacheGate` 类文档「`$render` 必须
        // 包含整条数据查询链路」。
        return PageCacheGate::remember(
            $this->app,
            $this->pageCacheService,
            $activeLang,
            '/live/' . $id,
            'detail',
            [],
            false,
            function () use ($id, $activeLang): array {
                $live = $this->livePublicService->webDetail($id);
                if ($live === null) {
                    abort(404);
                }

                // abort() 之后必抛异常终止请求，运行时到不了这里，但 helper.php
                // 里的声明没有 `@return never`，PHPStan 无法据此收窄类型，显式
                // 标注（同 Type::show() 既有写法）。
                /** @var array<string, mixed> $live */
                $defaultLang = (string) $this->configService->get('lang')['default'];
                $rawAlias    = isset($live['en']) && is_string($live['en']) ? $live['en'] : null;
                $contentPath = $this->urlRuleService->build('live', [
                    'id' => $id,
                    'en' => $this->urlRuleService->resolveAlias('live', $id, $rawAlias),
                ]);
                $canonical = $activeLang === $defaultLang ? $contentPath : '/' . $activeLang . $contentPath;

                $data = [
                    'site' => [
                        'name'          => (string) $this->configService->get('site')['name'],
                        'default_lang'  => $defaultLang,
                        'enabled_langs' => (array) $this->configService->get('lang')['enabled'],
                    ],
                    'lang' => $activeLang,
                    'page' => [
                        'canonical' => $canonical,
                        // `live` 不支持多语言：唯一存在的语种就是默认语言。
                        'alternates' => [['lang' => $defaultLang, 'href' => $contentPath]],
                    ],
                    'trace_id' => (string) $this->request->traceId,
                    'live'     => $live,
                    // ：直播分类不能占用 `categories`——那是页头/全部菜单/页脚共用的内容分类树（ThemeRenderer 缺省补齐）。
                    'live_categories' => $this->categories(),
                    // 选台器：同分类频道（v10 `live-play.js` `get_list?cate_id=&limit=100&orderby=sort`）。
                    'channels' => $this->livePublicService->list(['cate_id' => (int) $live['cate_id'], 'per_page' => self::PICKER_SIZE])['items'],
                ];

                return [
                    'response' => ThemeRenderer::render($this->app, 'live/detail', $data),
                    'tags'     => [
                        PageCacheInvalidator::contentTag('live', $id),
                        PageCacheInvalidator::categoryTag('live', (int) $live['cate_id']),
                        PageCacheInvalidator::HOME_TAG,
                    ],
                ];
            },
        );
    }

    public function index(string $lang = ''): Response
    {
        $activeLang = $this->resolveLang($lang);

        /** @var array<string, mixed> $rawQuery */
        $rawQuery = $this->request->get();

        try {
            $this->validate($rawQuery, LivePublicListValidate::class);
        } catch (ValidateException) {
            throw new HttpException(422);
        }

        $defaultLang = (string) $this->configService->get('lang')['default'];
        $queryString = $this->buildListQueryString($rawQuery);
        $path        = $activeLang  === $defaultLang ? '/live' : '/' . $activeLang . '/live';
        $canonical   = $queryString === '' ? $path : $path . '?' . $queryString;

        return PageCacheGate::remember(
            $this->app,
            $this->pageCacheService,
            $activeLang,
            '/live',
            'category',
            self::LIST_QUERY_KEYS,
            false,
            function () use ($rawQuery, $activeLang, $canonical, $defaultLang): array {
                $categories = $this->categories();
                // v10 `live-show.js`：没选分类时用第一个分类，每页 48。
                $query = $rawQuery;
                if (!array_key_exists('cate_id', $query) && $categories !== []) {
                    $query['cate_id'] = $categories[0]['id'];
                }
                $query += ['per_page' => self::LIST_SIZE];
                $cateId = array_key_exists('cate_id', $query) ? (int) $query['cate_id'] : 0;
                try {
                    $result = $this->livePublicService->list($query);
                } catch (ApiException $e) {
                    throw new HttpException($e->code()->httpStatus());
                }

                $defaultQueryString = $this->buildListQueryString($rawQuery);
                $defaultHref        = $defaultQueryString === '' ? '/live' : '/live?' . $defaultQueryString;

                $data = [
                    'site' => [
                        'name'          => (string) $this->configService->get('site')['name'],
                        'default_lang'  => $defaultLang,
                        'enabled_langs' => (array) $this->configService->get('lang')['enabled'],
                    ],
                    'lang' => $activeLang,
                    'page' => [
                        'canonical' => $canonical,
                        // `live` 不支持多语言：唯一存在的语种就是默认语言
                        // （同 `show()` 既有处置）。
                        'alternates' => [['lang' => $defaultLang, 'href' => $defaultHref]],
                    ],
                    'trace_id'        => (string) $this->request->traceId,
                    'live_categories' => $categories,
                    'cate_id'         => $cateId,
                    'items'           => $result['items'],
                    'pagination'      => [
                        'page'        => $result['page'],
                        'per_page'    => $result['per_page'],
                        'total'       => $result['total'],
                        'total_pages' => $result['per_page'] > 0 ? (int) ceil($result['total'] / $result['per_page']) : 0,
                    ],
                ];

                $tags = [];
                if ($cateId > 0) {
                    $tags[] = PageCacheInvalidator::categoryTag('live', $cateId);
                }

                return [
                    'response' => ThemeRenderer::render($this->app, 'live/index', $data),
                    'tags'     => $tags,
                ];
            },
        );
    }

    /**
     * 启用的直播分类（`sort ASC, id ASC`，同 v10 `api.php/live/get_category`）。
     *
     * @return array<int, array<string, mixed>>
     */
    private function categories(): array
    {
        return $this->liveCategoryPublicService->list(['per_page' => 100])['items'];
    }

    /**
     * @param array<string, mixed> $query
     */
    private function buildListQueryString(array $query): string
    {
        $filtered = [];
        foreach (self::LIST_QUERY_KEYS as $key) {
            if (array_key_exists($key, $query) && $query[$key] !== '' && $query[$key] !== null) {
                $filtered[$key] = $query[$key];
            }
        }
        ksort($filtered);

        return http_build_query($filtered);
    }

    private function resolveLang(string $lang): string
    {
        $enabledLangs = (array) $this->configService->get('lang')['enabled'];
        $defaultLang  = (string) $this->configService->get('lang')['default'];

        if ($lang !== '' && !in_array($lang, $enabledLangs, true)) {
            abort(404);
        }

        return $lang === '' ? $defaultLang : $lang;
    }
}
