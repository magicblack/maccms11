<?php

declare(strict_types=1);

namespace app\common\service\ai;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\service\http\BlockedUrlException;
use app\common\service\http\NetworkException;
use finfo;
use think\facade\Log;

/**
 * 会员语音转写：`POST /api/ai/voice/transcriptions`。v10 无此能力；
 * `config.ai.asr_endpoint` 与 `asr_secret` 任一为空即「未配置」，503 `ai_asr_unavailable`。
 *
 * 校验全是拒绝式（422，上游不被调用）：大小 ≤ `asr_max_bytes`；按**内容**嗅探的 MIME 在 {@see MIME_ALLOWLIST} 里（不信客户端声明）；
 * 客户端声明的时长 ≤ `asr_max_seconds`（服务端不解码音频，真正的硬上限是字节数）。之后站点级花费预算（`AiBudgetGuard::hasSpendBudgetRemaining('ai')`，
 * 达到 `daily_spend_limit_cents` 即 429 `ai_daily_quota_exceeded` 且不计次数、不扣额度）→ 站点级日调用次数（`assertDailyCallBudget('ai')`）
 * 与会员额度（`AiMemberQuotaService::charge(…, 'ai_asr')`）；成功拿到文本后 `recordSpend((int) asr_cost_cents, 'ai')`；
 * 上游失败 502 `ai_asr_failed` 并退还额度、不记花费。
 *
 * ：进上游**之前**先占一个在途名额（`MemberAsrConcurrencyGate`，Valkey 计数，会员维度），超 `asr_concurrency`
 * 即 429 `ai_asr_busy`——必须在 `file_get_contents()` 之前拒绝，否则并发请求已经各自把音频读进内存了。
 * 名额在 `finally` 释放（422/429/502 都会归零），进程异常退出靠键 TTL 自愈。
 * 音频在内存里转发，不落节点磁盘（PHP 上传临时文件由 SAPI 在请求结束时删除）。
 */
final class MemberAsrService
{
    /** 按内容嗅探（`finfo`）的音频 MIME 白名单；浏览器 MediaRecorder 的 webm 常被识别为 `video/webm`。 */
    public const MIME_ALLOWLIST = [
        'audio/webm', 'video/webm', 'audio/ogg', 'audio/mpeg', 'audio/mp4', 'audio/x-m4a', 'video/mp4',
        'audio/wav', 'audio/x-wav', 'audio/flac', 'audio/x-flac',
    ];

    public function __construct(
        private readonly ConfigService $configService,
        private readonly AiBudgetGuard $budgetGuard,
        private readonly AiMemberQuotaService $quotaService,
        private readonly AiAsrClient $client,
        private readonly MemberAsrConcurrencyGate $gate,
    ) {
    }

    /**
     * @return array{text: string}
     *
     * @throws ApiException ai_asr_unavailable（503）、validation_failed（422）、ai_asr_busy（429）、
     *                      ai_daily_quota_exceeded（429，调用次数或花费上限触发）/ ai_member_quota_exceeded（429）、
     *                      ai_asr_failed（502）、dependency_unavailable（503）
     */
    public function transcribe(int $userId, ?string $audioPath, ?string $language, ?float $duration): array
    {
        $cfg    = $this->configService->get('ai');
        $base   = trim((string) ($cfg['asr_endpoint'] ?? ''));
        $secret = trim((string) ($cfg['asr_secret'] ?? ''));
        if ($base === '' || $secret === '') {
            throw new ApiException(ErrorCode::AiAsrUnavailable);
        }
        // ：在读取音频之前占名额；超限直接 429，此时还没有把文件读进内存、没有扣额度、没有计站点调用次数。
        $this->gate->acquire($userId);

        try {
            // 先看大小再读进内存。
            $size = $audioPath === null ? false : @filesize($audioPath);
            if ($size === false || $size === 0 || $size > (int) $cfg['asr_max_bytes']) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $audio = (string) file_get_contents((string) $audioPath);
            $mime  = (string) (new finfo(FILEINFO_MIME_TYPE))->buffer($audio);
            if (!in_array($mime, self::MIME_ALLOWLIST, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            if ($language !== null && preg_match('/\A[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})?\z/', $language) !== 1) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            if ($duration !== null && ($duration <= 0 || $duration > (int) $cfg['asr_max_seconds'])) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }

            // ：花费预算检查放在调用次数与会员额度之前——预算已打满时不发起调用、不计站点次数、不扣会员额度。
            if (!$this->budgetGuard->hasSpendBudgetRemaining('ai')) {
                throw new ApiException(ErrorCode::AiDailyQuotaExceeded);
            }
            $this->budgetGuard->assertDailyCallBudget('ai');
            $ledgerId = $this->quotaService->charge($userId, 'ai_asr');

            try {
                $text = $this->client->transcribe($base, $secret, (string) $cfg['asr_model'], $audio, $mime, $language);
            } catch (AiAsrException|NetworkException|BlockedUrlException|AiTestEnvironmentBlockedException $e) {
                $reason = $e instanceof AiAsrException ? $e->reason : get_class($e);
                Log::record('ai.asr 转写失败：' . $reason . ' lang=' . (string) ($language ?? '') . ' mime=' . $mime . ' bytes=' . $size, 'warning');
                $this->quotaService->refund($ledgerId);

                throw new ApiException(ErrorCode::AiAsrFailed);
            }

            // ：只有成功拿到文本才记花费；失败/502 不记（额度已在上面的 catch 退还）。默认 0 = 不计量（recordSpend 对 <=0 是空操作）。
            $this->budgetGuard->recordSpend((int) $cfg['asr_cost_cents'], 'ai');

            return ['text' => $text];
        } finally {
            $this->gate->release($userId);
        }
    }
}
