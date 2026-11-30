<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\social\ShareService;
use app\common\util\ApiResponse;
use app\common\validate\ShareLogAdminListValidate;
use app\common\validate\ShareLogIdsValidate;
use think\App;
use think\Response;

/**
 * 后台分享日志只读列表（docs/contracts/openapi.yaml admin-share 标签，
 * 阶段 9「互动与社交」计划任务包 9C），权限点 `share.read`。只做「校验
 * 形状 → 调用 Service → 出参」，业务规则全部在
 * `app\common\service\social\ShareService`。
 *
 * 列表出现登记之外的查询键一律 422（同 `admin\controller\Gbook::index()`
 * 既定写法）。
 */
final class ShareLog extends BaseController
{
    private const LIST_KNOWN_KEYS = ['mid' => true, 'rid' => true, 'platform' => true, 'user_id' => true, 'page' => true, 'per_page' => true];

    public function __construct(App $app, private readonly ShareService $shareService)
    {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, ShareLogAdminListValidate::class);

        if (array_diff_key($query, self::LIST_KNOWN_KEYS) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $result = $this->shareService->adminList($query);

        return ApiResponse::paginated($result['items'], $result['page'], $result['per_page'], $result['total'], (string) $this->request->traceId);
    }

    public function destroy(): Response
    {
        $data   = (array) $this->request->delete();
        $hasIds = array_key_exists('ids', $data);
        $hasAll = array_key_exists('all', $data);

        if ($hasIds === $hasAll) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if ($hasIds) {
            if (array_diff_key($data, ['ids' => true]) !== []) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $this->validate($data, ShareLogIdsValidate::class);
            $deleted = $this->shareService->adminDelete(array_map('intval', (array) $data['ids']));
        } else {
            if (!is_bool($data['all']) || $data['all'] !== true || array_diff_key($data, ['all' => true, 'mid' => true, 'rid' => true, 'platform' => true, 'user_id' => true]) !== []) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $filters = array_intersect_key($data, ['mid' => true, 'rid' => true, 'platform' => true, 'user_id' => true]);
            $this->validate($filters, ShareLogAdminListValidate::class);
            $deleted = $this->shareService->adminDelete([], true, $filters);
        }

        return ApiResponse::ok(['deleted' => $deleted], (string) $this->request->traceId);
    }
}
