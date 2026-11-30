<?php

declare(strict_types=1);

namespace app\web\controller;

use app\common\model\User;
use app\common\service\ConfigService;
use app\common\service\trade\CardService;
use app\common\service\UserAuthService;
use app\common\util\ThemeRenderer;
use think\App;
use think\Response;

/**
 * 前台会员中心「我的卡密记录」（阶段 19「运维支撑与合规收尾」计划任务包
 * 19U 顺手补， P2-14「我的
 * 卡密记录（`CardService::list()` 已实现但未挂前台路由）」，v10 事实：
 * `User::cards()`）。核销卡密走既有 `POST /api/trade/cards/redeem`，
 * 不在这里重复实现。
 */
final class UserCards extends MemberPageController
{
    private const DEFAULT_PER_PAGE = 20;
    private const MAX_PER_PAGE     = 100;

    public function __construct(
        App $app,
        UserAuthService $userAuthService,
        ConfigService $configService,
        private readonly CardService $cardService,
    ) {
        parent::__construct($app, $userAuthService, $configService);
    }

    public function cards(): Response
    {
        $guard = $this->requireLogin();
        if ($guard instanceof Response) {
            return $guard;
        }

        /** @var User $user */
        $user = $guard;

        $page    = max(1, (int) $this->request->get('page', 1));
        $perPage = min(self::MAX_PER_PAGE, max(1, (int) $this->request->get('per_page', self::DEFAULT_PER_PAGE)));

        $data = $this->baseEnvelope();
        // ：模板分页条要当前页与每页条数（listOwn() 只回 items/total），分页参数本身不变
        $data['cards'] = $this->cardService->listOwn($user->id, $page, $perPage) + ['page' => $page, 'per_page' => $perPage];

        return ThemeRenderer::render($this->app, 'user/cards', $data);
    }
}
