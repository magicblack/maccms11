<?php

declare(strict_types=1);

namespace app\web\controller;

use app\common\model\User;
use app\common\service\ConfigService;
use app\common\service\UserAuthService;
use app\common\service\UserInviteService;
use app\common\util\ThemeRenderer;
use think\App;
use think\Response;

/**
 * 前台会员中心「邀请推广」「下线奖励」（阶段 19「运维支撑与合规收尾」
 * 计划任务包 19U「前台会员中心」，对齐总表 P1-1，v10 事实：
 * `User::invite()`/`reward()`）。均只读聚合既有 `UserInviteService`——
 * `invite()` 用 `summary()`（邀请码/各级人数/里程碑/积分累计）+
 * `listInvitees(level=1)`（v10 `invite()` 页只展示一级下线，二三级点开
 * 才看，同一份数据），`reward()` 用 `listInvitees()` 按 `level`
 * 查询参数切换一/二/三级（v10 同款 `$param['level']`）。
 */
final class UserInvitePage extends MemberPageController
{
    private const DEFAULT_PER_PAGE = 20;
    private const MAX_PER_PAGE     = 100;

    public function __construct(
        App $app,
        UserAuthService $userAuthService,
        ConfigService $configService,
        private readonly UserInviteService $userInviteService,
    ) {
        parent::__construct($app, $userAuthService, $configService);
    }

    public function invite(): Response
    {
        $guard = $this->requireLogin();
        if ($guard instanceof Response) {
            return $guard;
        }

        /** @var User $user */
        $user = $guard;

        // ：照 v10 `invite()`——一级下线带邀请数与二级列表，另给 `reg?uid=` 推广链接（站点地址取本次请求）。
        $data             = $this->baseEnvelope();
        $data['summary']  = $this->userInviteService->summary($user);
        $data['invitees'] = $this->userInviteService->invitePageList($user, $this->page(), $this->perPage());
        $data['site_url'] = $this->request->domain();
        $data['user_id']  = $user->id;

        return ThemeRenderer::render($this->app, 'user/invite', $data);
    }

    public function reward(): Response
    {
        $guard = $this->requireLogin();
        if ($guard instanceof Response) {
            return $guard;
        }

        /** @var User $user */
        $user = $guard;

        $level = (int) $this->request->get('level', 1);
        if (!in_array($level, [1, 2, 3], true)) {
            $level = 1;
        }

        // ：v10 `reward()` 的 `limit<20 → 20`。
        $limit            = min(self::MAX_PER_PAGE, max(self::DEFAULT_PER_PAGE, (int) $this->request->get('limit', self::DEFAULT_PER_PAGE)));
        $data             = $this->baseEnvelope();
        $data['level']    = $level;
        $data['invitees'] = $this->userInviteService->pageInvitees($user, $level, $this->page(), $limit);

        return ThemeRenderer::render($this->app, 'user/reward', $data);
    }

    private function page(): int
    {
        return max(1, (int) $this->request->get('page', 1));
    }

    private function perPage(): int
    {
        // v10 `invite()` 读 `limit`，`<1 → 20`。
        $limit = (int) $this->request->get('limit', self::DEFAULT_PER_PAGE);

        return min(self::MAX_PER_PAGE, $limit < 1 ? self::DEFAULT_PER_PAGE : $limit);
    }
}
