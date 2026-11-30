<?php

declare(strict_types=1);

namespace app\common\service\upload;

/**
 * ：非图片上传的「活动内容」判定与对象存储 Content-Type。
 *
 * 对象存储通常与站点同域对外（`FILESYSTEM_S3_URL=https://<域名>/storage`），后台令牌在同源 localStorage。附件、字幕、媒体不重编码，
 * 若内容是 SVG/HTML/XHTML 而存储层按内容嗅探 Content-Type，浏览器直接打开链接就会执行脚本（存储型 XSS）。所以：
 *
 * - {@see self::isActive()}：嗅探出的类型是可执行的文档（SVG、HTML、XHTML、JavaScript），或是 XML 而扩展名不是 `xml`，一律拒绝；
 *   比较前去掉参数并转小写（`TEXT/HTML; charset=…` 与 `text/html` 同一类）。
 * - {@see self::forExtension()}：写对象存储与签发预签名时的 Content-Type 只按白名单扩展名取固定值，不用嗅探结果、不用客户端声明；
 *   `xml` 映射成 `application/octet-stream`（XML 在浏览器里可以按 XHTML 执行），表外扩展名同样落 `application/octet-stream`。
 */
final class UploadContentType
{
    /** 扩展名 => 对象存储 Content-Type（扩展名取自 `ConfigService` 的上传安全上限清单）。 */
    private const BY_EXTENSION = [
        'zip' => 'application/zip', 'rar' => 'application/vnd.rar', '7z' => 'application/x-7z-compressed', 'pdf' => 'application/pdf',
        'txt' => 'text/plain; charset=utf-8', 'csv' => 'text/csv; charset=utf-8', 'json' => 'application/json',
        'doc' => 'application/msword', 'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xls' => 'application/vnd.ms-excel', 'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'ppt' => 'application/vnd.ms-powerpoint', 'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'wps' => 'application/vnd.ms-works', 'torrent' => 'application/x-bittorrent',
        'srt' => 'text/plain; charset=utf-8', 'vtt' => 'text/vtt; charset=utf-8', 'ass' => 'text/plain; charset=utf-8',
        'ssa' => 'text/plain; charset=utf-8', 'sbv' => 'text/plain; charset=utf-8',
        'rm'  => 'application/vnd.rn-realmedia', 'rmvb' => 'application/vnd.rn-realmedia-vbr', 'avi' => 'video/x-msvideo',
        'mkv' => 'video/x-matroska', 'mp4' => 'video/mp4', 'mp3' => 'audio/mpeg',
    ];

    /** 浏览器会当成文档执行脚本的类型（去参数、小写后精确比较）。 */
    private const ACTIVE = ['image/svg+xml', 'text/html', 'application/xhtml+xml', 'text/javascript', 'application/javascript', 'application/x-javascript', 'text/ecmascript', 'application/ecmascript'];

    /** 只在扩展名为 `xml` 时允许的类型。 */
    private const XML = ['text/xml', 'application/xml'];

    public static function normalize(string $mime): string
    {
        return strtolower(trim(explode(';', $mime, 2)[0]));
    }

    public static function isActive(string $mime, string $ext): bool
    {
        $type = self::normalize($mime);
        if (in_array($type, self::ACTIVE, true)) {
            return true;
        }

        return in_array($type, self::XML, true) && strtolower($ext) !== 'xml';
    }

    public static function forExtension(string $ext): string
    {
        return self::BY_EXTENSION[strtolower($ext)] ?? 'application/octet-stream';
    }
}
