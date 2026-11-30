<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\VisitAdminService;
use app\common\util\ApiResponse;
use app\common\util\BatchDeleteTarget;
use app\common\validate\AdminVisitListValidate;
use think\App;
use think\Response;

/**
 * 后台来路访问记录。权限点
 * `visit.read`（列表）、`visit.delete`（删除）。
 */
final class Visit extends BaseController
{
    public function __construct(App $app, private readonly VisitAdminService $visitService)
    {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, AdminVisitListValidate::class);

        if (array_diff_key($query, ['user_id' => true, 'days' => true, 'referer' => true, 'page' => true, 'per_page' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $result = $this->visitService->list($query);

        return ApiResponse::paginated($result['items'], $result['page'], $result['per_page'], $result['total'], (string) $this->request->traceId);
    }

    public function destroy(): Response
    {
        $deleted = $this->visitService->delete(BatchDeleteTarget::parse((array) $this->request->delete()));

        return ApiResponse::ok(['deleted' => $deleted], (string) $this->request->traceId);
    }
}
