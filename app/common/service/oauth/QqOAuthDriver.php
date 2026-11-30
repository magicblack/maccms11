<?php

declare(strict_types=1);

namespace app\common\service\oauth;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\http\SafeHttpClient;
use Throwable;

/**
 * QQ 互联登录驱动。
 * 官方文档：https://wiki.connect.qq.com/ （使用 Authorization_Code 获取 Access_Token → 获取用户 OpenID_OAuth2.0 → get_user_info）。
 *
 * 流程：授权页 `oauth2.0/authorize`（`scope=get_user_info`，v11 比 v10 多带 `state`）→ 回调带 `code` →
 * `oauth2.0/token` 换 `access_token` → `oauth2.0/me` 取 `openid` → `user/get_user_info` 取昵称。
 * 三个出站请求都走 `SafeHttpClient::get()`（官方接口同样接受 GET 查询串，与 `GithubOAuthDriver` 的既定简化相同）。
 *
 * **响应格式容错**：QQ 的接口没有 `fmt=json` 时返回表单串（`access_token=…&expires_in=…`）和 JSONP 包壳
 * （`callback( {…} );`），带 `fmt=json` 时返回 JSON；这里请求时带 `fmt=json`，解析时两种都接受
 * （v10 `QqSDK` 就是 `parse_str` + `substr` 剥壳）。出错时 QQ 返回 `{"error":…,"error_description":…}`
 * 或带 `ret != 0`，一律归一为 `oauth_exchange_failed`，不向调用方泄露上游细节。
 *
 * openid 用 `me` 返回的 `openid`（应用维度），与 v10 存进 `user_openid_qq` 的值同一个，迁移后的历史绑定才对得上。
 * QQ 不返回邮箱，`email` 恒为空串（调用方据此跳过邮箱冲突判定）。
 */
final class QqOAuthDriver implements OAuthDriverInterface
{
    private const AUTHORIZE_URL = 'https://graph.qq.com/oauth2.0/authorize';
    private const TOKEN_URL     = 'https://graph.qq.com/oauth2.0/token';
    private const ME_URL        = 'https://graph.qq.com/oauth2.0/me';
    private const USER_URL      = 'https://graph.qq.com/user/get_user_info';

    public function __construct(
        private readonly string $clientId,
        private readonly string $clientSecret,
        private readonly SafeHttpClient $http,
    ) {
    }

    public function buildAuthorizeUrl(string $state, string $redirectUri): string
    {
        return self::AUTHORIZE_URL . '?' . http_build_query([
            'response_type' => 'code',
            'client_id'     => $this->clientId,
            'redirect_uri'  => $redirectUri,
            'state'         => $state,
            'scope'         => 'get_user_info',
        ]);
    }

    public function fetchProfile(string $code, string $redirectUri): array
    {
        $tokenBody = $this->get(self::TOKEN_URL . '?' . http_build_query([
            'grant_type'    => 'authorization_code',
            'client_id'     => $this->clientId,
            'client_secret' => $this->clientSecret,
            'code'          => $code,
            'redirect_uri'  => $redirectUri,
            'fmt'           => 'json',
        ]));

        $accessToken = self::parseLoose($tokenBody)['access_token'] ?? null;
        if (!is_string($accessToken) || $accessToken === '') {
            throw new ApiException(ErrorCode::OauthExchangeFailed);
        }

        $meBody = $this->get(self::ME_URL . '?' . http_build_query(['access_token' => $accessToken, 'fmt' => 'json']));
        $me     = self::parseLoose($meBody);
        $openid = $me['openid'] ?? null;
        if (!is_string($openid) || $openid === '') {
            throw new ApiException(ErrorCode::OauthExchangeFailed);
        }

        $userBody = $this->get(self::USER_URL . '?' . http_build_query([
            'access_token'       => $accessToken,
            'oauth_consumer_key' => $this->clientId,
            'openid'             => $openid,
            'format'             => 'json',
        ]));
        $user = self::parseLoose($userBody);
        // v10 `LoginEvent`：`ret == 0` 视为成功；缺 `ret` 或非 0 都是失败。
        if (!isset($user['ret']) || (int) $user['ret'] !== 0) {
            throw new ApiException(ErrorCode::OauthExchangeFailed);
        }

        return [
            'openid'   => $openid,
            'email'    => '',
            'nickname' => is_string($user['nickname'] ?? null) ? (string) $user['nickname'] : '',
        ];
    }

    private function get(string $url): string
    {
        try {
            return $this->http->get($url)->body;
        } catch (Throwable) {
            throw new ApiException(ErrorCode::OauthExchangeFailed);
        }
    }

    /**
     * 解析 QQ 的三种响应体：JSON、JSONP 包壳（`callback( {…} );`）、表单串（`a=b&c=d`）。解析不出返回空数组。
     *
     * @return array<int|string, mixed>
     */
    public static function parseLoose(string $body): array
    {
        $body = trim($body);
        if ($body === '') {
            return [];
        }

        if (preg_match('/^callback\s*\((.*)\)\s*;?$/s', $body, $m) === 1) {
            $body = trim($m[1]);
        }

        if ($body[0] === '{') {
            $decoded = json_decode($body, true);

            return is_array($decoded) ? $decoded : [];
        }

        $parsed = [];
        parse_str($body, $parsed);

        return $parsed;
    }
}
