<?php

declare(strict_types=1);

namespace app\common\service\upload;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\service\upload\driver\UploadDriverRegistry;
use app\common\util\FormatCharGuard;
use app\common\util\LegacyUploadUrl;
use finfo;
use think\facade\Db;
use think\facade\Filesystem;
use think\facade\Log;
use think\file\UploadedFile;
use Throwable;

/**
 * 通用上传处理（阶段 13「系统设置与外部整合」计划任务包 13A，v11 取舍
 * 1-4）：多类型（`image`/`video_cover`/`subtitle`/`attachment`）文件校验 +
 * （图片）重编码 + 落对象存储 + 登记附件台账。
 *
 * **无状态铁律（取舍 1）落点**：本类全程只在内存里处理字节串——
 * `$file->getPathname()` 指向的是 PHP SAPI 自己在系统临时目录创建、
 * 请求结束后由 PHP 自动清理的上传缓冲文件（不是本类/本仓库创建或管理的
 * 文件，也不在 `runtime/` 下），本类只用 `file_get_contents()` 读它一次，
 * 之后全部处理（哈希、`finfo` 嗅探、GD 解码重编码）都在内存字符串上完成，
 * 最终字节直接交给 `Filesystem::disk('s3')->write()`（内部走 HTTP body，
 * 不落任何本地文件）。本类不调用
 * `file_put_contents`/`fopen`/`mkdir`/`touch`/`tempnam`/`sys_get_temp_dir`
 * 中的任何一个，`runtime/` 目录在处理前后必然没有变化——比"建了再删"
 * 更强的不变式，也不存在"异常路径下忘记删"的问题（根本没有可忘记删的
 * 文件）。
 *
 * **取舍 3 三件套**：①扩展名白名单（`config.upload.<type>_exts`，
 * 只能是 `ConfigService` 安全上限清单的子集，不含 `svg`）；②`finfo`
 * 基于文件内容的真实 MIME 嗅探（`extension_forgery` 与 `svg` 均在这一步
 * 被拒）；③图片/封面类型强制走 `ImageRecoder` 重新编码（不提供关闭
 * 选项），非图片类型（`subtitle`/`attachment`/`media`）不适用重编码，但仍然
 * 经过前两件套 + 危险 MIME 兜底黑名单 + v10 的头尾特征扫描。
 */
final class UploadService
{
    /** `POST /admin/uploads` 支持的类型（`media` 见 ，v10 `Upload.php:54` 的媒体清单）。 */
    public const TYPES = ['image', 'video_cover', 'subtitle', 'attachment', 'media'];

    /** 图片类型（走 `ImageRecoder` 强制重编码）。 */
    private const IMAGE_TYPES = ['image', 'video_cover'];

    /**
     * 非图片类型的危险 MIME 兜底黑名单——扩展名白名单已经排除了
     * `php`/`sh`/`exe` 等可执行文件后缀，这一步是"文件内容确实是脚本/
     * 可执行文件，只是套了个安全扩展名"这种更刁钻情形的第二道防线。
     * 用子串匹配而不是精确枚举：真实世界里同一类脚本文件在不同 `finfo`
     * 版本/平台下汇报的 MIME 字符串不完全一致（如 `text/x-php`、
     * `application/x-httpd-php`），前缀/子串匹配比穷举更不容易漏。
     *
     * 标记 `public`：`PresignService` 对预签名直传的客户端声明
     * `content_type`（未经服务端真正嗅探，见该类文档）做同一份兜底检查，
     * 两处共用一份清单，不各写一份容易漂移。
     *
     * @var array<int, string>
     */
    public const DANGEROUS_MIME_NEEDLES = ['php', 'x-sh', 'x-shellscript', 'x-executable', 'x-elf', 'x-dosexec', 'x-msdownload', 'x-python', 'x-perl', 'text/html'];

    /**
     * v10 `Upload.php:161-174`：取文件头尾各 512 字节，出现 `<%…(…)…%>`、`<?…(…)…?>`、`<script`、`/script>` 即拒绝。v10 对
     * `bin2hex()` 结果匹配（十六进制会跨字节错位、`script` 只认全大写或全小写），这里对原始字节匹配、`script` 不区分大小写。
     * 挡的是 finfo 认不出的情形：真实媒体头后面拼一段脚本，finfo 仍报 `video/mp4`。
     */
    private const SCRIPT_SIGNATURE = '/<%.*?\(.*?\).*?%>|<\?.*?\(.*?\).*?\?>|<script|\/script>/is';

    private const SIGNATURE_SCAN_BYTES = 512;

    /** base64 图片的前缀（v10 `Upload.php:119` 同一正则）。 */
    private const IMGDATA_PREFIX = '/^(data:\s*image\/(\w+);base64,)/';

    /** 附件台账原始文件名展示字段长度上限（列宽，见迁移 20260919000101）。 */
    private const ORIGINAL_NAME_MAX_LENGTH = 255;

    public function __construct(
        private readonly ConfigService $configService,
        private readonly AnnexService $annexService,
        private readonly WatermarkService $watermarkService,
        private readonly ThumbnailService $thumbnailService,
        private readonly UploadDriverRegistry $driverRegistry,
    ) {
    }

    /**
     * `$thumb` 为真（请求带 `thumb=1`）且是图片类型时，按 `upload.thumb*` 配置在主图旁生成缩略图，返回值多一个 `thumbs`
     * 键（`[{path, width, height, size}]`，`upload.thumb` 关闭或生成失败时为空数组）；请求没带 `thumb` 时没有这个键（，v10
     * `Upload.php:219-224`）。
     *
     * @return array<string, mixed> 落库后的 `annex` 行
     *
     * @throws ApiException upload_type_invalid / upload_ext_forbidden / upload_mime_mismatch /
     *                        upload_image_recode_failed / upload_webp_animation_invalid /
     *                        upload_webp_too_complex / upload_gif_too_complex / upload_gif_animation_invalid / upload_too_large
     */
    public function store(UploadedFile $file, string $type, ?int $mid, ?int $rid, bool $thumb = false): array
    {
        if (!in_array($type, self::TYPES, true)) {
            throw new ApiException(ErrorCode::UploadTypeInvalid);
        }

        $config     = $this->configService->get('upload');
        $extsKey    = $type . '_exts';
        $maxSizeKey = $type . '_max_size';
        /** @var array<int, string> $allowedExts */
        $allowedExts = (array) $config[$extsKey];
        $maxSize     = (int) $config[$maxSizeKey];

        $claimedExt = strtolower($file->getOriginalExtension());
        if ($claimedExt === '' || !in_array($claimedExt, $allowedExts, true)) {
            throw new ApiException(ErrorCode::UploadExtForbidden);
        }

        $size = $file->getSize();
        if ($size <= 0 || $size > $maxSize) {
            throw new ApiException(ErrorCode::UploadTooLarge);
        }

        // 只读一次：PHP SAPI 自己管理的上传缓冲文件，见类文档「无状态铁律
        // 落点」。
        $bytes = file_get_contents($file->getPathname());
        if ($bytes === false) {
            throw new ApiException(ErrorCode::UploadMimeMismatch);
        }

        $realMime = $this->detectMime($bytes);

        $originalName = $this->sanitizeOriginalName($file->getOriginalName());

        if (in_array($type, self::IMAGE_TYPES, true)) {
            return $this->publish($this->storeImage($bytes, $realMime, $allowedExts, (int) $config['image_quality'], $originalName, $mid, $rid, $thumb));
        }

        return $this->publish($this->storeOpaqueFile($bytes, $realMime, $claimedExt, $originalName, $mid, $rid));
    }

    /**
     * base64 图片上传：仅图片类型；前缀不符或解码失败 422
     * `validation_failed`，格式不在该类型白名单 422 `upload_ext_forbidden`，之后与文件上传同一图片链路。
     *
     * @return array<string, mixed>
     *
     * @throws ApiException validation_failed / upload_type_invalid / upload_ext_forbidden / upload_mime_mismatch /
     *                        upload_image_recode_failed / upload_webp_animation_invalid /
     *                        upload_webp_too_complex / upload_gif_too_complex / upload_gif_animation_invalid / upload_too_large
     */
    public function storeBase64Image(string $imgdata, string $type, ?int $mid, ?int $rid, bool $thumb = false): array
    {
        if (!in_array($type, self::IMAGE_TYPES, true)) {
            throw new ApiException(ErrorCode::UploadTypeInvalid);
        }
        if (preg_match(self::IMGDATA_PREFIX, $imgdata, $m) !== 1) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $config = $this->configService->get('upload');
        /** @var array<int, string> $allowedExts */
        $allowedExts = (array) $config[$type . '_exts'];
        $ext         = strtolower($m[2]);
        if (!in_array($ext, $allowedExts, true)) {
            throw new ApiException(ErrorCode::UploadExtForbidden);
        }

        $bytes = base64_decode(substr($imgdata, strlen($m[1])), true);
        if ($bytes === false || $bytes === '') {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if (strlen($bytes) > (int) $config[$type . '_max_size']) {
            throw new ApiException(ErrorCode::UploadTooLarge);
        }

        return $this->publish($this->storeImage($bytes, $this->detectMime($bytes), $allowedExts, (int) $config['image_quality'], 'imgdata.' . $ext, $mid, $rid, $thumb));
    }

    /**
     * 上传结果补 `url`（显示用的公开地址，编辑器正文插图用，）与 `file`（表单字段存库的值，v10 `$data['file']`），
     * 并按 `upload.mode` 把文件推给 v10 上传驱动。
     *
     * - 驱动推送成功：`url` = 驱动地址，`file` = 把开头的 `http:`/`https:` 换成 `mac:`（v10 存库形态）；annex 行记 `remote_url`；
     *   `upload.keep_local=false` 时删除对象存储副本（v10 各驱动 `empty($this->config['keep_local']) && @unlink()`）。
     * - 秒传命中、annex 已有 `remote_url`：直接复用，不重推（对象存储副本可能已删）。
     * - 驱动失败（返回 null 或抛异常）：照 v10 回落，`url`/`file` 同没有驱动，并记 warning 日志（带 trace id）。
     * - 没有驱动（`local`/`remote`，或该驱动未实现）：`url` 在 `remote` 时为 `remoteurl . path`（同前台 `mac_url_img()`，不补斜杠），
     *   否则为附件所在磁盘的公开前缀 + `/` + `path`；磁盘没有公开前缀、`path` 段不合法时为 null（{@see LegacyUploadUrl::forKey()}）。
     *   `file` = `path`。
     *
     * 缩略图（`thumbs`）逐张同样处理（v10 `Upload.php:245-247` 缩略图也过 `api()`），不登记 annex。
     *
     * @param array<string, mixed> $annex
     *
     * @return array<string, mixed>
     */
    public function publish(array $annex): array
    {
        $upload = $this->configService->get('upload');
        $mode   = (string) $upload['mode'];
        $driver = $this->driverRegistry->get($mode);
        $disk   = (string) ($annex['disk'] ?? '');
        $path   = (string) ($annex['path'] ?? '');

        $remote = null;
        if ($driver !== null) {
            $remote = is_string($annex['remote_url'] ?? null) && $annex['remote_url'] !== ''
                ? $annex['remote_url']
                : $this->pushToDriver($driver, $mode, $disk, $path, (string) ($annex['mime'] ?? ''), (bool) $upload['keep_local']);
            if ($remote !== null && ($annex['remote_url'] ?? null) !== $remote) {
                Db::name('annex')->where('id', (int) $annex['id'])->update(['remote_url' => $remote]);
                $annex['remote_url'] = $remote;
            }
        }
        [$annex['url'], $annex['file']] = $this->resultAddress($remote, $upload, $disk, $path);

        if (isset($annex['thumbs']) && is_array($annex['thumbs'])) {
            foreach ($annex['thumbs'] as $i => $thumb) {
                $thumbPath   = (string) ($thumb['path'] ?? '');
                $thumbRemote = $driver === null ? null : $this->pushToDriver($driver, $mode, $disk, $thumbPath, (string) ($annex['mime'] ?? ''), (bool) $upload['keep_local']);
                $address     = $this->resultAddress($thumbRemote, $upload, $disk, $thumbPath);

                $annex['thumbs'][$i]['url']  = $address[0];
                $annex['thumbs'][$i]['file'] = $address[1];
            }
        }

        return $annex;
    }

    /**
     * @param array<string, mixed> $upload
     *
     * @return array{0: string|null, 1: string}
     */
    private function resultAddress(?string $remote, array $upload, string $disk, string $path): array
    {
        if ($remote !== null) {
            return [$remote, (string) preg_replace('#^https?:#i', 'mac:', $remote)];
        }
        if ((string) $upload['mode'] === 'remote') {
            return [LegacyUploadUrl::safeSegments($path) === null ? null : (string) $upload['remoteurl'] . $path, $path];
        }

        return [LegacyUploadUrl::forKey($path, $disk), $path];
    }

    /** 驱动失败（返回 null、返回非 http(s) 地址或抛异常）返回 null 并记日志，照 v10 回落对象存储。 */
    private function pushToDriver(driver\UploadDriverInterface $driver, string $mode, string $disk, string $path, string $mime, bool $keepLocal): ?string
    {
        $traceId = (string) (request()->traceId ?? '');
        try {
            $bytes  = (string) Filesystem::disk($disk)->read($path);
            $remote = $driver->submit($path, $bytes, $mime);
        } catch (Throwable $e) {
            Log::warning("上传驱动 {$mode} 推送失败，回落对象存储：trace_id={$traceId} path={$path} " . $e::class);

            return null;
        }
        if ($remote === null || preg_match('#^https?://#i', $remote) !== 1) {
            Log::warning("上传驱动 {$mode} 推送失败，回落对象存储：trace_id={$traceId} path={$path}");

            return null;
        }
        if (!$keepLocal) {
            try {
                Filesystem::disk($disk)->delete($path);
            } catch (Throwable $e) {
                Log::warning("上传驱动 {$mode} 推送成功但删除对象存储副本失败：trace_id={$traceId} path={$path} " . $e::class);
            }
        }

        return $remote;
    }

    /**
     * 编辑器粘贴远程图片场景（阶段 13「系统设置与外部整合」计划任务包
     * 13B「编辑器集成」）：调用方（`RemoteUploadService`）已经用
     * `SafeHttpClient` 完成 SSRF 校验与下载，本方法把下载到手的字节交给
     * 与 `store()` 完全相同的三件套（扩展名白名单 + `finfo` 真实 MIME
     * 嗅探 + `ImageRecoder` 重编码）+ 附件台账登记/秒传去重——不新增第二条
     * 落地路径，直接复用 {@see self::storeImage()}。
     *
     * 与 `store()` 的唯一差异：不做"声明扩展名"预检。多媒体/图床类远程
     * URL 大量走无扩展名的动态路由（如 `/i/abc123`），若照搬 `store()`
     * 先校验 `$claimedExt` 会把这类合法图片一律拒收；真正的扩展名白名单
     * 判定改为在 `storeImage()` 内部按 `finfo` 嗅探出的真实格式核对——
     * 认的是内容而不是 URL 文本，比信任 URL 声明的扩展名更严格，不是
     * 放松。
     *
     * @return array<string, mixed>
     *
     * @throws ApiException upload_mime_mismatch（非受支持图片格式/该格式
     *                        不在当前生效白名单内）/ upload_image_recode_failed
     *                        / upload_webp_animation_invalid / upload_webp_too_complex
     */
    public function storeRemoteImage(string $bytes, string $sourceUrl, ?int $mid, ?int $rid, bool $thumb = false): array
    {
        if ($bytes === '') {
            throw new ApiException(ErrorCode::UploadMimeMismatch);
        }

        $config      = $this->configService->get('upload');
        $allowedExts = (array) $config['image_exts'];
        $realMime    = $this->detectMime($bytes);

        $urlPath      = (string) (parse_url($sourceUrl, PHP_URL_PATH) ?? '');
        $originalName = $this->sanitizeOriginalName(basename($urlPath));

        return $this->storeImage($bytes, $realMime, $allowedExts, (int) $config['image_quality'], $originalName, $mid, $rid, $thumb);
    }

    /**
     * `$thumb` 同 {@see self::store()}：为真时按 `upload.thumb*` 生成缩略图，返回值多一个 `thumbs` 键（AI 封面用，）。
     *
     * @return array<string,mixed>
     */
    public function storeGeneratedImage(string $bytes, ?int $mid, ?int $rid, bool $thumb = false): array
    {
        if ($bytes === '') {
            throw new ApiException(ErrorCode::UploadMimeMismatch);
        }
        $config = $this->configService->get('upload');

        return $this->storeImage(
            $bytes,
            $this->detectMime($bytes),
            (array) $config['image_exts'],
            (int) $config['image_quality'],
            'ai-cover.png',
            $mid,
            $rid,
            $thumb,
        );
    }

    /**
     * @param array<int, string> $allowedExts
     *
     * @return array<string, mixed>
     */
    private function storeImage(string $bytes, string $realMime, array $allowedExts, int $quality, string $originalName, ?int $mid, ?int $rid, bool $thumb = false): array
    {
        if (!ImageRecoder::supportsMime($realMime)) {
            // 取舍 3：扩展名声称是图片，但真实内容不是受支持的图片格式
            // （含 `.jpg` 实为纯文本/脚本、`svg` 这类"内容本身就不该被当
            // 图片解码"的情形）。
            throw new ApiException(ErrorCode::UploadMimeMismatch);
        }

        $targetExt = ImageRecoder::MIME_TO_EXT[$realMime];
        if (!in_array($targetExt, $allowedExts, true)) {
            // 真实格式本身合法，但站长没有把这个具体格式放进该类型的白名单
            // （如关闭了 gif，但上传的确实是一张 gif 图）。
            throw new ApiException(ErrorCode::UploadMimeMismatch);
        }

        try {
            $recoded = $this->watermarkService->recode($bytes, $realMime, $quality);
        } catch (GifLimitExceededException) {
            // ：动图超过重编码上限是可预期的输入问题，422 告诉站长原因，不再落成 500 `internal_error`。
            throw new ApiException(ErrorCode::UploadGifTooComplex);
        } catch (GifAnimationInvalidException) {
            // ：动图 GIF 结构非法/截断/越界，独立错误码（对齐 WebP #2050）。
            throw new ApiException(ErrorCode::UploadGifAnimationInvalid);
        } catch (WebpAnimationLimitExceededException) {
            // ：动图 WebP 帧数/画布/总像素超限，与 GIF 同量级上限。
            throw new ApiException(ErrorCode::UploadWebpTooComplex);
        } catch (WebpAnimationInvalidException) {
            // ：动图 WebP 结构非法/损坏/截断/越界/无帧，独立错误码，不再混入 mime 语义。
            throw new ApiException(ErrorCode::UploadWebpAnimationInvalid);
        }
        if ($recoded === null) {
            // ：finfo 认定是图片但 GD 解码/重编码失败，独立于「真实 MIME 与扩展名不符」。
            throw new ApiException(ErrorCode::UploadImageRecodeFailed);
        }

        $hash = hash('sha256', $recoded['bytes']);
        $path = $this->buildStorageKey($hash, $recoded['ext']);

        $annex = $this->annexService->storeOrReuse([
            'disk'          => 's3',
            'path'          => $path,
            'hash'          => $hash,
            'size'          => strlen($recoded['bytes']),
            'mime'          => $recoded['mime'],
            'ext'           => $recoded['ext'],
            'original_name' => $originalName,
            'mid'           => $mid,
            'rid'           => $rid,
        ], $recoded['bytes']);

        if ($thumb) {
            // 秒传命中已有台账行时 `path` 是当初落盘的那个键，缩略图跟着它走。
            $annex['thumbs'] = $this->thumbnailService->generate(Filesystem::disk((string) $annex['disk']), (string) $annex['path'], $recoded['bytes'], $recoded['ext']);
        }

        return $annex;
    }

    /**
     * @return array<string, mixed>
     */
    private function storeOpaqueFile(string $bytes, string $realMime, string $ext, string $originalName, ?int $mid, ?int $rid): array
    {
        foreach (self::DANGEROUS_MIME_NEEDLES as $needle) {
            if (str_contains($realMime, $needle)) {
                throw new ApiException(ErrorCode::UploadMimeMismatch);
            }
        }
        // ：SVG/HTML/XHTML 等活动内容套白名单扩展名上传，同域打开即执行脚本
        if (UploadContentType::isActive($realMime, $ext)) {
            throw new ApiException(ErrorCode::UploadMimeMismatch);
        }
        if ($this->hasScriptSignature($bytes)) {
            throw new ApiException(ErrorCode::UploadMimeMismatch);
        }

        $hash = hash('sha256', $bytes);
        $path = $this->buildStorageKey($hash, $ext);

        return $this->annexService->storeOrReuse([
            'disk'          => 's3',
            'path'          => $path,
            'hash'          => $hash,
            'size'          => strlen($bytes),
            'mime'          => $realMime,
            'ext'           => $ext,
            'original_name' => $originalName,
            'mid'           => $mid,
            'rid'           => $rid,
            // ：存储层的 Content-Type 按扩展名取固定值，不让它按内容嗅探
            'content_type' => UploadContentType::forExtension($ext),
        ], $bytes);
    }

    /** {@see self::SCRIPT_SIGNATURE}：小于 1024 字节时整份扫描，否则头尾各 512 字节拼起来扫描（同 v10）。 */
    private function hasScriptSignature(string $bytes): bool
    {
        $sample = strlen($bytes) > self::SIGNATURE_SCAN_BYTES * 2
            ? substr($bytes, 0, self::SIGNATURE_SCAN_BYTES) . substr($bytes, -self::SIGNATURE_SCAN_BYTES)
            : $bytes;

        return preg_match(self::SCRIPT_SIGNATURE, $sample) !== 0;
    }

    /** 取舍 4：存储 key 只由「日期 + 内容哈希 + 白名单扩展名」生成。 */
    private function buildStorageKey(string $hash, string $ext): string
    {
        return sprintf('uploads/%s/%s.%s', date('Ymd'), $hash, $ext);
    }

    private function detectMime(string $bytes): string
    {
        $info = new finfo(FILEINFO_MIME_TYPE);
        $mime = $info->buffer($bytes);

        return $mime === false ? 'application/octet-stream' : $mime;
    }

    /**
     * 取舍 4：原始文件名只作展示字段，绝不参与存储路径生成。剥离目录
     * 成分（挡 `../../evil.php` 这类路径穿越尝试——`basename()` 之后只剩
     * `evil.php`，且这串文本本来就不会被用来生成路径）、剥离
     * `FormatCharGuard` 判定的控制/格式字符（含 NUL），并截断到列宽上限；
     * 净化后为空串（原始输入整串都是被剥离的字符）时回退到固定占位符，
     * 保证台账里始终有个可读的展示值。
     */
    private function sanitizeOriginalName(string $rawName): string
    {
        $name = basename(str_replace('\\', '/', $rawName));
        $name = FormatCharGuard::strip($name);
        $name = mb_substr($name, 0, self::ORIGINAL_NAME_MAX_LENGTH);

        return $name === '' ? 'file' : $name;
    }
}
