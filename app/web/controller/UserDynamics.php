<?php

declare(strict_types=1);

namespace app\web\controller;

use app\common\model\User;
use app\common\service\ConfigService;
use app\common\service\social\FeedService;
use app\common\service\UserAuthService;
use app\common\util\ThemeRenderer;
use think\App;
use think\Response;

/**
 * 前台会员中心「我的动态」（阶段 19「运维支撑与合规收尾」计划任务包
 * 19U「前台会员中心」，对齐总表 P1-1，v10 事实：`User::dynamics()`——同
 * `notify()`，v10 本身是空壳页面，v11 顺手聚合首屏数据，同
 * `GET /api/feed/me` 同源）。
 */
final class UserDynamics extends MemberPageController
{
    public function __construct(
        App $app,
        UserAuthService $userAuthService,
        ConfigService $configService,
        private readonly FeedService $feedService,
    ) {
        parent::__construct($app, $userAuthService, $configService);
    }

    public function dynamics(): Response
    {
        $guard = $this->requireLogin();
        if ($guard instanceof Response) {
            return $guard;
        }

        /** @var User $user */
        $user = $guard;

        $cursor = $this->request->get('cursor') !== null ? (int) $this->request->get('cursor') : null;
        $limit  = $this->request->get('limit')  !== null ? (int) $this->request->get('limit') : null;

        $data             = $this->baseEnvelope();
        $data['dynamics'] = $this->feedService->myTimeline($user->id, $cursor, $limit);

        return ThemeRenderer::render($this->app, 'user/dynamics', $data);
    }
}
