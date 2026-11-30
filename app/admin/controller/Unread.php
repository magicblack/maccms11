<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\Admin;
use app\common\service\admin\AdminUnreadService;
use app\common\util\ApiResponse;
use think\App;
use think\Response;

/**
 * 后台顶栏未读提醒（docs/contracts/openapi.yaml admin-unread 标签，，v10 `Index::unread`）。
 * 只挂 `AdminAuth`、不设权限点（v10 `index/unread` 人人可用）；按权限过滤类别在
 * `app\common\service\admin\AdminUnreadService`。
 */
final class Unread extends BaseController
{
    public function __construct(App $app, private readonly AdminUnreadService $unreadService)
    {
        parent::__construct($app);
    }

    /** `GET /admin/unread`：不接受查询参数。 */
    public function index(): Response
    {
        if ($this->request->get() !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $this->respond($this->unreadService->counts($this->admin()));
    }

    /** `POST /admin/unread/read`：`{kind}`，无该类权限 403。 */
    public function read(): Response
    {
        $data = (array) $this->request->post();
        if (array_keys($data) !== ['kind'] || !is_string($data['kind']) || !in_array($data['kind'], AdminUnreadService::KINDS, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $admin = $this->admin();
        if (!in_array($data['kind'], $this->unreadService->allowedKinds($admin), true)) {
            throw new ApiException(ErrorCode::Forbidden);
        }

        return $this->respond($this->unreadService->markRead($admin, $data['kind']));
    }

    /**
     * `counts` 契约是对象：没有任何可见类别时空数组会被编码成 `[]`，转成对象让它编码成 `{}`。
     *
     * @param array{counts: array<string, int>, total: int} $result
     */
    private function respond(array $result): Response
    {
        return ApiResponse::ok(['counts' => (object) $result['counts'], 'total' => $result['total']], (string) $this->request->traceId);
    }

    private function admin(): Admin
    {
        $admin = $this->request->authUser;
        if (!$admin instanceof Admin) {
            throw new ApiException(ErrorCode::Unauthenticated);
        }

        return $admin;
    }
}
