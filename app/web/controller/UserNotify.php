<?php

declare(strict_types=1);

namespace app\web\controller;

use app\common\model\User;
use app\common\service\ConfigService;
use app\common\service\notify\NotifyService;
use app\common\service\UserAuthService;
use app\common\util\ThemeRenderer;
use think\App;
use think\Response;

/**
 * 前台会员中心「站内消息」（阶段 19「运维支撑与合规收尾」计划任务包
 * 19U「前台会员中心」，对齐总表 P1-1，v10 事实：`User::notify()`——v10
 * 本身是空壳页面，「Push 开关由前端 API 拉取」，v11 顺手把首屏列表也
 * 服务端聚合，同 `GET /api/notifications` 同源）。已读/全部已读走既有
 * `POST /api/notifications/{id}/read`/`read-all`，不在这里重复实现。
 */
final class UserNotify extends MemberPageController
{
    private const DEFAULT_PER_PAGE = 20;
    private const MAX_PER_PAGE     = 100;

    public function __construct(
        App $app,
        UserAuthService $userAuthService,
        ConfigService $configService,
        private readonly NotifyService $notifyService,
    ) {
        parent::__construct($app, $userAuthService, $configService);
    }

    public function notify(): Response
    {
        $guard = $this->requireLogin();
        if ($guard instanceof Response) {
            return $guard;
        }

        /** @var User $user */
        $user = $guard;

        $query = [
            'page'     => max(1, (int) $this->request->get('page', 1)),
            'per_page' => min(self::MAX_PER_PAGE, max(1, (int) $this->request->get('per_page', self::DEFAULT_PER_PAGE))),
        ];
        if ((int) $this->request->get('unread', 0) === 1) {
            $query['unread'] = 1;
        }
        $notifyType = trim((string) $this->request->get('type', ''));
        if ($notifyType !== '') {
            $query['type'] = $notifyType;
        }

        $data                = $this->baseEnvelope();
        $notify              = $this->callServiceOrAbort(fn () => $this->notifyService->list($user, $query));
        $data['notify']      = $notify;
        $data['list']        = $notify['items'];
        $data['notify_type'] = $notifyType;

        return ThemeRenderer::render($this->app, 'user/notify', $data);
    }
}
