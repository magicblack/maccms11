<?php

declare(strict_types=1);

namespace app\web\controller;

use app\common\model\User;
use app\common\service\ConfigService;
use app\common\service\UserAuthService;
use app\common\service\UserProfileService;
use app\common\util\AuthExternalDivert;
use app\common\util\ThemeRenderer;
use think\App;
use think\Response;

/**
 * 前台会员中心首页 + 资料页（阶段 19「运维支撑与合规收尾」计划任务包
 * 19U「前台会员中心」，对齐总表 P1-1，v10 事实：`User::index()`/
 * `info()`）。业务数据来自既有 `UserProfileService::summary()`（同
 * `GET /api/auth/me` 的扩展字段），本类只做聚合与渲染，资料修改本身
 * 走既有 `PUT /api/user/profile`/`PUT /api/user/password`，不在这里
 * 重复实现。
 *
 * `index()`/`info()` 两个 v10 页面在 v11 展示同一份数据（v10 `index()`
 * 本身也只是渲染 `user/index` 模板、不做任何独立于 `info()` 的聚合），
 * 差异只在模板文件名，数据契约一致。
 */
final class UserInfo extends MemberPageController
{
    public function __construct(
        App $app,
        UserAuthService $userAuthService,
        ConfigService $configService,
        private readonly UserProfileService $profileService,
    ) {
        parent::__construct($app, $userAuthService, $configService);
    }

    public function index(): Response
    {
        $divert = AuthExternalDivert::redirectOrNull($this->configService);
        if ($divert !== null) {
            return $divert;
        }

        // ：v10 `guestAllowedActions` 含 `index`——游客 200，模板走「会员专享权益」游客分支（不给 `user`）。
        if ($this->userAuthService->resolvePageUser($this->request) === null) {
            return ThemeRenderer::render($this->app, 'user/index', $this->baseEnvelope());
        }

        return $this->render('user/index');
    }

    public function info(): Response
    {
        return $this->render('user/info');
    }

    /** `index.php/user/ajax_info`：基本资料片段，数据同 `/user/info`；游客跳登录页。 */
    public function ajaxInfo(): Response
    {
        return $this->render('user/ajax_info');
    }

    private function render(string $template): Response
    {
        $guard = $this->requireLogin();
        if ($guard instanceof Response) {
            return $guard;
        }

        /** @var User $user */
        $user = $guard;

        $data         = $this->baseEnvelope();
        $data['user'] = array_merge([
            'id'        => $user->id,
            'name'      => $user->name,
            'nick_name' => $user->nick_name,
            'qq'        => (string) $user->qq,
            'email'     => $user->email,
            'phone'     => $user->phone,
            'question'  => (string) $user->question,
        ], $this->profileService->summary($user), $this->profileService->loginInfo($user));
        // v10 `ajax_info.html:67-70`：`invite_visit_points>0` 时显示 `user/visit?uid=` 访问推广链接。
        $data['visit_link'] = (int) $this->configService->get('invite')['invite_visit_points'] > 0
            ? $this->request->domain() . '/user/visit?uid=' . $user->id
            : '';

        return ThemeRenderer::render($this->app, $template, $data);
    }
}
