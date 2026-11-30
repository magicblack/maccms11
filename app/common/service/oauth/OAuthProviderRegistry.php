<?php

declare(strict_types=1);

namespace app\common\service\oauth;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\http\SafeHttpClient;

/**
 * 社交登录驱动显式注册表（阶段 13「系统设置与外部整合」计划任务包 13D
 * 「社交登录」，v11 取舍 6：驱动定位用显式注册表，不由配置值拼类名，
 * 沿用 `app\common\service\trade\PaymentDriverRegistry` 的同一写法）。
 *
 * 已实现 `github`/`gitee`（13D）与 `qq`/`weixin`；`weibo`
 * 仍是预留位，只在本注册表登记 key 供将来扩展时复用同一套显式清单。
 * `isImplemented()`/`assertImplemented()` 对未实现的 provider 与任何未登记的值一律返回 422
 * `oauth_provider_unsupported`——
 * `GET /api/oauth/{provider}/authorize`、`GET /api/oauth/{provider}/callback`、
 * `POST /api/user/oauth-bindings` 三个入口都要经过这个判定，不能只挡
 * 其中一个（挡了 authorize 不挡 callback，等于只关一半门——若攻击者/
 * 探测者直接构造一个针对未实现 provider 的伪造 callback 请求，state 校验
 * 会先失败，但这不能替代"provider 是否被支持"这条独立判断，两条判断
 * 各自成立、互不替代）。
 */
final class OAuthProviderRegistry
{
    public const GITHUB = 'github';
    public const GITEE  = 'gitee';

    /** v10 的两个第三方登录。 */
    public const QQ     = 'qq';
    public const WEIXIN = 'weixin';

    /** 预留位：本阶段不实现。 */
    public const WEIBO = 'weibo';

    /** @var array<int, string> */
    private const IMPLEMENTED = [
        self::GITHUB,
        self::GITEE,
        self::QQ,
        self::WEIXIN,
    ];

    private function __construct()
    {
    }

    public static function isImplemented(string $provider): bool
    {
        return in_array($provider, self::IMPLEMENTED, true);
    }

    /**
     * @throws ApiException oauth_provider_unsupported
     */
    public static function assertImplemented(string $provider): void
    {
        if (!self::isImplemented($provider)) {
            throw new ApiException(ErrorCode::OauthProviderUnsupported);
        }
    }

    /**
     * @param array<string, mixed> $oauthConfig `ConfigService::get('oauth')` 的完整返回值
     *
     * @throws ApiException oauth_provider_unsupported
     */
    public static function make(string $provider, array $oauthConfig, SafeHttpClient $http): OAuthDriverInterface
    {
        return match ($provider) {
            self::GITHUB => new GithubOAuthDriver(
                (string) $oauthConfig['github_client_id'],
                (string) $oauthConfig['github_client_secret'],
                $http,
            ),
            self::GITEE => new GiteeOAuthDriver(
                (string) $oauthConfig['gitee_client_id'],
                (string) $oauthConfig['gitee_client_secret'],
                $http,
            ),
            self::QQ     => self::makeCredentialed($oauthConfig, 'qq', $http, QqOAuthDriver::class),
            self::WEIXIN => self::makeCredentialed($oauthConfig, 'weixin', $http, WeixinOAuthDriver::class),
            default      => throw new ApiException(ErrorCode::OauthProviderUnsupported),
        };
    }

    /**
     * qq/weixin：凭据（client_id 或 client_secret）任一为空时视为未启用，抛 `oauth_provider_unsupported`
     * （对应 v10 的「请配置您申请的 APP_KEY 和 APP_SECRET」）；授权与回调都经过本方法，不发出任何出站请求。
     * 只作用于新驱动，不改变 github/gitee 既有行为。
     *
     * @param array<string, mixed>                $oauthConfig
     * @param class-string<OAuthDriverInterface>  $driverClass
     *
     * @throws ApiException oauth_provider_unsupported
     */
    private static function makeCredentialed(array $oauthConfig, string $prefix, SafeHttpClient $http, string $driverClass): OAuthDriverInterface
    {
        $clientId     = (string) $oauthConfig[$prefix . '_client_id'];
        $clientSecret = (string) $oauthConfig[$prefix . '_client_secret'];
        if ($clientId === '' || $clientSecret === '') {
            throw new ApiException(ErrorCode::OauthProviderUnsupported);
        }

        return new $driverClass($clientId, $clientSecret, $http);
    }
}
