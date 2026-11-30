<?php

declare(strict_types=1);

namespace app\common\service\oauth;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\http\SafeHttpClient;
use Throwable;

/**
 * 微信开放平台「网站应用」扫码登录驱动。
 * 官方文档：https://developers.weixin.qq.com/doc/oplatform/Website_App/WeChat_Login/Wechat_Login.html
 *
 * 流程：授权页 `open.weixin.qq.com/connect/qrconnect`（`scope=snsapi_login`，URL 末尾必须带 `#wechat_redirect`，
 * v11 比 v10 多带 `state`）→ 回调带 `code` → `api.weixin.qq.com/sns/oauth2/access_token` 换 token（响应里已有 `openid`）→
 * `sns/userinfo` 取昵称。出站请求都走 `SafeHttpClient::get()`（官方接口是 GET）。
 *
 * openid 取 token 响应里的 `openid`，**不改用 `unionid`**：v10 存进 `user_openid_weixin` 的就是 `openid`，
 * 改用 `unionid` 会让迁移过来的历史绑定匹配不上。微信的错误以 HTTP 200 + `{"errcode":…,"errmsg":…}` 返回，
 * `errcode` 缺省视为成功（v10 `LoginEvent`），非 0 视为失败，一律归一为 `oauth_exchange_failed`。
 * 微信不返回邮箱，`email` 恒为空串。
 */
final class WeixinOAuthDriver implements OAuthDriverInterface
{
    private const AUTHORIZE_URL = 'https://open.weixin.qq.com/connect/qrconnect';
    private const TOKEN_URL     = 'https://api.weixin.qq.com/sns/oauth2/access_token';
    private const USER_URL      = 'https://api.weixin.qq.com/sns/userinfo';

    public function __construct(
        private readonly string $clientId,
        private readonly string $clientSecret,
        private readonly SafeHttpClient $http,
    ) {
    }

    public function buildAuthorizeUrl(string $state, string $redirectUri): string
    {
        return self::AUTHORIZE_URL . '?' . http_build_query([
            'appid'         => $this->clientId,
            'redirect_uri'  => $redirectUri,
            'response_type' => 'code',
            'scope'         => 'snsapi_login',
            'state'         => $state,
        ]) . '#wechat_redirect';
    }

    public function fetchProfile(string $code, string $redirectUri): array
    {
        $token = $this->getJson(self::TOKEN_URL . '?' . http_build_query([
            'appid'      => $this->clientId,
            'secret'     => $this->clientSecret,
            'code'       => $code,
            'grant_type' => 'authorization_code',
        ]));

        $accessToken = $token['access_token'] ?? null;
        $openid      = $token['openid']       ?? null;
        if (!is_string($accessToken) || $accessToken === '' || !is_string($openid) || $openid === '') {
            throw new ApiException(ErrorCode::OauthExchangeFailed);
        }

        $user = $this->getJson(self::USER_URL . '?' . http_build_query(['access_token' => $accessToken, 'openid' => $openid]));

        return [
            'openid'   => $openid,
            'email'    => '',
            'nickname' => is_string($user['nickname'] ?? null) ? (string) $user['nickname'] : '',
        ];
    }

    /**
     * GET 并解析 JSON；`errcode` 非 0 或 JSON 不合法都抛 `oauth_exchange_failed`。
     *
     * @return array<string, mixed>
     */
    private function getJson(string $url): array
    {
        try {
            $body = $this->http->get($url)->body;
        } catch (Throwable) {
            throw new ApiException(ErrorCode::OauthExchangeFailed);
        }

        $data = json_decode($body, true);
        if (!is_array($data)) {
            throw new ApiException(ErrorCode::OauthExchangeFailed);
        }

        // v10 `LoginEvent`：`errcode` 缺省也算成功，非 0 才是失败。
        if (isset($data['errcode']) && (int) $data['errcode'] !== 0) {
            throw new ApiException(ErrorCode::OauthExchangeFailed);
        }

        return $data;
    }
}
