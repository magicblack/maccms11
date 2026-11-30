<?php

declare(strict_types=1);

namespace app\common\service\plugin\aivideo;

/**
 * AI 短视频出站与文本的安全收口，照 v10 `addons/mpt/service/Safety.php` 的同名方法。
 *
 * 出站请求本身（协议白名单、DNS 钉 IP、超时、体积上限、不跟随重定向）由 `SafeHttpClient` 负责，这里只保留与 MoneyPrinterTurbo 协议相关的部分：
 * 服务地址规范化、请求头取值清洗、成片路径规范化、错误脱敏、本地素材名白名单。
 */
final class AivideoSafety
{
    /** 单个成片的下载上限（字节），同 v10 `Safety::MAX_DOWNLOAD_BYTES`（200MB）。 */
    public const MAX_DOWNLOAD_BYTES = 209715200;

    /** v10 `Safety::$materialExts`，与 MPT 服务端 `upload_video_material_file` 的白名单一致。 */
    private const MATERIAL_EXTS = ['mp4', 'mov', 'avi', 'flv', 'mkv', 'jpg', 'jpeg', 'png'];

    private function __construct()
    {
    }

    /** 只允许 http/https、不带用户名密码，去掉尾部斜杠；不合法返回空串（v10 `normalizeBase()`）。 */
    public static function normalizeBase(string $base): string
    {
        $base = trim($base);
        if ($base === '') {
            return '';
        }
        $parts = parse_url($base);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return '';
        }
        $scheme = strtolower($parts['scheme']);
        if (($scheme !== 'http' && $scheme !== 'https') || !empty($parts['user']) || !empty($parts['pass'])) {
            return '';
        }
        $out = $scheme . '://' . $parts['host'] . (!empty($parts['port']) ? ':' . (int) $parts['port'] : '');
        if (!empty($parts['path'])) {
            $out .= rtrim($parts['path'], '/');
        }

        return rtrim($out, '/');
    }

    /** 拼进请求头的值去掉控制字符，挡住 `\r\n` 头注入（v10 `sanitizeHeaderValue()`）。 */
    public static function sanitizeHeaderValue(string $raw): string
    {
        return trim((string) preg_replace('/[\x00-\x1F\x7F]/', '', $raw));
    }

    public static function clampTimeout(int $timeout): int
    {
        return max(5, min(60, $timeout));
    }

    /**
     * MPT 查询结果 `videos[]` 的条目 → 相对 `storage/tasks/` 的安全路径（v10 `normalizeResultPath()`）：绝对 URL 只取 path（主机一律丢弃），
     * 去掉查询串与锚点、开头的 `/` 与 `tasks/`，拒绝 `..` 与常规文件名字符以外的内容。不合法返回空串。
     */
    public static function normalizeResultPath(mixed $raw): string
    {
        if (!is_string($raw) && !is_int($raw) && !is_float($raw)) {
            return '';
        }
        $raw = trim((string) $raw);
        if ($raw === '') {
            return '';
        }
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $raw) === 1) {
            $path = parse_url($raw, PHP_URL_PATH);
            $raw  = is_string($path) ? $path : '';
        }
        $raw = explode('#', explode('?', $raw, 2)[0], 2)[0];
        $raw = ltrim(str_replace('\\', '/', $raw), '/');
        if (str_starts_with($raw, 'tasks/')) {
            $raw = substr($raw, 6);
        }
        if ($raw === '' || str_contains($raw, '..') || preg_match('#^[A-Za-z0-9_\-./]+$#', $raw) !== 1) {
            return '';
        }

        return $raw;
    }

    /** 对端 JSON 里本该是标量的值转字符串；数组、对象、布尔、null 一律空串（v10 `scalarText()`）。 */
    public static function scalarText(mixed $raw): string
    {
        return is_string($raw) ? $raw : (is_int($raw) || is_float($raw) ? (string) $raw : '');
    }

    /**
     * 错误脱敏（v10 `safeMessage()`）：抹掉密钥（6 位以上）、完整 URL、本站根路径与三段以上的绝对路径，折叠空白，按字符截到 300。
     * 任务行的 `error` 与日志都只用脱敏后的文本。
     *
     * @param array<int, string> $secrets
     */
    public static function safeMessage(string $detail, array $secrets = []): string
    {
        $msg = $detail;
        foreach ($secrets as $secret) {
            if (strlen($secret) >= 6) {
                $msg = str_replace($secret, '***', $msg);
            }
        }
        $msg = (string) preg_replace('#[a-z][a-z0-9+.-]*://[^\s"\']+#i', '[url]', $msg);
        $msg = str_replace(rtrim(app()->getRootPath(), '/'), '[root]', $msg);
        $msg = (string) preg_replace('#(?<![\w])/[A-Za-z0-9_.\-]+(?:/[A-Za-z0-9_.\-]+){2,}#', '[path]', $msg);
        $msg = (string) preg_replace('#[A-Za-z]:\\\\[^\s"\']+#', '[path]', $msg);
        $msg = trim((string) preg_replace('/\s+/u', ' ', $msg));

        return mb_strlen($msg, 'UTF-8') > 300 ? mb_substr($msg, 0, 300, 'UTF-8') : $msg;
    }

    /**
     * 本地素材名列表：只收纯文件名（无目录分隔符、无 `..`、扩展名在白名单内），去重，最多 `$max` 个（v10 `parseMaterialList()`）。
     *
     * @param array<int, mixed> $names
     *
     * @return array<int, string>
     */
    public static function materialList(array $names, int $max = 30): array
    {
        $out = [];
        foreach ($names as $name) {
            $name = trim(is_string($name) ? $name : '');
            if ($name === '' || strlen($name) > 200 || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.\-]*$/', $name) !== 1 || str_contains($name, '..')) {
                continue;
            }
            $dot = strrpos($name, '.');
            if ($dot === false || !in_array(strtolower(substr($name, $dot + 1)), self::MATERIAL_EXTS, true) || in_array($name, $out, true)) {
                continue;
            }
            $out[] = $name;
            if (count($out) >= $max) {
                break;
            }
        }

        return $out;
    }
}
