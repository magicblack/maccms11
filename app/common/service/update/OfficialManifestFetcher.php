<?php

declare(strict_types=1);

namespace app\common\service\update;

use app\common\service\http\BlockedUrlException;
use app\common\service\http\NetworkException;
use app\common\service\http\ResponseTooLargeException;
use app\common\service\http\SafeHttpClient;
use Throwable;

/**
 * 拉取官方清单信封（协议 §6.5、§8，）。
 *
 * - 只允许 `https`，host 必须精确命中**已验签信任根**的 `official_hosts`（端口空或 443）。
 * - 出站走既有 `SafeHttpClient`（协议白名单、SSRF、私网拦截），5 s 连接 / 15 s 总耗时。
 * - 响应体上限 64 KiB；**不跟随重定向**（3xx 一律按不可达拒绝，比「逐跳复检」更严）。
 * - 失败只映射协议错误码，不抛上游正文；日志由调用方按 §14.2 处理。
 */
final class OfficialManifestFetcher
{
    public function __construct(private readonly SafeHttpClient $http = new SafeHttpClient())
    {
    }

    /**
     * @throws UpdateVerificationException
     */
    public function fetch(string $url, TrustRoot $trustRoot): string
    {
        $this->assertOfficialUrl($url, $trustRoot);

        try {
            $response = $this->http->get(
                $url,
                UpdateManifestVerifier::MAX_MANIFEST_BYTES,
                ['Accept' => 'application/json'],
                SafeHttpClient::DEFAULT_CONNECT_TIMEOUT,
                15.0,
                false,
            );
        } catch (ResponseTooLargeException) {
            throw new UpdateVerificationException(UpdateErrorCode::MANIFEST_TOO_LARGE);
        } catch (BlockedUrlException) {
            throw new UpdateVerificationException(UpdateErrorCode::BLOCKED);
        } catch (NetworkException) {
            throw new UpdateVerificationException(UpdateErrorCode::UNREACHABLE);
        } catch (Throwable) {
            throw new UpdateVerificationException(UpdateErrorCode::UNREACHABLE);
        }

        if ($response->status !== 200) {
            throw new UpdateVerificationException(UpdateErrorCode::UNREACHABLE, 'status');
        }
        if (strlen($response->body) > UpdateManifestVerifier::MAX_MANIFEST_BYTES) {
            throw new UpdateVerificationException(UpdateErrorCode::MANIFEST_TOO_LARGE);
        }

        return $response->body;
    }

    /**
     * 供调用方在展示/落库前单独校验检查源；配置保存时同一判断映射 422。
     *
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
