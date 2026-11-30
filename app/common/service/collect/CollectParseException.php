<?php

declare(strict_types=1);

namespace app\common\service\collect;

use app\common\service\http\CredentialMask;
use app\common\service\http\SafeHttpResponse;
use RuntimeException;

/**
 * 资源站响应体不是合法的 JSON/XML，或缺少 `page`/`list` 等必需结构
 * （阶段 8「采集与数据交换」计划 8B，v11 取舍 3：解析失败与网络错误同样
 * 分类进 `collect_run.last_error`，且不重试）。
 */
final class CollectParseException extends RuntimeException
{
    /** v10 取响应开头的字符数（`Collect.php:373` 的 `mb_substr($html, 0, 15)`）。 */
    private const SNIPPET_CHARS = 15;

    private const CONTENT_TYPE_MAX = 100;

    /**
     * ：JSON 响应解析失败（不是合法 JSON，或缺 `list`），照 v10 `Collect.php:367-375` 带上请求地址与
     * 响应开头，站长一眼能看出填的地址返回的是网页。另附 HTTP 状态码与 Content-Type（v10 没有的增量）。
     * 请求地址里的密钥类参数值与 `user:pass@` 凭据打码（`collect.appkey` 会被拼进 URL）。语言取构造时的当前语言。
     */
    public static function jsonResponse(string $url, SafeHttpResponse $response): self
    {
        $snippet = (string) preg_replace('/[\x00-\x1F\x7F]+/', '', mb_substr($response->body, 0, self::SNIPPET_CHARS));
        $type    = (string) preg_replace('/[\x00-\x1F\x7F]+/', '', mb_substr($response->headers['content-type'] ?? '', 0, self::CONTENT_TYPE_MAX));

        return new self(sprintf(
            '%s, url: %s, response: %s, status: %d, content-type: %s',
            (string) lang('collect.json_err'),
            CredentialMask::mask($url),
            $snippet,
            $response->status,
            $type,
        ));
    }
}
