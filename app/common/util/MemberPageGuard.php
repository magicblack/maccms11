<?php

declare(strict_types=1);

namespace app\common\util;

use app\common\model\User;
use app\common\service\UserAuthService;
use app\Request;
use think\Response;

/**
 * 前台会员中心页面的登录门闸（阶段 19「运维支撑与合规收尾」计划任务包
 * 19U「前台会员中心」，v10 事实：`app\index\controller\User::__construct()`
 * 里的 `$guestAllowedActions` 判断——未登录访问需要登录的会员页一律
 * `redirect(url('user/login'))`）。
 *
 * 登录态判断走 `UserAuthService::resolvePageUser()`：先认与内容页（`Vod`/
 * `Down` 等）同一套的 `Authorization: Bearer` token，请求没带 Bearer 时再读
 * 登录/注册额外下发的页面 Cookie（`MemberPageCookie`，值与 Bearer 是同一个
 * token、同一份 Valkey 记录）——会员页可以在地址栏直接打开/刷新/从外链
 * 进入，这与 v10 的 Cookie 登录态一致。不是 PHP 原生 session；`/api/*`
 * 不读这枚 Cookie（`UserAuth` 中间件仍只认 Bearer）。
 *
 * **与 v10 的差异**：v10 未登录时会额外调用 `model('User')->logout()`
 * 清掉客户端可能残留的登录 Cookie，再跳转。v11 的页面 Cookie 值是不透明
 * token，无效/过期时服务端没有需要清理的会话状态，这里仅剩下跳转这一个
 * 动作（残留的无效 Cookie 到期自然消失，读取时因 Valkey 无对应记录一律
 * 当未登录）。
 *
 * 用法：
 * `php
 * $guard = MemberPageGuard::resolve($this->request, $this->userAuthService);
 * if ($guard instanceof Response) {
 *     return $guard;
 * }
 * // $guard 此时是 User
 * `
 */
final class MemberPageGuard
{
    /** 未登录时的跳转目标，同 v10 `url('user/login')`。 */
    public const LOGIN_PATH = '/user/login';

    public static function resolve(Request $request, UserAuthService $userAuthService): User|Response
    {
        if ($request->themeDesignPreview !== null && $request->themeDesignPreview !== '') {
            return self::previewUser();
        }

        $user = $userAuthService->resolvePageUser($request);

        if ($user === null) {
            return redirect(self::LOGIN_PATH);
        }

        return $user;
    }

    /** 主题设计器预览：未登录也渲染会员 PB 页，避免 302 到登录页丢掉 td_* 参数后回退 JSON。 */
    private static function previewUser(): User
    {
        /** @var \app\Request $request */
        $request = request();
        $mode    = MemberPreviewMock::requestMode($request);
        if ($mode === 'guest') {
            $stub = new User();
            $stub->setAttrs([
                'id'             => 0,
                'name'           => 'guest',
                'nick_name'      => '访客',
                'qq'             => '',
                'email'          => '',
                'phone'          => '',
                'status'         => 1,
                'points'         => 0,
                'invite_code'    => '',
                'portrait'       => '',
                'portrait_thumb' => '',
                'vip_end_at'     => null,
            ]);

            return $stub;
        }

        $isVip = $mode === 'vip';
        /** @var User|null $user */
        $user = User::where('status', 1)->order('id', 'asc')->find();
        if ($user instanceof User) {
            if ($isVip) {
                $user->set('vip_end_at', date('Y-m-d H:i:s', time() + 86400 * 30));
            }

            return $user;
        }

        $stub = new User();
        $stub->setAttrs([
            'id'             => 900000001,
            'name'           => 'preview',
            'nick_name'      => $isVip ? '预览VIP会员' : '预览会员',
            'qq'             => '',
            'email'          => '',
            'phone'          => '',
            'status'         => 1,
            'points'         => 0,
            'invite_code'    => '',
            'portrait'       => '',
            'portrait_thumb' => '',
            'vip_end_at'     => $isVip ? date('Y-m-d H:i:s', time() + 86400 * 30) : null,
        ]);

        return $stub;
    }
}
