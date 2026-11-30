<?php

declare(strict_types=1);

namespace app\common\service\schedule\action;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\seo\SeoEndpointRegistry;
use app\common\service\seo\SeoPushService;
use app\common\validate\AdminSeoPushBatchValidate;

/**
 * `action_type=seo_push_batch`（对应 v10 `timming.php` 的 `urlsend`：主动
 * 推送 URL 给搜索引擎）。验收方决定第 1 条：直接复用阶段 18S 的
 * `POST /admin/seo-push/batch` 同一 Service 方法
 * （`SeoPushService::registerBatch()`），参数照 v10 `urlsend`（引擎/模块/
 * 今日或全部/条数）逐键对应：`endpoint`（引擎）、`module`（模块）、
 * `scope`（`today`/`all`）、`limit`/`page`（条数与分页）。
 *
 * `assertParam()` 只做**保存时**的形状与白名单校验（不落库触发真实推送）：
 * 复用 `AdminSeoPushBatchValidate` 的形状规则 + `SeoEndpointRegistry`/
 * `SeoPushService::BATCH_MODULES` 两处既有权威清单，不在本类重新维护一份
 * 容易漂移的枚举——与 `registerBatch()` 内部的校验逻辑是同一份来源，只是
 * 提前到保存时执行一次，执行时 `registerBatch()` 还会按同样的规则再校验
 * 一次（纵深防御，同 `CollectRunAction` 的既定思路）。
 */
final class SeoPushBatchAction implements CustomScheduleActionInterface
{
    private const ALLOWED_KEYS = ['endpoint', 'module', 'scope', 'limit', 'page', 'ids', 'all_pages'];

    public function __construct(private readonly SeoPushService $seoPushService)
    {
    }

    public function assertParam(array $raw): array
    {
        foreach (array_keys($raw) as $key) {
            if (!in_array($key, self::ALLOWED_KEYS, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        $validate = new AdminSeoPushBatchValidate();
        if (!$validate->check($raw)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $endpoint = (string) ($raw['endpoint'] ?? '');
        if (!SeoEndpointRegistry::isRegistered($endpoint)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $module = (string) ($raw['module'] ?? '');
        if (!in_array($module, SeoPushService::BATCH_MODULES, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $scope = (string) ($raw['scope'] ?? 'all');
        if (!in_array($scope, SeoPushService::BATCH_SCOPES, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $limit = array_key_exists('limit', $raw) ? (int) $raw['limit'] : 100;
        $page  = array_key_exists('page', $raw) ? (int) $raw['page'] : 1;

        // ：照 v10 定时任务递归推完全部页，不传时默认 true。
        $allPages = array_key_exists('all_pages', $raw) ? $raw['all_pages'] : true;
        if (!is_bool($allPages)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $param = ['endpoint' => $endpoint, 'module' => $module, 'scope' => $scope, 'limit' => $limit, 'page' => $page, 'all_pages' => $allPages];
        // ：v10 `Urlsend::data()` 的 `ids`（指定 id 推送）。
        if (array_key_exists('ids', $raw)) {
            $ids = $raw['ids'];
            if (!is_array($ids) || $ids === [] || !array_is_list($ids) || count($ids) > 1000) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            foreach ($ids as $id) {
                if (!is_int($id) || $id < 1) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }
            }
            $param['ids'] = $ids;
        }

        return $param;
    }

    public function execute(array $param): array
    {
        // 自定义定时任务由分发器/看门狗异步触发，没有发起管理员这个概念，
        // adminId 传 null——同 `seo_push_task.admin_id` 允许为空的既有语义
        // （系统自动登记的任务本就没有具体操作人）。
        return $this->seoPushService->registerBatch($param, null);
    }
}
