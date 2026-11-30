<?php

declare(strict_types=1);

namespace app\common\service\update;

use app\common\service\http\BlockedUrlException;
use app\common\service\http\NetworkException;
use app\common\service\http\ResponseTooLargeException;
use app\common\service\http\SafeHttpClient;
use Throwable;

/**
 * 制品下载与校验（协议 §9、§8，）。
 *
 * - 只下载清单里的 `artifact.url`；再次校验 https + 已验签信任根的 `official_hosts`（防御性双检）。
 * - 流式写临时文件，内存占用与制品大小无关；超过清单声明大小立即中止（`ResponseTooLargeException`）。
 * - 逐项核对 size 与 sha256，不符即删除临时文件并拒绝；**不解压、不执行、不写运行目录**。
 * - 不跟随重定向（`SafeHttpClient::download()` 的既定语义，3xx 视为连接失败）。
 * - 连接 5 s / 总 30 min（协议 §8 的下载时限），与清单请求的 15 s 分开。
 */
final class ArtifactDownloader
{
    public const DOWNLOAD_TOTAL_TIMEOUT = 1800.0;

    public function __construct(
        private readonly SafeHttpClient $http = new SafeHttpClient(),
        private readonly string $temporaryDirectory = '',
    ) {
    }

    /**
     * @throws UpdateVerificationException
     */
    public function download(VerifiedManifest $manifest, TrustRoot $trustRoot): DownloadedArtifact
    {
        $artifact = $manifest->artifact;
        $this->assertOfficialUrl($artifact['url'], $trustRoot);

        $directory = $this->temporaryDirectory !== '' ? $this->temporaryDirectory : sys_get_temp_dir();
        $path      = tempnam($directory, 'cmsai-update-');
        if ($path === false) {
            throw new UpdateVerificationException(UpdateErrorCode::UNREACHABLE, 'temp file');
        }
        $sink = fopen($path, 'w+b');
        if ($sink === false) {
            @unlink($path);
            throw new UpdateVerificationException(UpdateErrorCode::UNREACHABLE, 'temp file');
        }

        $failure = null;
        try {
            $this->http->download(
                $artifact['url'],
                $sink,
                $artifact['size'],
                [],
                SafeHttpClient::DEFAULT_CONNECT_TIMEOUT,
                self::DOWNLOAD_TOTAL_TIMEOUT,
            );
            $stat = fstat($sink);
            $size = is_array($stat) ? (int) $stat['size'] : -1;
            if ($size !== $artifact['size']) {
                $failure = new UpdateVerificationException(UpdateErrorCode::ARTIFACT_SIZE_MISMATCH);
            }
        } catch (ResponseTooLargeException) {
            $failure = new UpdateVerificationException(UpdateErrorCode::ARTIFACT_SIZE_MISMATCH);
        } catch (BlockedUrlException) {
            $failure = new UpdateVerificationException(UpdateErrorCode::BLOCKED);
        } catch (NetworkException) {
            $failure = new UpdateVerificationException(UpdateErrorCode::UNREACHABLE);
        } catch (Throwable) {
            $failure = new UpdateVerificationException(UpdateErrorCode::UNREACHABLE);
        } finally {
            fclose($sink);
        }
        if ($failure !== null) {
            @unlink($path);
            throw $failure;
        }

        $sha256 = hash_file('sha256', $path);
        if (!is_string($sha256) || !hash_equals($artifact['sha256'], $sha256)) {
            @unlink($path);
            throw new UpdateVerificationException(UpdateErrorCode::ARTIFACT_HASH_MISMATCH);
        }

        return new DownloadedArtifact($path, $artifact['size'], $sha256);
    }

    /**
     * @throws UpdateVerificationException
     */
    public function assertOfficialUrl(string $url, TrustRoot $trustRoot): void
    {
        if (!self::isOfficialUrl($url, $trustRoot)) {
            throw new UpdateVerificationException(UpdateErrorCode::SOURCE_NOT_OFFICIAL);
        }
    }

    private static function isOfficialUrl(string $url, TrustRoot $trustRoot): bool
    {
        $parts = parse_url($url);
        if ($parts === false) {
            return false;
        }
        if (strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
            return false;
        }
        if (!isset($parts['host']) || $parts['host'] === '') {
            return false;
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        return $trustRoot->allowsHost($parts['host'], $parts['port'] ?? null);
    }
}
