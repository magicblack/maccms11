<?php

declare(strict_types=1);

namespace app\common\util;

use think\facade\Config;

/**
 * v10 本地上传文件的相对路径 → 对象存储公开地址。
 *
 * v10 的图片字段存相对路径（`upload/vod/20240101/xxx.jpg`），文件在站点本地 `upload/` 目录；v11 不允许把文件放节点本地磁盘，
 * 迁移工具（`migration\step\UploadFilesStep`）把这些文件按**原相对路径作为对象键**搬进默认磁盘，所以读取时只要把相对路径
 * 拼到默认磁盘的公开地址前缀后面即可（与新上传文件同一套前缀）。数据库里的路径字符串不改。
 *
 * 认以 `upload/` 开头的 v10 迁移路径，以及 v11 新上传键 `uploads/<Ymd>/…`（`upload/` 本身会因末段为空被空段规则拒绝）。其它相对路径（如 `static/...`）不是对象存储上传产物，仍按站点地址拼接。含 `..` 段、反斜杠、
 * 控制字符的路径一律不认（返回 `null`），不拼出越界地址。默认磁盘没有配置公开地址前缀时返回 `null`（调用方回退站点地址）。
 *
 * ：v10 编辑器上传写进正文的是 `install_dir . 'upload/…'`（`Upload.php:250-253`），local 模式的 `mac_url_img()` 也输出
 * `MAC_PATH . 'upload/…'`，即带前导 `/`（子目录站点带 `/sub/`）。{@see resolveRooted()} 认这种形态，{@see rewriteContent()} 改写正文。
 */
final class LegacyUploadUrl
{
    public const PREFIX = 'upload/';

    public static function resolve(string $path): ?string
    {
        // v10 迁移键 `upload/…`；v11 新上传键 `uploads/<Ymd>/<hash>.<ext>`
        if (!str_starts_with($path, self::PREFIX) && !str_starts_with($path, 'uploads/')) {
            return null;
        }

        return self::forKey($path, (string) Config::get('filesystem.default'));
    }

    /**
     * 任意对象存储 key（如新上传的 `uploads/<Ymd>/<sha256>.<ext>`）→ 磁盘 `$disk` 的公开地址。
     * 段校验同 {@see resolve()}；磁盘没有公开地址前缀时返回 `null`。
     */
    public static function forKey(string $key, string $disk): ?string
    {
        $segments = self::safeSegments($key);
        if ($segments === null) {
            return null;
        }

        $prefix = rtrim((string) Config::get('filesystem.disks.' . $disk . '.url'), '/');
        if ($prefix === '') {
            return null;
        }

        return $prefix . '/' . implode('/', array_map('rawurlencode', $segments));
    }

    /**
     * 含空段、`.`、`..`、反斜杠、控制字符的 key 返回 `null`，否则返回各段。
     *
     * @return list<string>|null
     */
    public static function safeSegments(string $key): ?array
    {
        if (preg_match('/[\x00-\x1f\x7f\\\\]/', $key) === 1) {
            return null;
        }
        $segments = explode('/', $key);
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return null;
            }
        }

        return $segments;
    }

    /**
     * 站内绝对形态 `/upload/…`、`<install_dir>upload/…`、网关路径 `/storage/upload(s)/…`→ 对象存储公开地址；其余（`//` 协议相对、相对路径、别的目录）返回 `null`。
     * 根目录的 `/upload/…` 在子目录站点上也认：`upload` 是 {@see InstallDir::RESERVED} 里的名字，v11 根下不会有这个路径，
     * 站点挪进子目录之前写进正文的旧图同样能找回。去掉前缀后的校验同 {@see resolve()}。
     */
    public static function resolveRooted(string $path, string $installDir): ?string
    {
        if (!str_starts_with($path, '/') || str_starts_with($path, '//')) {
            return null;
        }

        $storage = self::resolveStorageGateway($path);
        if ($storage !== null) {
            return $storage;
        }

        $path = InstallDir::strip($path, $installDir);

        return str_starts_with($path, '/' . self::PREFIX) ? self::resolve(substr($path, 1)) : null;
    }

    /**
     * 网关只读路径 `/storage/upload/…`、`/storage/uploads/…` → 默认磁盘公开地址（与 Caddy `handle_path /storage/*` 一致）。
     */
    public static function resolveStorageGateway(string $path): ?string
    {
        if (!str_starts_with($path, '/storage/')) {
            return null;
        }

        $key = ltrim(substr($path, strlen('/storage/')), '/');
        if ($key === '') {
            return null;
        }

        return self::resolve($key);
    }

    /**
     * 上传 API 的绝对 URL 或 `/storage/…` 网关路径 → 存库用的 `upload/` / `uploads/` 相对键（避免草稿写死域名导致预览 404）。
     */
    public static function canonicalUploadReference(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        if (preg_match('#^https?://[^/]+/storage/(uploads?/.+)$#i', $value, $m) === 1) {
            return rawurldecode($m[1]);
        }

        if (str_starts_with($value, '/storage/')) {
            $key = ltrim(substr($value, strlen('/storage/')), '/');
            if (str_starts_with($key, self::PREFIX) || str_starts_with($key, 'uploads/')) {
                return $key;
            }
        }

        return $value;
    }

    /** 正文里 `<img … src="/…">` 的地址逐个过 {@see resolveRooted()}，不认的原样保留。 */
    public static function rewriteContent(string $html, string $installDir): string
    {
        if (!str_contains($html, '<img') || !str_contains($html, '/' . self::PREFIX)) {
            return $html;
        }

        return (string) preg_replace_callback(
            '/(<img\s[^>]*?src\s*=\s*["\'])(\/(?!\/)[^"\']*)/i',
            static fn (array $m): string => $m[1] . (self::resolveRooted($m[2], $installDir) ?? $m[2]),
            $html,
        );
    }
}
