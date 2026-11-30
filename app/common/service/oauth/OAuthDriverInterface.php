<?php

declare(strict_types=1);

namespace app\common\service\oauth;

use app\common\exception\ApiException;

/**
 * 社交登录驱动契约（阶段 13「系统设置与外部整合」计划任务包 13D「社交
 * 登录」，v11 取舍 6：驱动定位用显式注册表，不由配置值拼类名）。只定义
 * 「拼出跳转到第三方的授权地址」「用 code 换取该第三方用户的最小画像」
 * 两个动作，均不直接操作 `user`/`user_oauth`——落库、账号创建/绑定判定在
 * `OAuthLoginService`/`OAuthBindingService`，驱动只做与具体平台协议相关
 * 的部分（拼参数/签名、出站调用、解析响应）。
 *
 * 出站调用一律经 `app\common\service\http\SafeHttpClient`（构造器注入），
 * 不得直接使用 curl/file_get_contents。
 */
interface OAuthDriverInterface
{
    /**
     * 拼出跳转到第三方授权页的完整 URL。`$state` 由
     * `OAuthStateStore::create()` 生成，各驱动原样透传，不自行再生成或
     * 修改；`$redirectUri` 是回调地址（`site.url` + 固定路径现算，见
     * `OAuthLoginService::redirectUri()`）。
     */
    public function buildAuthorizeUrl(string $state, string $redirectUri): string;

    /**
     * 用授权码换取 access token，再拉取该第三方用户的最小画像。
     * `email` 未必存在（部分平台/部分授权范围不返回），不存在时返回空串，
     * 调用方据此跳过"是否命中本站已有账号"的判定（v11 取舍 7 只在
     * email 非空时才有意义）。
     *
     * @return array{openid: string, email: string, nickname: string}
     *
     * @throws ApiException oauth_exchange_failed（授权码无效/已过期、出站
     *         请求被 SafeHttpClient 拦截或网络错误、第三方响应无法解析出
     *         必需字段，均归一为本错误码，不向调用方泄露更细的网关侧
     *         诊断信息）
     */
    public function fetchProfile(string $code, string $redirectUri): array;
}
