<?php

declare(strict_types=1);

namespace app\web\controller;

use app\common\model\User;
use app\common\service\ConfigService;
use app\common\service\social\CommentService;
use app\common\service\social\GbookService;
use app\common\service\UserAuthService;
use app\common\util\ThemeRenderer;
use think\App;
use think\Response;

/**
 * 前台会员中心「我的评论」「我的留言」（阶段 19「运维支撑与合规收尾」
 * 计划任务包 19U 顺手补，
 * P2-14，v10 事实：`User::comment()`/`gbook()`——v10 本身是空壳页面，
 * 也从未提供"跨内容/跨留言板查自己发过的内容"这个查询维度，见
 * `CommentService::listMine()`/`GbookService::listMine()` 类文档「本方法
 * 是新增能力，非复刻」）。发表评论/留言走既有 `POST /api/comments`/
 * `POST /api/gbook`，不在这里重复实现。
 */
final class UserSocialPage extends MemberPageController
{
    private const DEFAULT_PER_PAGE = 20;
    private const MAX_PER_PAGE     = 100;

    public function __construct(
        App $app,
        UserAuthService $userAuthService,
        ConfigService $configService,
        private readonly CommentService $commentService,
        private readonly GbookService $gbookService,
    ) {
        parent::__construct($app, $userAuthService, $configService);
    }

    public function comment(): Response
    {
        $guard = $this->requireLogin();
        if ($guard instanceof Response) {
            return $guard;
        }

        /** @var User $user */
        $user = $guard;

        $data            = $this->baseEnvelope();
        $data['comment'] = $this->commentService->listMine($user, $this->page(), $this->perPage());

        return ThemeRenderer::render($this->app, 'user/comment', $data);
    }

    public function gbook(): Response
    {
        $guard = $this->requireLogin();
        if ($guard instanceof Response) {
            return $guard;
        }

        /** @var User $user */
        $user = $guard;

        $data          = $this->baseEnvelope();
        $data['gbook'] = $this->gbookService->listMine($user, $this->page(), $this->perPage());

        return ThemeRenderer::render($this->app, 'user/gbook', $data);
    }

    private function page(): int
    {
        return max(1, (int) $this->request->get('page', 1));
    }

    private function perPage(): int
    {
        return min(self::MAX_PER_PAGE, max(1, (int) $this->request->get('per_page', self::DEFAULT_PER_PAGE)));
    }
}
