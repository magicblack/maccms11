<?php

declare(strict_types=1);

namespace app\web\controller;

use app\common\model\User;
use app\common\service\ConfigService;
use app\common\service\sign\SignInService;
use app\common\service\UserAuthService;
use app\common\util\ThemeRenderer;
use think\App;
use think\Response;

/**
 * 前台会员中心「每日签到」（阶段 19「运维支撑与合规收尾」计划任务包
 * 19U「前台会员中心」，对齐总表 P1-1，v10 事实：`User::checkin()`）。
 * 签到状态聚合 `SignInService::info()`（签到状态/连签天数/本月日历/
 * 里程碑，与 `GET /api/sign/info` 同源）；实际签到动作走既有
 * `POST /api/sign/checkin`，不在这里重复实现。
 */
final class UserCheckin extends MemberPageController
{
    public function __construct(
        App $app,
        UserAuthService $userAuthService,
        ConfigService $configService,
        private readonly SignInService $signInService,
    ) {
        parent::__construct($app, $userAuthService, $configService);
    }

    public function checkin(): Response
    {
        // ：游客可进（v10 `guestAllowedGetActions` 含 `checkin`）：不给 `sign`，模板走「登录后签到 / 登录后查看签到里程碑」分支
        $user = $this->optionalLogin();
        $data = $this->baseEnvelope();
        if ($user !== null) {
            $data['sign'] = $this->signInService->info($user->id);
        }

        return ThemeRenderer::render($this->app, 'user/checkin', $data);
    }
}
