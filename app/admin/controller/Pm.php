<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\social\PmService;
use app\common\util\ApiResponse;
use app\common\validate\AdminPmIdsValidate;
use app\common\validate\AdminPmListValidate;
use app\common\validate\AdminPmStatusValidate;
use think\App;
use think\Response;

/**
 * 后台私信查看 + 批量删除 + 批量设置状态（docs/contracts/openapi.yaml admin-pm
 * 标签，阶段 9「互动与社交」计划任务包 9E；删除与设置状态为  新增，对应
 * v10 `UserPm::del()`/`field()`）。权限点：只读 `social.read`，删除 `social.delete`，
 * 设置状态 `social.update`。不受软删除标记影响，供排查/审计使用。
 */
final class Pm extends BaseController
{
    public function __construct(App $app, private readonly PmService $pmService)
    {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, AdminPmListValidate::class);

        if (array_diff_key($query, ['from_uid' => true, 'to_uid' => true, 'is_read' => true, 'status' => true, 'page' => true, 'per_page' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $result = $this->pmService->adminList($query);

        return ApiResponse::paginated($result['items'], $result['page'], $result['per_page'], $result['total'], (string) $this->request->traceId);
    }

    /**
     * `DELETE /admin/pm`：`{ids: int[]}` 与 `{all: true}` 二选一
     * （v10 `ids` 或 `all=1`，两者都没有是 `param_err`）。
     */
    public function destroy(): Response
    {
        $data = (array) $this->request->delete();

        if (array_diff_key($data, ['ids' => true, 'all' => true]) !== [] || array_key_exists('ids', $data) === array_key_exists('all', $data)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if (array_key_exists('all', $data)) {
            if ($data['all'] !== true) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $deleted = $this->pmService->adminDelete(null);
        } else {
            $this->validate($data, AdminPmIdsValidate::class);
            $deleted = $this->pmService->adminDelete(array_map('intval', (array) $data['ids']));
        }

        return ApiResponse::ok(['deleted' => $deleted], (string) $this->request->traceId);
    }

    /** `PATCH /admin/pm/status`：`{ids: int[], status: 0|1}`。 */
    public function status(): Response
    {
        $data = (array) $this->request->patch();

        if (array_diff_key($data, ['ids' => true, 'status' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $this->validate($data, AdminPmStatusValidate::class);

        $changed = $this->pmService->adminSetStatus(array_map('intval', (array) $data['ids']), (int) $data['status']);

        return ApiResponse::ok(['changed' => $changed], (string) $this->request->traceId);
    }
}
