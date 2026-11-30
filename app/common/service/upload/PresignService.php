<?php

declare(strict_types=1);

namespace app\common\service\upload;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\filesystem\driver\Aws;
use app\common\service\ConfigService;
use RuntimeException;
use think\facade\Filesystem;

/**
 * 预签名直传（阶段 13「系统设置与外部整合」计划任务包 13A，v11 取舍 2）：
 * 默认关闭（`config.upload.presign_enabled`），站长显式开启后
 * `POST /admin/uploads/presign` 才可用；签发的 URL 有效期固定
 * {@see self::EXPIRES_SECONDS}（5 分钟），不做成可配置项——取舍 2 明确写了
 * "不超过 5 分钟"是硬上限，可配置等于站长能把它调大到失去意义。
 *
 * **只对 `subtitle`/`attachment` 两种类型开放**（本类实现者的判断，不是
 * 计划原文逐字规定）：取舍 3 要求图片一律重编码，而重编码必须先拿到完整
 * 字节在服务端解码——直传恰恰是"服务端永远看不到字节"，两者天然矛盾。
 * `image`/`video_cover` 因此排除在预签名直传范围之外，只能走
 * `POST /admin/uploads` 服务端代传。
 *
 * **已知边界（不在本包范围内，见交付报告）**：预签名直传发生在服务端
 * 完全不参与的客户端 ↔ 对象存储直连链路，服务端既不知道最终字节、也就
 * 算不出内容哈希，本方法因此**不会**在 `annex` 表登记任何行——附件台账
 * 与去重/引用/孤儿清理体系目前只覆盖 `POST /admin/uploads` 服务端代传
 * 这一条路径。若后续要求预签名直传的产物也能进台账，需要新增一个"客户端
 * 上传完成后回调登记"的确认端点，这不在本任务包交付范围内。
 */
final class PresignService
{
    /** 允许预签名直传的类型：不含图片/封面（见类文档）；`media` 见 。 */
    public const TYPES = ['subtitle', 'attachment', 'media'];

    /** 取舍 2：预签名有效期硬上限，不做成配置项。 */
    private const EXPIRES_SECONDS = 300;

    public function __construct(private readonly ConfigService $configService)
    {
    }

    /**
     * @return array{url: string, method: string, key: string, headers: array<string, string>, expires_in: int}
     *
     * @throws ApiException upload_presign_disabled / upload_type_invalid / upload_ext_forbidden / upload_too_large / upload_mime_mismatch
     */
    public function presign(string $type, string $filename, string $contentType, int $size): array
    {
        $config = $this->configService->get('upload');

        if (!(bool) $config['presign_enabled']) {
            throw new ApiException(ErrorCode::UploadPresignDisabled);
        }

        if (!in_array($type, self::TYPES, true)) {
            throw new ApiException(ErrorCode::UploadTypeInvalid);
        }

        /** @var array<int, string> $allowedExts */
        $allowedExts = (array) $config[$type . '_exts'];
        $maxSize     = min((int) $config[$type . '_max_size'], (int) $config['presign_max_size']);

        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if ($ext === '' || !in_array($ext, $allowedExts, true)) {
            throw new ApiException(ErrorCode::UploadExtForbidden);
        }

        if ($size <= 0 || $size > $maxSize) {
            throw new ApiException(ErrorCode::UploadTooLarge);
        }

        // ：客户端声明的类型先归一小写再判定；签进 PutObject 的 Content-Type 只按扩展名取固定值，不用客户端声明
        $declared = strtolower($contentType);
        foreach (UploadService::DANGEROUS_MIME_NEEDLES as $needle) {
            if (str_contains($declared, $needle)) {
                throw new ApiException(ErrorCode::UploadMimeMismatch);
            }
        }
        if (UploadContentType::isActive($declared, $ext)) {
            throw new ApiException(ErrorCode::UploadMimeMismatch);
        }
        $signedType = UploadContentType::forExtension($ext);

        $disk = Filesystem::disk('s3');
        if (!$disk instanceof Aws) {
            throw new RuntimeException("s3 磁盘驱动不是预期的 Aws 类型，无法签发预签名 URL，实际类型：" . $disk::class);
        }

        $key = sprintf('uploads/presign/%s/%s.%s', date('Ymd'), bin2hex(random_bytes(16)), $ext);

        $command = $disk->s3Client()->getCommand('PutObject', [
            'Bucket'      => $disk->bucketName(),
            'Key'         => $key,
            'ContentType' => $signedType,
        ]);

        $request = $disk->s3Client()->createPresignedRequest($command, '+' . self::EXPIRES_SECONDS . ' seconds');

        return [
            'url'        => (string) $request->getUri(),
            'method'     => 'PUT',
            'key'        => $key,
            'headers'    => ['Content-Type' => $signedType],
            'expires_in' => self::EXPIRES_SECONDS,
        ];
    }
}
