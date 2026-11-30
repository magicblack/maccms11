<?php

declare(strict_types=1);

namespace app\common\service\oauth;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\http\SafeHttpClient;
use Throwable;

/**
 * Gitee（码云）OAuth 应用驱动（阶段 13「系统设置与外部整合」计划任务包
 * 13D「社交登录」，作为"国内平台"那一个）。标准 OAuth2 授权码模式：
 * https://gitee.com/api/v5/oauth_doc#/list-item-3
 *
 * **出站协议简化说明**：同 `GithubOAuthDriver` 类文档——Gitee 官方文档的
 * 换取 token 示例用 POST，这里同样改用 `SafeHttpClient::get()` 把参数
 * 整体拼进查询串发起（Gitee 的 `/oauth/token` 端点同样接受 GET 查询串
 * 调用），出站地址仍完整经过 SSRF 校验。
 */
final class GiteeOAuthDriver implements OAuthDriverInterface
{
    private const AUTHORIZE_URL = 'https://gitee.com/oauth/authorize';
    private const TOKEN_URL     = 'https://gitee.com/oauth/token';
    private const USER_URL      = 'https://gitee.com/api/v5/user';

    public function __construct(
        private readonly string $clientId,
        private readonly string $clientSecret,
        private readonly SafeHttpClient $http,
    ) {
    }

    public function buildAuthorizeUrl(string $state, string $redirectUri): string
    {
        $params = [
            'client_id'     => $this->clientId,
            'redirect_uri'  => $redirectUri,
            'response_type' => 'code',
            'state'         => $state,
        ];

        return self::AUTHORIZE_URL . '?' . http_build_query($params);
    }

    public function fetchProfile(string $code, string $redirectUri): array
    {
        $tokenParams = [
            'grant_type'    => 'authorization_code',
            'code'          => $code,
            'client_id'     => $this->clientId,
            'redirect_uri'  => $redirectUri,
            'client_secret' => $this->clientSecret,
        ];

        try {
            $tokenResponse = $this->http->get(self::TOKEN_URL . '?' . http_build_query($tokenParams));
        } catch (Throwable) {
            throw new ApiException(ErrorCode::OauthExchangeFailed);
        }

        /** @var array<string, mixed> $tokenData */
        $tokenData   = (array) json_decode($tokenResponse->body, true);
        $accessToken = $tokenData['access_token'] ?? null;
        if (!is_string($accessToken) || $accessToken === '') {
            throw new ApiException(ErrorCode::OauthExchangeFailed);
        }

        try {
            $userResponse = $this->http->get(self::USER_URL . '?' . http_build_query(['access_token' => $accessToken]));
        } catch (Throwable) {
            throw new ApiException(ErrorCode::OauthExchangeFailed);
        }

        /** @var array<string, mixed> $userData */
        $userData = (array) json_decode($userResponse->body, true);
        $openid   = $userData['id'] ?? null;
        if ($openid === null) {
            throw new ApiException(ErrorCode::OauthExchangeFailed);
        }

        // Gitee `email` 未绑定/未授权时可能是 null 或空串；两种取值都视为
        // "无 email"，与 GithubOAuthDriver 的口径一致，调用方据此跳过
        // email 冲突判定。
        $email = is_string($userData['email'] ?? null) ? (string) $userData['email'] : '';

        $nickname = is_string($userData['name'] ?? null) && $userData['name'] !== ''
            ? (string) $userData['name']
            : (string) ($userData['login'] ?? '');

        return [
            'openid'   => (string) $openid,
            'email'    => $email,
            'nickname' => $nickname,
        ];
    }
}
