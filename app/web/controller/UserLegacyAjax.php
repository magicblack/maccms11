<?php

declare(strict_types=1);

namespace app\web\controller;

use app\common\service\ConfigService;
use app\common\service\legacyapi\LegacyPaymentApiService;
use app\common\service\user\LegacyUserService;
use app\common\service\UserAuthService;
use think\App;
use think\Response;

/**
 * 前台旧地址 `index.php/user/ajax_ulog`、`index.php/user/ajax_buy_popedom`。
 * 业务分别在 {@see LegacyUserService::indexAjaxUlogSet()}/{@see LegacyUserService::indexAjaxUlogList()} 与
 * {@see LegacyPaymentApiService::indexBuyPopedom()}。
 */
final class UserLegacyAjax extends MemberPageController
{
    public function __construct(
        App $app,
        UserAuthService $userAuthService,
        ConfigService $configService,
        private readonly LegacyUserService $legacyUserService,
        private readonly LegacyPaymentApiService $legacyPaymentApiService,
    ) {
        parent::__construct($app, $userAuthService, $configService);
    }

    /** `ac=set` 写记录，其它列表；未登录跳登录页（v10 构造函数不放行 `ajax_ulog`）。 */
    public function ajaxUlog(): Response
    {
        $write = (string) $this->request->param('ac', '') === 'set';
        $guard = $write ? $this->requireWriteLogin() : $this->requireLogin();
        if ($guard instanceof Response) {
            return $guard;
        }

        if ($write) {
            return $this->legacyUserService->indexAjaxUlogSet($guard, $this->request);
        }

        return json($this->legacyUserService->indexAjaxUlogList($guard, (array) $this->request->param()));
    }

    /** 游客可进（v10 `guestAllowedActions`），由业务层回 `{1001}`。 */
    public function ajaxBuyPopedom(): Response
    {
        return $this->legacyPaymentApiService->indexBuyPopedom($this->userAuthService->resolvePageUser($this->request), $this->request);
    }
}
