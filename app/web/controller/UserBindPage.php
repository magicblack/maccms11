<?php

declare(strict_types=1);

namespace app\web\controller;

use app\common\model\User;
use app\common\util\ThemeRenderer;
use think\Response;

/**
 * 前台会员中心「绑定/解绑手机号、邮箱」页面壳（阶段 19「运维支撑与合规
 * 收尾」计划任务包 19U「前台会员中心」B 段，v10 事实：`User::bind()`/
 * `unbind()` 的 GET 分支）。实际发码/校验绑定/解绑走本包新增的
 * `POST /api/user/bind/send-code`/`POST /api/user/bind`/
 * `POST /api/user/unbind`（`app\common\service\UserBindService`），
 * 本类只判断登录态、回显当前绑定状态供页面决定展示哪个表单。
 */
final class UserBindPage extends MemberPageController
{
    /**
     * `GET /user/bind?ac=phone|email`（默认 `email`，同 v10）：
     * `bind_readonly` = 该渠道当前是否已绑定——v10 用这个字段判断"是否
     * 已经绑定过，需要先走解绑流程"（模板层面的展示决策，本类只给出
     * 判断依据，不代为决定要不要阻止提交，真正的占用/重复绑定判断在
     * `UserBindService::sendCode()`/`bind()`）。
     */
    public function bind(): Response
    {
        $guard = $this->requireLogin();
        if ($guard instanceof Response) {
            return $guard;
        }

        /** @var User $user */
        $user = $guard;

        $ac = (string) $this->request->get('ac', 'email');
        $ac = $ac === 'phone' ? 'phone' : 'email';

        $data                  = $this->baseEnvelope();
        $data['ac']            = $ac;
        $data['bind_readonly'] = $ac === 'email' ? $user->email !== '' : $user->phone !== '';
        $data['phone']         = (string) $user->phone;
        $data['email']         = (string) $user->email;

        return ThemeRenderer::render($this->app, 'user/bind', $data);
    }

    /** `GET /user/unbind?ac=phone|email`：同上，只回显当前绑定状态。 */
    public function unbind(): Response
    {
        $guard = $this->requireLogin();
        if ($guard instanceof Response) {
            return $guard;
        }

        /** @var User $user */
        $user = $guard;

        $ac = (string) $this->request->get('ac', 'email');
        $ac = $ac === 'phone' ? 'phone' : 'email';

        $data          = $this->baseEnvelope();
        $data['ac']    = $ac;
        $data['phone'] = (string) $user->phone;
        $data['email'] = (string) $user->email;

        return ThemeRenderer::render($this->app, 'user/unbind', $data);
    }
}
