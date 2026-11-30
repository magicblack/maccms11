<?php

declare(strict_types=1);

namespace app\common\util;

use app\common\service\ConfigService;
use think\App;
use think\Request;
use think\Response;

/**
 * 前台「先验证后使用」插页。
 *
 * v10 验证通过后写会话标记（`Ajax::verify_check()`）；v11 无状态：`POST /api/verify/check` 签发通行令牌（存 Valkey，
 * {@see \app\common\service\captcha\VerifyChallengeService}），浏览器存进 Cookie `mac_verify_<type>`，后续页面从这里读。
 */
final class VerifyWall
{
    public const COOKIE_PREFIX = 'mac_verify_';

    /**
     * 通行令牌：`X-Verify-Token` 头 > `verify_token` 查询参数 > Cookie `mac_verify_<type>`。
     */
    public static function token(Request $request, string $type): ?string
    {
        foreach ([$request->header('X-Verify-Token'), $request->get('verify_token'), $request->cookie(self::COOKIE_PREFIX . $type)] as $value) {
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return null;
    }

    /**
     * 当前主题（v10 转换包含回落的内建包）有 `public/verify` 模板时渲染验证码插页（200，`no-store`，同 v10 `mac_no_cahche()`）；没有该模板返回 `null`，
     * 调用方照旧拒绝。
     */
    public static function page(App $app, string $type, string $lang): ?Response
    {
        if (!ThemeRenderer::canRender($app, 'public/verify')) {
            return null;
        }
        $config = $app->make(ConfigService::class);
        /** @var \app\Request $request */
        $request = $app->request;

        return ThemeRenderer::render($app, 'public/verify', [
            'site' => [
                'name'          => (string) $config->get('site')['name'],
                'default_lang'  => (string) $config->get('lang')['default'],
                'enabled_langs' => (array) $config->get('lang')['enabled'],
            ],
            'lang'     => $lang,
            'trace_id' => (string) $request->traceId,
            'verify'   => ['type' => $type, 'cookie' => self::COOKIE_PREFIX . $type],
        ])->header(['Cache-Control' => 'no-store, no-cache, must-revalidate', 'Pragma' => 'no-cache']);
    }
}
