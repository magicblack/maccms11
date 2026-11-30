<?php

declare(strict_types=1);

namespace app\common\service\plugin\aivideo;

use app\common\service\http\ResponseTooLargeException;
use app\common\service\http\SafeHttpClient;

/**
 * MoneyPrinterTurbo REST 客户端，照 v10 `addons/mpt/service/MptClient.php`：路由前缀 `/api/v1`，鉴权 `x-api-key` 请求头。
 * 所有方法返回 `['ok' => bool, 'msg' => string, 'data' => array]`，不抛异常；`msg` 一律经 {@see AivideoSafety::safeMessage()} 脱敏（抹掉 api_key）。
 *
 * 出站走 `SafeHttpClient`：POST、GET、下载都不跟随重定向（请求带着 `x-api-key`，跟随重定向等于把它重放到别的主机）。MPT 通常是站长自建在本机或
 * 内网的服务，v10 对 `api_base` 不做私网拦截，这里照 v10 放行私网（{@see SafeHttpClient::withPrivateNetworkAllowed()}）——地址只来自站长配置，
 * 成片路径经 {@see AivideoSafety::normalizeResultPath()} 丢弃响应里的主机，响应永远无法把请求引到别的主机。`verify_ssl=false` 时关闭证书校验。
 */
final class MptClient
{
    /** MPT 的 `state` 是数字；只用到失败与运行中两档，完成看 progress 与 videos（见 {@see queryTask()}）。 */
    public const STATE_FAILED = -1;

    public const STATE_RUNNING = 4;

    private readonly string $base;

    private readonly string $key;

    private readonly int $timeout;

    private readonly SafeHttpClient $http;

    /**
     * @param array<string, mixed> $config 插件配置（`plugin.aivideo`）
     * @param int                  $maxDownloadBytes 成片下载上限，生产固定 {@see AivideoSafety::MAX_DOWNLOAD_BYTES}；测试可调小
     */
    public function __construct(array $config, SafeHttpClient $http, private readonly int $maxDownloadBytes = AivideoSafety::MAX_DOWNLOAD_BYTES)
    {
        $this->base    = AivideoSafety::normalizeBase((string) ($config['api_base'] ?? ''));
        $this->key     = AivideoSafety::sanitizeHeaderValue((string) ($config['api_key'] ?? ''));
        $this->timeout = AivideoSafety::clampTimeout((int) ($config['timeout'] ?? 20));
        $http          = $http->withPrivateNetworkAllowed();
        $this->http    = ($config['verify_ssl'] ?? true) === false ? $http->withoutTlsVerification() : $http;
    }

    public function isConfigured(): bool
    {
        return $this->base !== '' && $this->key !== '';
    }

    /**
     * 提交生成任务。
     *
     * @param array<string, mixed> $payload
     *
     * @return array{ok: bool, msg: string, data: array<string, mixed>}
     */
    public function submit(array $payload): array
    {
        if (!$this->isConfigured()) {
            return $this->fail(AivideoText::t('err_not_configured'));
        }
        $resp = $this->request('POST', 'api/v1/videos', (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        if ($resp === null) {
            return $this->fail(AivideoText::t('err_unreachable'));
        }
        $taskId = $resp['data']['task_id'] ?? null;
        if (!is_string($taskId)) {
            $msg = AivideoSafety::scalarText($resp['message'] ?? null);

            return $this->fail($msg !== '' ? $msg : AivideoText::t('err_bad_response'));
        }
        $taskId = trim($taskId);
        if (preg_match('/^[A-Za-z0-9_\-]{8,64}$/', $taskId) !== 1) {
            return $this->fail(AivideoText::t('err_bad_response'));
        }

        return ['ok' => true, 'msg' => '', 'data' => ['remote_id' => $taskId]];
    }

    /**
     * 查询任务进度。完成的判据是 progress ≥ 100 且拿到成片路径，**不看 state 字面**（MPT 会先把 state 置 1 而产物还没落盘）；
     * 成片优先取 `videos`（字幕、BGM 已合成的 final-N.mp4），没有才回退 `combined_videos`（v10 同）。
     *
     * @return array{ok: bool, msg: string, data: array<string, mixed>} data: done failed progress path error
     */
    public function queryTask(string $remoteId): array
    {
        if (!$this->isConfigured()) {
            return $this->fail(AivideoText::t('err_not_configured'));
        }
        $remoteId = trim($remoteId);
        if (preg_match('/^[A-Za-z0-9_\-]{8,64}$/', $remoteId) !== 1) {
            return $this->fail(AivideoText::t('err_bad_task_id'));
        }
        $resp = $this->request('GET', 'api/v1/tasks/' . rawurlencode($remoteId));
        if ($resp === null) {
            return $this->fail(AivideoText::t('err_unreachable'));
        }
        $d        = is_array($resp['data'] ?? null) ? $resp['data'] : [];
        $state    = isset($d['state']) && is_numeric($d['state']) ? (int) $d['state'] : self::STATE_RUNNING;
        $progress = max(0, min(100, isset($d['progress']) && is_numeric($d['progress']) ? (int) $d['progress'] : 0));

        $videos = [];
        if (!empty($d['videos']) && is_array($d['videos'])) {
            $videos = $d['videos'];
        } elseif (!empty($d['combined_videos']) && is_array($d['combined_videos'])) {
            $videos = $d['combined_videos'];
        }
        $path = '';
        foreach ($videos as $video) {
            $path = AivideoSafety::normalizeResultPath($video);
            if ($path !== '') {
                break;
            }
        }

        $failed = $state === self::STATE_FAILED;
        $error  = '';
        if ($failed) {
            $error = AivideoSafety::scalarText($d['error'] ?? null);
            if ($error === '' && AivideoSafety::scalarText($d['failed_stage'] ?? null) !== '') {
                $error = 'failed_stage=' . AivideoSafety::scalarText($d['failed_stage']);
            }
            $error = AivideoSafety::safeMessage($error !== '' ? $error : AivideoText::t('err_remote_failed'), [$this->key]);
        }

        return ['ok' => true, 'msg' => '', 'data' => [
            'progress' => $progress,
            'done'     => $progress >= 100 && $path !== '',
            'failed'   => $failed,
            'path'     => $path,
            'error'    => $error,
        ]];
    }

    /**
     * 下载成片写进 `$sink`。`$relPath` 必须是 {@see queryTask()} 返回的、已规范化的路径。超过上限、HTTP 失败或正文不足 256 字节
     * （v10：兜住「200 但正文是一段 JSON 错误」）都算失败，`$sink` 里的内容由调用方丢弃。
     *
     * @param resource $sink
     *
     * @return array{ok: bool, msg: string, data: array<string, mixed>} data: bytes
     */
    public function download(string $relPath, $sink): array
    {
        if (!$this->isConfigured()) {
            return $this->fail(AivideoText::t('err_not_configured'));
        }
        $relPath = AivideoSafety::normalizeResultPath($relPath);
        if ($relPath === '') {
            return $this->fail(AivideoText::t('err_bad_result_path'));
        }
        try {
            $bytes = $this->http->download(
                rtrim($this->base, '/') . '/api/v1/download/' . $relPath,
                $sink,
                $this->maxDownloadBytes,
                $this->headers(),
                10.0,
                (float) max(60, $this->timeout * 6),
            );
        } catch (ResponseTooLargeException) {
            return $this->fail(AivideoText::t('err_download_failed') . '（> ' . $this->maxDownloadBytes . ' bytes）');
        } catch (\Throwable $e) {
            return $this->fail(AivideoText::t('err_download_failed') . '：' . $e->getMessage());
        }
        if ($bytes < 256) {
            return $this->fail(AivideoText::t('err_download_failed'));
        }

        return ['ok' => true, 'msg' => '', 'data' => ['bytes' => $bytes]];
    }

    /**
     * 探活：用一个不存在的 task id 打一次 tasks 接口，拿到 JSON 即连通；401/403 判 Token 不被接受（v10 `ping()`）。
     *
     * @return array{ok: bool, msg: string, data: array<string, mixed>}
     */
    public function ping(): array
    {
        if (!$this->isConfigured()) {
            return $this->fail(AivideoText::t('err_not_configured'));
        }
        try {
            $resp = $this->http->get(rtrim($this->base, '/') . '/api/v1/tasks/mpt-probe-0000', SafeHttpClient::MAX_PAGE_BYTES, $this->headers(), (float) min(10, $this->timeout), (float) $this->timeout, false);
        } catch (\app\common\service\http\NetworkException $e) {
            if (in_array($e->statusCode, [401, 403], true)) {
                return $this->fail(AivideoText::t('err_unauthorized'));
            }
            if ($e->statusCode !== null) {
                return ['ok' => true, 'msg' => AivideoText::t('ping_ok'), 'data' => []];
            }

            return $this->fail(AivideoText::t('err_unreachable'));
        } catch (\Throwable) {
            return $this->fail(AivideoText::t('err_unreachable'));
        }
        $json = json_decode($resp->body, true);
        if (!is_array($json)) {
            return $this->fail(AivideoText::t('err_unreachable'));
        }
        $status = isset($json['status']) && is_numeric($json['status']) ? (int) $json['status'] : 0;
        if ($status === 401 || $status === 403) {
            return $this->fail(AivideoText::t('err_unauthorized'));
        }

        return ['ok' => true, 'msg' => AivideoText::t('ping_ok'), 'data' => []];
    }

    /** @return array<string, string> */
    private function headers(): array
    {
        return ['x-api-key' => $this->key];
    }

    /**
     * @return array<string, mixed>|null 解码后的 JSON；连接失败、非 2xx、不是 JSON 对象时 null
     */
    private function request(string $method, string $path, string $body = ''): ?array
    {
        $url = rtrim($this->base, '/') . '/' . $path;
        try {
            $resp = $method === 'POST'
                ? $this->http->post($url, $body, $this->headers() + ['Content-Type' => 'application/json'], SafeHttpClient::MAX_PAGE_BYTES, (float) min(10, $this->timeout), (float) $this->timeout)
                : $this->http->get($url, SafeHttpClient::MAX_PAGE_BYTES, $this->headers(), (float) min(10, $this->timeout), (float) $this->timeout, false);
        } catch (\Throwable) {
            return null;
        }
        if ($resp->status < 200 || $resp->status >= 300) {
            return null;
        }
        $json = json_decode($resp->body, true);

        return is_array($json) ? $json : null;
    }

    /** @return array{ok: bool, msg: string, data: array<string, mixed>} */
    private function fail(string $detail): array
    {
        return ['ok' => false, 'msg' => AivideoSafety::safeMessage($detail, [$this->key]), 'data' => []];
    }
}
