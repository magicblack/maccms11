<?php

declare(strict_types=1);

namespace app\web\controller;

use app\common\service\ConfigService;
use app\common\service\user\LegacyIndexUserPostService;
use app\common\service\user\LegacyUserService;
use app\common\service\UserAuthService;
use think\App;
use think\Response;

/**
 * v10 前台会员表单的提交地址 `user/<动作>` 与 `index.php/user/<动作>`。
 * 动作名由路由 `append(['action' => …])` 传入。游客可用的动作同 v10 `guestAllowedActions`（`User.php:23`），其余未登录
 * 整页跳 `/user/login`（v10 构造函数同样跳转），主题预览态不给替身会员。业务在 {@see LegacyIndexUserPostService}。
 */
final class UserLegacyPost extends MemberPageController
{
    public function __construct(
        App $app,
        UserAuthService $userAuthService,
        ConfigService $configService,
        private readonly LegacyIndexUserPostService $postService,
        private readonly LegacyUserService $legacyUserService,
    ) {
        parent::__construct($app, $userAuthService, $configService);
    }

    public function handle(string $action): Response
    {
        $request = $this->request;

        $guest = match ($action) {
            // `index.php/user/login` 的 POST 已由 `LegacyIndexAjaxPost` 认领；转换后的模板提交到无前缀的 `/user/login`。
            'login'          => $this->legacyUserService->indexLogin($request),
            'reg'            => $this->postService->reg($request),
            'reg_msg'        => $this->postService->regMsg($request),
            'findpass'       => $this->postService->findpass($request),
            'findpass_msg'   => $this->postService->findpassMsg($request),
            'findpass_reset' => $this->postService->findpassReset($request),
            default          => null,
        };
        if ($guest !== null) {
            return $guest;
        }

        $user = $this->requireWriteLogin();
        if ($user instanceof Response) {
            return $user;
        }

        return match ($action) {
            'regcheck'           => $this->postService->regcheck($request),
            'info'               => $this->postService->info($request, $user),
            'bind'               => $this->postService->bind($request, $user),
            'bindmsg'            => $this->postService->bindmsg($request, $user),
            'unbind'             => $this->postService->unbind($request, $user),
            'portrait'           => $this->postService->portrait($request, $user),
            'upgrade'            => $this->postService->upgrade($request, $user),
            'cash'               => $this->postService->cash($request, $user),
            'cash_del'           => $this->postService->cashDel($request, $user),
            'plog_del'           => $this->postService->plogDel($request, $user),
            'ajax_mall_exchange' => $this->postService->ajaxMallExchange($request, $user),
            default              => abort(404),
        };
    }
}
