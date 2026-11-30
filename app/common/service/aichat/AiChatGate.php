<?php

declare(strict_types=1);

namespace app\common\service\aichat;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\captcha\VerifyChallengeService;
use app\common\service\ConfigService;

/**
 * `POST /api/ai/chat` 的前置门槛。
 *
 * 顺序（先便宜、先挡滥用）：未开启 -> 问题为空/超长 -> IP 窗口限频（429 + `Retry-After`）-> 登录门（`require_login` 且未登录 401）
 * -> 匿名会话窗口（超过 `anon_captcha_after` 后须带有效 `X-Verify-Token` 类型 `ai_chat`，否则 403）-> 当日预算（503）-> 熔断（503）。
 * 登录会员不受匿名会话窗口约束，仍受 IP 窗口、预算、熔断约束。Valkey 不可用时（限频/预算/熔断任一）fail-closed 为 503，见 {@see AiChatLimiter}。
 *
 * **与 v10 的差异**：(类别 1) 匿名会话身份用「IP」而非 PHP session_id（v11 无服务端会话）；(类别 1) `__token__` 表单 CSRF 不适用于无状态 JSON API，不实现。
 */
final class AiChatGate
{
    public const DENY_DISABLED = 'disabled';

    public const DENY_EMPTY = 'empty';

    public const DENY_TOO_LONG = 'too_long';

    public const DENY_RATE_LIMITED = 'rate_limited';

    public const DENY_LOGIN = 'login';

    public const DENY_CAPTCHA = 'captcha';

    public const DENY_DAILY_BUDGET = 'daily_budget';

    public const DENY_CIRCUIT_OPEN = 'circuit_open';

    public function __construct(
        private readonly ConfigService $configService,
        private readonly AiChatLimiter $limiter,
        private readonly VerifyChallengeService $verifyChallengeService,
    ) {
    }

    /**
     * @throws ApiException
     */
    public function assertAllowed(string $question, string $ip, bool $loggedIn, ?string $verifyToken): void
    {
        $denied = $this->deny($question, $ip, $loggedIn, $verifyToken);
        if ($denied === null) {
            return;
        }

        throw match ($denied['reason']) {
            self::DENY_DISABLED     => new ApiException(ErrorCode::NotFound),
            self::DENY_EMPTY        => new ApiException(ErrorCode::ValidationFailed, (string) lang('ai_chat.question_empty')),
            self::DENY_TOO_LONG     => new ApiException(ErrorCode::ValidationFailed, (string) lang('ai_chat.question_too_long', ['max' => $denied['max_chars']])),
            self::DENY_RATE_LIMITED => new ApiException(ErrorCode::TooManyRequests, null, ['Retry-After' => (string) $denied['retry_after']]),
            self::DENY_LOGIN        => new ApiException(ErrorCode::Unauthenticated),
            self::DENY_CAPTCHA      => new ApiException(ErrorCode::AiChatCaptchaRequired),
            self::DENY_DAILY_BUDGET => new ApiException(ErrorCode::AiChatDailyExceeded),
            default                 => new ApiException(ErrorCode::AiChatCircuitOpen),
        };
    }

    /**
     * 同 {@see assertAllowed()} 的顺序判定，不抛异常，返回第一个拒绝原因（放行返回 `null`）。v10 旧入口 `index.php/ajax/ai_chat`
     * 按 v10 的 `code` 输出，所以需要原因与附带数值，而不是 v11 错误码。
     *
     * @return array{reason: string, retry_after: int, max_chars: int, used: int, limit: int}|null
     */
    public function deny(string $question, string $ip, bool $loggedIn, ?string $verifyToken): ?array
    {
        $cfg = $this->configService->get('ai_search');
        if (!(bool) $cfg['enabled']) {
            return self::denied(self::DENY_DISABLED);
        }
        $question = trim($question);
        if ($question === '') {
            return self::denied(self::DENY_EMPTY);
        }
        // 0 = 站长不设上限，仍封顶 8000 字（与配置上限一致），避免超大提示词。
        $maxChars = (int) $cfg['max_question_chars'] > 0 ? (int) $cfg['max_question_chars'] : 8000;
        if (mb_strlen($question) > $maxChars) {
            return self::denied(self::DENY_TOO_LONG, ['max_chars' => $maxChars]);
        }

        $hit = $this->limiter->checkHit($ip);
        if (!$hit['allowed']) {
            return self::denied(self::DENY_RATE_LIMITED, ['retry_after' => max(1, $hit['retry_after'])]);
        }

        if (!$loggedIn) {
            if ((bool) $cfg['require_login']) {
                return self::denied(self::DENY_LOGIN);
            }
            $sess = $this->limiter->checkSession($ip);
            if (!$sess['allowed'] && !$this->verifyChallengeService->check('ai_chat', $verifyToken)) {
                return self::denied(self::DENY_CAPTCHA, ['retry_after' => max(1, $sess['retry_after'])]);
            }
        }

        $budget = $this->limiter->checkDailyBudget();
        if (!$budget['allowed']) {
            return self::denied(self::DENY_DAILY_BUDGET, ['used' => $budget['used'], 'limit' => $budget['limit']]);
        }
        if (!$this->limiter->checkCircuit()['closed']) {
            return self::denied(self::DENY_CIRCUIT_OPEN);
        }

        return null;
    }

    /**
     * @param array<string, int> $extra
     *
     * @return array{reason: string, retry_after: int, max_chars: int, used: int, limit: int}
     */
    private static function denied(string $reason, array $extra = []): array
    {
        return [
            'reason'      => $reason,
            'retry_after' => $extra['retry_after'] ?? 0,
            'max_chars'   => $extra['max_chars']   ?? 0,
            'used'        => $extra['used']        ?? 0,
            'limit'       => $extra['limit']       ?? 0,
        ];
    }
}
