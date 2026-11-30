<?php

declare(strict_types=1);

namespace app\common\service\oauth;

use app\common\service\ConfigService;

/**
 * 第三方登录回调地址：照 v10 `THIRD_LOGIN_CALLBACK`（`index/controller/User.php:18`）
 * `<site.url>/index.php/user/logincallback/type/<provider>`——QQ 互联校验完整 redirect_uri，v10 站长登记的地址升级后不用改。
 * 授权（`OAuthLoginService::authorize()`）与换 token（`callback()`、`OAuthBindingService::bind()`）必须用同一个值，所以只在这里拼。
 * 本站公网基址复用既有 `site.url`，同 `OrderService::notifyUrl()`。
 */
final class OAuthRedirectUri
{
    public static function for(ConfigService $configService, string $provider): string
    {
        return rtrim((string) $configService->get('site')['url'], '/') . '/index.php/user/logincallback/type/' . $provider;
    }
}
