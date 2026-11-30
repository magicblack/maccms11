<?php

declare(strict_types=1);

namespace app\common\service\oauth;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\http\SafeHttpClient;
use Throwable;

/**
 * GitHub OAuth App 驱动（阶段 13「系统设置与外部整合」计划任务包 13D
 * 「社交登录」）。标准 OAuth2 授权码模式：
 * https://docs.github.com/en/apps/oauth-apps/building-oauth-apps/authorizing-oauth-apps
 *
 * **出站协议简化说明**：GitHub 官方文档要求换取 token 用 POST，但
 * `app\common\service\http\SafeHttpClient::get()` 是当前唯一支持的出站
 * 方法（阶段 8 为"抓取资源站页面"设计的只读客户端，扩展它支持带 body 的
 * POST 是跨切面的共享基础设施改动，超出本任务包范围）——同
 * `app\common\service\trade\AlipayDriver` 类文档的既定简化，GitHub 的
 * `/login/oauth/access_token` 端点同样接受把参数整体拼进查询串的 GET
 * 调用，因此这里用 `SafeHttpClient::get()` 发起，出站地址与 GitHub API
 * 主机仍完整经过 SSRF 校验，不是绕过。
 */
final class GithubOAuthDriver implements OAuthDriverInterface
{
    private const AUTHORIZE_URL   = 'https://github.com/login/oauth/authorize';
    private const TOKEN_URL       = 'https://github.com/login/oauth/access_token';
    private const USER_URL        = 'https://api.github.com/user';
    private const USER_EMAILS_URL = 'https://api.github.com/user/emails';

    /** GitHub API 要求请求带 User-Agent，否则一律 403。 */
    private const USER_AGENT = 'maccmsAI-oauth';

    public function __construct(
        private readonly string $clientId,
        private readonly string $clientSecret,
        private readonly SafeHttpClient $http,
    ) {
    }

    public function buildAuthorizeUrl(string $state, string $redirectUri): string
    {
        $params = [
            'client_id'    => $this->clientId,
            'redirect_uri' => $redirectUri,
            'state'        => $state,
            'scope'        => 'read:user user:email',
        ];

        return self::AUTHORIZE_URL . '?' . http_build_query($params);
    }

    public function fetchProfile(string $code, string $redirectUri): array
    {
        $tokenParams = [
            'client_id'     => $this->clientId,
            'client_secret' => $this->clientSecret,
            'code'          => $code,
            'redirect_uri'  => $redirectUri,
        ];

        try {
            $tokenResponse = $this->http->get(
                self::TOKEN_URL . '?' . http_build_query($tokenParams),
                SafeHttpClient::MAX_PAGE_BYTES,
                ['Accept' => 'application/json'],
            );
        } catch (Throwable) {
            throw new ApiException(ErrorCode::OauthExchangeFailed);
        }

        /** @var array<string, mixed> $tokenData */
        $tokenData   = (array) json_decode($tokenResponse->body, true);
        $accessToken = $tokenData['access_token'] ?? null;
        if (!is_string($accessToken) || $accessToken === '') {
            throw new ApiException(ErrorCode::OauthExchangeFailed);
        }

        $authHeaders = [
            'Authorization' => 'Bearer ' . $accessToken,
            'Accept'        => 'application/vnd.github+json',
            'User-Agent'    => self::USER_AGENT,
        ];

        try {
            $userResponse = $this->http->get(self::USER_URL, SafeHttpClient::MAX_PAGE_BYTES, $authHeaders);
        } catch (Throwable) {
            throw new ApiException(ErrorCode::OauthExchangeFailed);
        }

        /** @var array<string, mixed> $userData */
        $userData = (array) json_decode($userResponse->body, true);
        $openid   = $userData['id'] ?? null;
        if ($openid === null) {
            throw new ApiException(ErrorCode::OauthExchangeFailed);
        }

        $email = is_string($userData['email'] ?? null) ? (string) $userData['email'] : '';
        if ($email === '') {
            $email = $this->fetchPrimaryVerifiedEmail($authHeaders);
        }

        $nickname = is_string($userData['name'] ?? null) && $userData['name'] !== ''
            ? (string) $userData['name']
            : (string) ($userData['login'] ?? '');

        return [
            'openid'   => (string) $openid,
            'email'    => $email,
            'nickname' => $nickname,
        ];
    }

    /**
     * `GET /user` 的 `email` 字段只在用户把邮箱设为公开时才有值；未公开时
     * 需要单独调用 `/user/emails`（需要 `user:email` scope，已在
     * `buildAuthorizeUrl()` 里申请）挑出 `primary && verified` 的一条。
     * 取不到（该 GitHub 账号没有已验证邮箱，或该调用失败）时返回空串，
     * 调用方据此跳过 email 冲突判定，不当作硬错误——GitHub 账号允许没有
     * 已验证邮箱。
     *
     * @param array<string, string> $headers
     */
    private function fetchPrimaryVerifiedEmail(array $headers): string
    {
        try {
            $response = $this->http->get(self::USER_EMAILS_URL, SafeHttpClient::MAX_PAGE_BYTES, $headers);
        } catch (Throwable) {
            return '';
        }

        /** @var array<int, array<string, mixed>> $emails */
        $emails = (array) json_decode($response->body, true);
        foreach ($emails as $entry) {
            if (($entry['primary'] ?? false) === true && ($entry['verified'] ?? false) === true && is_string($entry['email'] ?? null)) {
                return (string) $entry['email'];
            }
        }

        return '';
    }
}
