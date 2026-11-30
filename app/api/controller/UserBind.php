<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\model\User;
use app\common\service\UserBindService;
use app\common\util\ApiResponse;
use think\App;
use think\Response;

/**
 * 绑定/解绑手机号、邮箱（阶段 19「运维支撑与合规收尾」计划任务包 19U
 * 「前台会员中心」B 段，`docs/contracts/openapi.yaml` `api-user` 标签
 * 「绑定/解绑」一节）。只做「校验形状 → 调用 Service → 出参」，业务
 * 规则全部在 `app\common\service\UserBindService`。
 */
final class UserBind extends BaseController
{
    public function __construct(App $app, private readonly UserBindService $bindService)
    {
        parent::__construct($app);
    }

    /**
     * `POST /api/user/bind/send-code`：`{channel: phone|email, target: string}`。
     */
    public function sendCode(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, [
            'channel' => 'require|string|in:phone,email',
            'target'  => 'require|string|max:120',
        ]);

        $this->bindService->sendCode($this->authUser(), (string) $data['channel'], (string) $data['target']);

        return ApiResponse::ok((object) [], (string) $this->request->traceId);
    }

    /**
     * `POST /api/user/bind`：`{channel, target, code, password}`——
     * `password` 是会员当前密码，同 v10 HEAD `bind()`：先校验密码、再
     * 校验验证码（`UserBindService` 类文档「v10 事实核实」第 2 条）。
     */
    public function bind(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, [
            'channel'  => 'require|string|in:phone,email',
            'target'   => 'require|string|max:120',
            'code'     => 'require|string|max:20',
            'password' => 'require|string',
        ]);

        $this->bindService->bind(
            $this->authUser(),
            (string) $data['channel'],
            (string) $data['target'],
            (string) $data['code'],
            (string) $data['password'],
        );

        return ApiResponse::ok((object) [], (string) $this->request->traceId);
    }

    /**
     * `POST /api/user/unbind`：`{channel, password}`。同 v10 HEAD
     * `unbind()`：先校验 `channel`、再校验密码，不要求验证码
     * （`UserBindService` 类文档「v10 事实核实」第 2、3 条）。
     */
    public function unbind(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, [
            'channel'  => 'require|string|in:phone,email',
            'password' => 'require|string',
        ]);

        $this->bindService->unbind($this->authUser(), (string) $data['channel'], (string) $data['password']);

        return ApiResponse::ok((object) [], (string) $this->request->traceId);
    }

    private function authUser(): User
    {
        /** @var User $user */
        $user = $this->request->authUser;

        return $user;
    }
}
