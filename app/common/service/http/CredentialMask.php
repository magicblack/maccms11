<?php

declare(strict_types=1);

namespace app\common\service\http;

/**
 * 诊断串里的凭据打码。资源站 `appid/appkey`、百度推送 `token` 等凭据按协议走查询串，
 * 网络异常消息会带上完整请求地址，原样写进库或日志就是明文泄露。规则沿用 `CollectParseException` 既有口径：
 * 名称含 key/secret/token/pass/pwd/sign/auth 的查询参数值换成 `***`，`scheme://user:pass@` 的凭据段换成 `***@`。
 * 输入可以是整段消息而不只是 URL，所以参数名与参数值都不跨空白。
 */
final class CredentialMask
{
    private const SECRET_PARAM = '/(?<=[?&])([^=&#\s]*(?:key|secret|token|pass|pwd|sign|auth)[^=&#\s]*)=[^&#\s]*/i';

    private const USERINFO = '#(?<=://)[^/@?\#\s]*@#';

    public static function mask(string $text): string
    {
        $text = (string) preg_replace(self::USERINFO, '***@', $text);

        return (string) preg_replace(self::SECRET_PARAM, '$1=***', $text);
    }
}
