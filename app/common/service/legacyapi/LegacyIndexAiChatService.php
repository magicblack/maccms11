<?php

declare(strict_types=1);

namespace app\common\service\legacyapi;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\aichat\AiChatGate;
use app\common\service\aichat\AiChatService;
use app\common\util\ClientIp;
use app\common\util\LegacyApiEnvelope;
use app\Request;
use think\Response;
use Throwable;

/**
 * v10 旧地址 `index.php/ajax/ai_chat`。v10 默认模板
 * `index/ai_chat.html` + `asset/js/ai-chat.js` 以 JSON POST `{question, mid, limit, session_id, __token__}`，只认 `code===1 && data`。
 *
 * 门槛与原生 `POST /api/ai/chat` 共用 {@see AiChatGate::deny()}，载荷共用 {@see AiChatService::buildPayload()}；本类只把拒绝原因
 * 换成 v10 的 `code`/`msg`/HTTP 状态，失败时 `data` 照 v10 `AiChatService::emptyPayload()` 给空载荷。
 *
 * 偏离 v10：(类别 1) 不校验 `__token__`（v10 不匹配回 1002；v11 无 PHP session，取不到会话令牌）；(类别 1) 匿名窗口身份用 IP、
 * 验证凭证走 `X-Verify-Token`（v10 用 session_id 与 session `ai_chat_verify`）；`ai_search.enabled` 关时回 `code:1` + 空载荷
 * （v10 不判断开关；v10 默认模板开关关闭时不展示 AI 入口，正常使用不会请求，口径同 `docs/contracts/ai-chat.md`「对话页」）；
 * `max_question_chars=0` 时仍封顶 8000 字（v10 不限）。后两条只在非正常使用下可见。
 */
final class LegacyIndexAiChatService
{
    /** v10 `Ajax::ai_chat()` mid 白名单（`:1058`），不在其中按 0（全部）处理；13 是 v10 漫画，由 `AiChatCatalog::normalizeMid()` 换成 12。 */
    private const MIDS = [0, 1, 2, 3, 8, 9, 11, 12, 13];

    public function __construct(
        private readonly AiChatGate $gate,
        private readonly AiChatService $chatService,
        private readonly LegacyApiSupport $support,
    ) {
    }

    /**
     * @param array<string, mixed> $params 查询串、表单/JSON 体与路径参数的合并（v10 `readAiChatPayload()`：体里没有时 `question` 取 `wd`）
     */
    public function chat(array $params, Request $request): Response
    {
        $question = $params['question'] ?? ($params['wd'] ?? '');
        $question = trim(LegacyApiSupport::filterXss($question));
        if ($question === '') {
            return self::fail(1001, 'question is empty');
        }

        $verifyToken = $request->header('X-Verify-Token');
        try {
            $denied = $this->gate->deny($question, ClientIp::resolve($request), $this->support->currentUserId($request) > 0, is_string($verifyToken) ? $verifyToken : null);
        } catch (ApiException $e) {
            // Valkey 不可用时限频/预算/熔断 fail-closed 为 `ai_chat_circuit_open`（{@see \app\common\service\aichat\AiChatLimiter}）。
            if ($e->code() !== ErrorCode::AiChatCircuitOpen) {
                throw $e;
            }
            $denied = ['reason' => AiChatGate::DENY_CIRCUIT_OPEN, 'retry_after' => 0, 'max_chars' => 0, 'used' => 0, 'limit' => 0];
        }
        if ($denied !== null) {
            return $this->denied($denied);
        }

        $mid = is_numeric($params['mid'] ?? null) ? (int) $params['mid'] : 0;
        if (!in_array($mid, self::MIDS, true)) {
            $mid = 0;
        }
        $limit = is_numeric($params['limit'] ?? null) ? (int) $params['limit'] : 0;
        if ($limit < 1) {
            $limit = 6;
        } elseif ($limit > 12) {
            $limit = 12;
        }

        try {
            $payload = $this->chatService->buildPayload($question, $mid, $limit);
        } catch (Throwable) {
            return self::fail(5001, 'ai_chat payload build failed');
        }

        return LegacyApiEnvelope::raw(['code' => 1, 'msg' => 'ok', 'data' => $payload]);
    }

    /**
     * @param array{reason: string, retry_after: int, max_chars: int, used: int, limit: int} $denied
     */
    private function denied(array $denied): Response
    {
        $retry = $denied['retry_after'];

        return match ($denied['reason']) {
            AiChatGate::DENY_DISABLED     => LegacyApiEnvelope::raw(['code' => 1, 'msg' => 'ok', 'data' => self::emptyPayload()]),
            AiChatGate::DENY_EMPTY        => self::fail(1001, 'question is empty'),
            AiChatGate::DENY_TOO_LONG     => self::fail(1003, 'question exceeds maximum length'),
            AiChatGate::DENY_RATE_LIMITED => self::fail(429, 'Too many requests. Please try again in ' . $retry . ' seconds.', ['retry_after' => $retry])->code(429)->header(['Retry-After' => (string) $retry]),
            AiChatGate::DENY_LOGIN        => self::fail(1003, LegacyLang::t('index/no_login')),
            AiChatGate::DENY_CAPTCHA      => self::fail(1004, LegacyLang::t('index/ai_chat_captcha_required'), ['captcha_required' => true, 'retry_after' => $retry]),
            AiChatGate::DENY_DAILY_BUDGET => self::fail(5031, LegacyLang::t('index/ai_chat_daily_exceeded'), ['daily_exceeded' => true, 'used' => $denied['used'], 'limit' => $denied['limit']])->code(503),
            default                       => self::fail(5032, LegacyLang::t('index/ai_chat_circuit_open'), ['circuit_open' => true])->code(503),
        };
    }

    /**
     * @param array<string, mixed> $extra 并入空载荷的附加字段
     */
    private static function fail(int $code, string $msg, array $extra = []): Response
    {
        return LegacyApiEnvelope::raw(['code' => $code, 'msg' => $msg, 'data' => array_merge(self::emptyPayload(), $extra)]);
    }

    /**
     * v10 `AiChatService::emptyPayload()`（`application/common/util/AiChatService.php:135-152`）。
     *
     * @return array<string, mixed>
     */
    private static function emptyPayload(): array
    {
        return [
            'tag'              => '',
            'cms_hit'          => false,
            'cms_count'        => 0,
            'cards'            => [],
            'internal_results' => [],
            'content'          => '',
            'enriched_answer'  => '',
            'related_links'    => [],
            'ai_results'       => [],
            'external_results' => [],
            'external_cards'   => [],
            'suggestions'      => [],
            'trace_id'         => '',
        ];
    }
}
