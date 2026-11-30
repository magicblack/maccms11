<?php

declare(strict_types=1);

namespace app\common\service\aichat;

use app\common\exception\ApiException;
use app\common\service\ai\AiCapabilityUnsupportedException;
use app\common\service\ai\AiCompletionRequest;
use app\common\service\ai\AiDriverRegistry;
use app\common\service\ai\AiMemberQuotaService;
use app\common\service\ai\AiResponseInvalidException;
use app\common\service\ai\AiStreamEvent;
use app\common\service\ai\AiStreamingDriverInterface;
use app\common\service\ai\AiStreamInterruptedException;
use app\common\service\ai\AiTestEnvironmentBlockedException;
use app\common\service\ai\MemberAiImageService;
use app\common\service\aichat\external\ExternalFederationService;
use app\common\service\ConfigService;
use app\common\service\http\BlockedUrlException;
use app\common\service\http\NetworkException;
use think\facade\Log;
use Throwable;

/**
 * AI 找片：一次 `POST /api/ai/responses`。
 *
 * 分两步：{@see prepare()} 在开始输出事件流之前做完会抛普通错误信封的事（会话归属 404、消息上限 409、会员额度 429，并扣会员额度）；
 * {@see run()} 在事件流里执行，失败只发 `response.failed`，不再抛异常。
 *
 * - **快速档**（`fast`）：不调模型。`AiChatService::recall()`（与对话卡片同一套检索与打分，不扩词、不重排）+ 结构化过滤，策略 `fast_catalog_v3`。
 * - **智能档**（`thinking`）：#1176 的流式驱动 + 工具调用循环。服务端工具：`semantic_expand`（复用扩词）、`catalog_search`（召回 + 过滤）、
 *   `rerank`（向量重排）、`external_recall`（站外目录联合）、`present_recommendations`（只接受本轮检索到的影片）、`generate_followups`。
 *   模型调用次数上限 `max(1, ai_search.llm_call_cap)`：到上限后模型仍要工具，就以 `response.completed` + `degraded_reason=step_limit` 结束。
 *   工具里的扩词与向量另走 `AiSearchLlm` 自己的每请求上限（同一个 `llm_call_cap`），所以一次请求的外呼至多 2 × cap。
 *   会员每次智能档扣 1 次会员 AI 用量（`AiMemberQuotaService`，用途 `ai_search_smart`），失败或客户端断开时退还。
 *
 * 客户端断开（写帧后 `connection_aborted()`）时停止：不再调用模型、退还会员额度、不写本轮消息。
 *
 * **客户端工具**：请求 `tools` 声明了的播放器动作（{@see AiClientTools}）才提供给模型。模型调用时核对参数（{@see AiClientTools::prepareCall()}），
 * 通过就暂停工具循环、记一条待回传动作（{@see AiClientActionService}），发 `response.client_action.created`，以 `response.completed`
 * （`status=requires_action`，`pending_action`）结束本轮；前端回传后 {@see run()} 以续接的一轮（`AiResponseTurn::$resume`）接着跑，
 * 同一个步数上限、不再扣会员额度，回答写成会话里的一条助手消息。
 */
final class AiResponsesService
{
    public const MODE_FAST     = 'fast';
    public const MODE_THINKING = 'thinking';

    public const STRATEGY_FAST = 'fast_catalog_v3';

    /** 返回的卡片数上限。 */
    public const RESULT_LIMIT = 12;

    /** 智能档单次模型调用的输出 token 上限。 */
    private const MAX_OUTPUT_TOKENS = 1200;

    /** 追问最多条数与单条长度。 */
    private const MAX_FOLLOWUPS      = 3;
    private const MAX_FOLLOWUP_CHARS = 60;

    public function __construct(
        private readonly ConfigService $configService,
        private readonly AiChatService $chatService,
        private readonly AiSearchService $aiSearch,
        private readonly AiEmbeddingRerank $rerank,
        private readonly ExternalFederationService $federation,
        private readonly AiThreadService $threads,
        private readonly AiChatLimiter $limiter,
        private readonly AiMemberQuotaService $memberQuota,
        private readonly AiStreamingDriverInterface $driver,
        private readonly AiClientActionService $actions,
        private readonly MemberAiImageService $memberImage,
    ) {
    }

    /** 会话与流式响应的开关：`ai_search.enabled` 与 `ai_search.responses_enabled` 都打开。 */
    public function enabled(): bool
    {
        $cfg = $this->configService->get('ai_search');

        return (bool) $cfg['enabled'] && (bool) ($cfg['responses_enabled'] ?? false);
    }

    /**
     * 开始输出事件流之前的准备：确定会话（不是自己的 404、消息已满 409）；智能档的会员先扣 1 次会员 AI 用量（不足 429）。
     *
     * @throws ApiException
     */
    public function prepare(AiThreadOwner $owner, AiResponsesRequest $request): AiResponseTurn
    {
        $owner            = $owner->withGeneratedClientId();
        $responseId       = 'resp_' . bin2hex(random_bytes(12));
        [$thread, $isNew] = $this->threads->resolveForTurn($owner, $request->threadId, $request->previousResponseId, $request->input, $request->searchMode);

        $ledgerId = 0;
        if ($request->searchMode === self::MODE_THINKING && $owner->isMember()) {
            try {
                $this->memberQuota->assertCanSpend($owner->userId);
                $ledgerId = $this->memberQuota->charge($owner->userId, 'ai_search_smart', 1, 'ai_response', $responseId);
            } catch (ApiException $e) {
                if ($isNew) {
                    $this->threads->discardIfEmpty((int) $thread['id']);
                }
                throw $e;
            }
        }

        return new AiResponseTurn($owner, $request, $responseId, (int) $thread['id'], (string) $thread['uid'], $isNew, $ledgerId);
    }

    /** 在事件流里执行一轮。不抛异常（客户端断开时静默返回）。 */
    public function run(AiResponseTurn $turn, AiResponseEventWriter $writer): void
    {
        $finished = false;
        try {
            $writer->emit('response.created', ['response' => $this->responseHead($turn, 'in_progress')]);
            $writer->emit('response.run_event.created', ['run_event' => ['type' => 'run.started', 'label' => (string) lang('ai_chat.r_run_started')]]);

            $result = $turn->request->searchMode === self::MODE_THINKING
                ? $this->runThinking($turn, $writer)
                : $this->runFast($turn, $writer);

            if ($result['error'] !== null) {
                $this->fail($turn, $writer, $result['error'], $result['retryable']);
                $finished = true;

                return;
            }

            if ($result['cards'] !== []) {
                $writer->emit('response.movie_preview.created', ['movies' => $result['cards']]);
            }
            $pending = $result['pending_action'];
            $payload = [
                'strategy'        => $result['strategy'],
                'candidate_count' => $result['candidate_count'],
                'result_count'    => count($result['cards']),
                'sources'         => $result['sources'],
                'followups'       => $result['followups'],
                'degraded'        => $result['degraded_reason'] !== null,
                'degraded_reason' => $result['degraded_reason'],
                'empty_reason'    => $result['cards'] === [] ? $result['empty_reason'] : null,
                'movies'          => $result['cards'],
                // ：本轮 image_generation 建的出图任务（入队时的状态）；会话详情按任务回填最新状态与图片地址。
                'images'         => $result['images'] === [] ? [] : $this->memberImage->statuses($turn->owner->userId, $result['images']),
                'pending_action' => $pending,
            ];
            if ($turn->resume !== null) {
                $this->threads->appendAssistant($turn->threadId, $turn->responseId, $result['text'], $payload);
            } else {
                $this->threads->appendTurn($turn->threadId, $turn->responseId, $turn->request->input, $result['text'], $payload, $turn->request->searchMode);
            }
            $finished = true;
            $writer->emit('response.completed', ['response' => $this->responseHead($turn, $pending !== null ? 'requires_action' : 'completed') + $payload + ['output_text' => $result['text']]]);
        } catch (AiClientDisconnectedException) {
            if (!$finished) {
                $this->rollback($turn);
            }
        } catch (Throwable $e) {
            Log::error('ai_responses.failed ' . $turn->responseId . ' ' . get_class($e) . ': ' . $e->getMessage());
            if (!$finished) {
                try {
                    $this->fail($turn, $writer, 'internal_error', true);
                } catch (AiClientDisconnectedException) {
                }
            }
        }
    }

    /**
     * @return array{cards: list<array<string, mixed>>, candidate_count: int, sources: array<string, mixed>, strategy: string, text: string, followups: list<string>, images: list<int>, degraded_reason: ?string, empty_reason: ?string, error: ?string, retryable: bool, pending_action: array<string, mixed>|null}
     */
    private function runFast(AiResponseTurn $turn, AiResponseEventWriter $writer): array
    {
        $item   = $this->toolStart($writer, 'catalog_recall', 0);
        $recall = $this->chatService->recall($turn->request->input, [], 1, self::RESULT_LIMIT, $turn->request->filter, false);
        $writer->emit('response.movie_tool_progress.created', ['output_index' => 0, 'item_id' => $item, 'progress' => [
            'name'            => 'catalog_recall',
            'strategy'        => self::STRATEGY_FAST,
            'candidate_count' => $recall['candidate_count'],
            'result_count'    => count($recall['cards']),
            'sources'         => $recall['sources'],
        ]]);
        $this->toolDone($writer, 'catalog_recall', 0, $item);

        $text = '';
        if ($recall['cards'] !== []) {
            $text = (string) lang('ai_chat.r_fast_found', ['count' => count($recall['cards'])]);
            $writer->emit('response.output_text.delta', ['item_id' => 'msg_' . substr($turn->responseId, 5), 'output_index' => 1, 'delta' => $text]);
        }

        return [
            'cards'           => $recall['cards'],
            'candidate_count' => $recall['candidate_count'],
            'sources'         => $recall['sources'],
            'strategy'        => self::STRATEGY_FAST,
            'text'            => $text,
            'followups'       => [],
            'images'          => [],
            'degraded_reason' => null,
            'empty_reason'    => $this->emptyReason($recall['sources']),
            'error'           => null,
            'retryable'       => false,
            'pending_action'  => null,
        ];
    }

    /**
     * @return array{cards: list<array<string, mixed>>, candidate_count: int, sources: array<string, mixed>, strategy: string, text: string, followups: list<string>, images: list<int>, degraded_reason: ?string, empty_reason: ?string, error: ?string, retryable: bool, pending_action: array<string, mixed>|null}
     */
    private function runThinking(AiResponseTurn $turn, AiResponseEventWriter $writer): array
    {
        $cfg    = $this->configService->get('ai_search');
        $resume = $turn->resume;
        $state  = $resume !== null ? AiAgentState::fromArray($resume['state']) : new AiAgentState();
        $empty  = ['cards' => [], 'candidate_count' => 0, 'sources' => [], 'strategy' => 'semantic_hybrid', 'text' => '', 'followups' => [], 'images' => [], 'degraded_reason' => null, 'empty_reason' => null, 'pending_action' => null];
        if (strtolower(trim((string) $cfg['provider'])) !== 'openai' || trim((string) $cfg['api_key']) === '') {
            return $empty + ['error' => 'ai_chat_unavailable', 'retryable' => false];
        }

        // ：会员且站长开启了会员文生图时，多提供一个 image_generation 工具（游客不提供：出图要扣会员额度、按会员计并发）。
        // ：再加上请求声明了的客户端工具（它们不走 runTool()，由前端执行）。
        $tools       = array_merge(self::toolDefinitions($turn->owner->isMember() && $this->memberImage->enabled()), AiClientTools::definitions($turn->request->clientTools));
        $base        = rtrim(trim((string) $cfg['api_base']), '/');
        $timeout     = (float) max(3, (int) $cfg['timeout']);
        $cap         = max(1, (int) $cfg['llm_call_cap']);
        $messageItem = 'msg_' . substr($turn->responseId, 5);
        $text        = '';
        $degraded    = null;
        $pending     = null;
        if ($resume !== null) {
            $history   = $resume['history'];
            $history[] = ['role' => 'tool', 'tool_call_id' => $resume['tool_call_id'], 'content' => $resume['tool_result']];
            $calls     = $resume['calls'];
        } else {
            $history   = $this->threads->context($turn->threadId);
            $history[] = ['role' => 'user', 'content' => $turn->request->input];
            $calls     = 0;
        }

        while (true) {
            if ($calls >= $cap) {
                $degraded = 'step_limit';
                break;
            }
            $calls++;
            $request = new AiCompletionRequest(
                endpoint: ($base !== '' ? $base : 'https://api.openai.com/v1') . '/chat/completions',
                secret: trim((string) $cfg['api_key']),
                model: trim((string) $cfg['model']) !== '' ? trim((string) $cfg['model']) : 'gpt-4o-mini',
                prompt: '',
                maxOutputTokens: self::MAX_OUTPUT_TOKENS,
                timeoutSeconds: max(60.0, $timeout),
                driver: AiDriverRegistry::DRIVER_OPENAI_COMPATIBLE,
                systemPrompt: $this->systemPrompt($turn),
                history: $history,
                temperature: 0.3,
                tools: $tools,
                toolChoice: 'auto',
                idleTimeoutSeconds: $timeout,
            );
            try {
                $result = $this->driver->stream($request, function (AiStreamEvent $event) use ($writer, $messageItem): void {
                    if ($event->type === AiStreamEvent::TEXT_DELTA) {
                        $writer->emit('response.output_text.delta', ['item_id' => $messageItem, 'output_index' => 0, 'delta' => $event->text]);
                    } elseif ($event->type === AiStreamEvent::REASONING_DELTA) {
                        $writer->emit('response.reasoning_text.delta', ['item_id' => $messageItem, 'output_index' => 0, 'delta' => $event->text]);
                    }
                });
            } catch (NetworkException|AiStreamInterruptedException|AiResponseInvalidException|AiCapabilityUnsupportedException|BlockedUrlException|AiTestEnvironmentBlockedException $e) {
                $this->limiter->recordLlmCall(false);
                Log::warning('ai_responses.llm_failed ' . $turn->responseId . ' ' . get_class($e) . ': ' . $e->getMessage());

                return $empty + ['error' => 'ai_upstream_failed', 'retryable' => !$e instanceof AiTestEnvironmentBlockedException && !$e instanceof AiCapabilityUnsupportedException && !$e instanceof BlockedUrlException];
            }
            $this->limiter->recordLlmCall(true);
            $text .= $result->text;

            if ($result->toolCalls === []) {
                break;
            }
            $history[]   = ['role' => 'assistant', 'content' => $result->text, 'tool_calls' => array_map(static fn ($c): array => $c->toArray(), $result->toolCalls)];
            $pendingCall = null;
            foreach ($result->toolCalls as $call) {
                if ($pendingCall !== null) {
                    // 已有一个动作在等前端：同一批里后面的调用不执行，告诉模型等回传后再说。
                    $history[] = ['role' => 'tool', 'tool_call_id' => $call->id, 'content' => (string) json_encode(['error' => 'waiting_for_client_action'])];
                    continue;
                }
                if (in_array($call->name, $turn->request->clientTools, true)) {
                    $prepared = AiClientTools::prepareCall($call->name, $call->arguments, $state->versionConfirmed, $turn->request->clientTools);
                    if (isset($prepared['result'])) {
                        $history[] = ['role' => 'tool', 'tool_call_id' => $call->id, 'content' => $prepared['result']];
                    } else {
                        $pendingCall = ['id' => $call->id] + $prepared;
                    }
                    continue;
                }
                $history[] = ['role' => 'tool', 'tool_call_id' => $call->id, 'content' => $this->runTool($turn, $writer, $state, $tools, $call->name, $call->arguments)];
            }
            if ($pendingCall !== null) {
                $pending = $this->actions->create($turn, $pendingCall['action'], $pendingCall['arguments'], $pendingCall['id'], $history, $state, $calls);
                $writer->emit('response.client_action.created', $pending);
                break;
            }
        }

        if ($pending === null && $state->presented === [] && $state->candidates !== []) {
            $state->presented = array_slice(array_values($state->candidates), 0, self::RESULT_LIMIT);
        }
        if ($degraded !== null && $text === '') {
            $text = (string) lang('ai_chat.r_step_limit');
            $writer->emit('response.output_text.delta', ['item_id' => $messageItem, 'output_index' => 0, 'delta' => $text]);
        }

        return [
            'cards'           => $state->presented,
            'candidate_count' => count($state->candidates),
            'sources'         => $state->sources,
            'strategy'        => $turn->request->filter->personName !== '' ? 'person_filter' : ($state->expanded ? 'semantic_hybrid' : 'catalog_search'),
            'text'            => $text,
            'followups'       => $state->followups,
            'images'          => $state->images,
            'degraded_reason' => $degraded,
            'empty_reason'    => $this->emptyReason($state->sources),
            'error'           => null,
            'retryable'       => false,
            'pending_action'  => $pending,
        ];
    }

    /**
     * 执行一个服务端工具，发三个工具事件，返回给模型的工具结果（JSON 字符串）。
     *
     * @param list<array{name: string, description: string, parameters: array<string, mixed>}> $tools 本轮提供给模型的工具
     */
    private function runTool(AiResponseTurn $turn, AiResponseEventWriter $writer, AiAgentState $state, array $tools, string $name, string $arguments): string
    {
        $index = ++$state->outputIndex;
        $args  = json_decode($arguments, true);
        $args  = is_array($args) ? $args : [];
        $query = is_string($args['query'] ?? null) && trim($args['query']) !== '' ? mb_substr(trim($args['query']), 0, 200) : $turn->request->input;

        if (!in_array($name, array_column($tools, 'name'), true)) {
            return (string) json_encode(['error' => 'unknown_tool']);
        }
        $item     = $this->toolStart($writer, $name, $index);
        $progress = ['name' => $name];

        switch ($name) {
            case 'semantic_expand':
                $terms           = $this->aiSearch->expandTerms('vod', $query);
                $state->expanded = true;
                $state->terms    = array_values(array_unique(array_merge($state->terms, $terms)));
                $progress += ['terms' => $terms];
                $out = ['terms' => $terms];
                break;
            case 'catalog_search':
                $filter = $turn->request->filter->merge(AiCatalogFilter::fromArray($args));
                $limit  = is_int($args['limit'] ?? null) ? max(1, min(20, $args['limit'])) : self::RESULT_LIMIT;
                $recall = $this->chatService->recall($query, $state->terms, 1, $limit, $filter, false);
                foreach ($recall['cards'] as $card) {
                    $state->candidates[(int) $card['id']] = $card;
                }
                $state->sources = $recall['sources'];
                $progress += ['candidate_count' => $recall['candidate_count'], 'result_count' => count($recall['cards']), 'sources' => $recall['sources']];
                $out = ['count' => count($recall['cards']), 'items' => array_map(static fn (array $c): array => ['id' => $c['id'], 'name' => $c['name'], 'actor' => $c['actor']], $recall['cards'])];
                break;
            case 'rerank':
                $ranked            = $this->rerank->rerank($query, array_values($state->candidates), static fn (array $c): string => $c['name'] . ' | ' . $c['actor']);
                $state->candidates = [];
                foreach ($ranked as $card) {
                    $state->candidates[(int) $card['id']] = $card;
                }
                $progress += ['candidate_count' => count($state->candidates)];
                $out = ['ids' => array_keys($state->candidates)];
                break;
            case 'external_recall':
                $rows = $this->federation->searchAndStore($query, 'vod', ['limit' => 6]);
                $progress += ['result_count' => count($rows)];
                $out = ['items' => array_map(static fn (array $r): array => ['title' => (string) ($r['title'] ?? ''), 'url' => (string) ($r['url'] ?? '')], $rows)];
                break;
            case 'compare_candidates':
                $variants = is_numeric($args['variant_id'] ?? null) ? AiClientTools::sameNameVariants((int) $args['variant_id'])
                    : AiClientTools::variantsNamed(is_string($args['title'] ?? null) ? mb_substr($args['title'], 0, 200) : '');
                $progress += ['result_count' => count($variants)];
                $out = ['candidates' => $variants];
                break;
            case 'present_recommendations':
                $picked = [];
                foreach (is_array($args['ids'] ?? null) ? $args['ids'] : [] as $id) {
                    $id = is_numeric($id) ? (int) $id : 0;
                    // 只接受本轮 catalog_search 返回过的影片：模型给的其它 id 一律丢弃（不能借此把站内不可见的内容带出来）。
                    if (isset($state->candidates[$id]) && !isset($picked[$id])) {
                        $picked[$id] = $state->candidates[$id];
                    }
                }
                $state->presented = array_slice(array_values($picked), 0, self::RESULT_LIMIT);
                $progress += ['result_count' => count($state->presented)];
                $out = ['presented' => count($state->presented)];
                break;
            case 'image_generation':
                // ：建一个会员出图任务（同 POST /api/ai/images：开关、prompt 上限、并发、会员额度都照它），不在请求内出图；
                // 事件里给任务 id，客户端轮询 GET /api/ai/images/{id}，会话详情里按任务回填状态与图片地址。失败只回给模型，不中断本轮。
                $prompt = is_string($args['prompt'] ?? null) && trim($args['prompt']) !== '' ? trim($args['prompt']) : $turn->request->input;
                try {
                    $task            = $this->memberImage->create($turn->owner->userId, mb_substr($prompt, 0, $this->memberImage->promptMax()), $turn->threadUid);
                    $state->images[] = (int) $task['id'];
                    $progress += ['image_task' => ['id' => $task['id'], 'status' => $task['status']]];
                    $out = ['task_id' => $task['id'], 'status' => $task['status']];
                } catch (ApiException $e) {
                    $progress += ['error' => $e->code()->value];
                    $out = ['error' => $e->code()->value];
                }
                break;
            default: // generate_followups
                $questions = [];
                foreach (is_array($args['questions'] ?? null) ? $args['questions'] : [] as $q) {
                    if (is_string($q) && trim($q) !== '') {
                        $questions[] = mb_substr(trim(strip_tags($q)), 0, self::MAX_FOLLOWUP_CHARS);
                    }
                }
                $state->followups = array_slice(array_values(array_unique($questions)), 0, self::MAX_FOLLOWUPS);
                $progress += ['count' => count($state->followups)];
                $out = ['ok' => true];
        }

        $writer->emit('response.movie_tool_progress.created', ['output_index' => $index, 'item_id' => $item, 'progress' => $progress]);
        $this->toolDone($writer, $name, $index, $item);

        return (string) json_encode($out, JSON_UNESCAPED_UNICODE);
    }

    private function toolStart(AiResponseEventWriter $writer, string $name, int $index): string
    {
        $item = 'mt_' . bin2hex(random_bytes(8));
        $writer->emit('response.output_item.added', ['output_index' => $index, 'item' => ['id' => $item, 'type' => 'movie_tool_call', 'name' => $name, 'status' => 'in_progress', 'label' => (string) lang('ai_chat.r_tool_' . $name)]]);

        return $item;
    }

    private function toolDone(AiResponseEventWriter $writer, string $name, int $index, string $item): void
    {
        $writer->emit('response.output_item.done', ['output_index' => $index, 'item' => ['id' => $item, 'type' => 'movie_tool_call', 'name' => $name, 'status' => 'completed', 'label' => (string) lang('ai_chat.r_tool_' . $name)]]);
    }

    /** @param array<string, mixed> $sources */
    private function emptyReason(array $sources): string
    {
        return ($sources['meili'] ?? 'miss') !== 'hit' && ($sources['sql'] ?? '') === 'error' ? 'catalog_unavailable' : 'no_match';
    }

    private function fail(AiResponseTurn $turn, AiResponseEventWriter $writer, string $code, bool $retryable): void
    {
        $this->rollback($turn);
        $key = match ($code) {
            'ai_chat_unavailable' => 'ai_chat.r_error_unavailable',
            default               => 'ai_chat.r_error_upstream',
        };
        $writer->emit('response.failed', ['response' => $this->responseHead($turn, 'failed') + ['error' => ['code' => $code, 'message' => (string) lang($key), 'retryable' => $retryable]]]);
    }

    /** 本轮没有完成：退还会员额度，丢掉本轮新建的空会话。 */
    private function rollback(AiResponseTurn $turn): void
    {
        try {
            if ($turn->ledgerId > 0) {
                $this->memberQuota->refund($turn->ledgerId);
            }
            if ($turn->resume !== null) {
                $this->actions->release($turn->resume['action_row_id']);
            }
            if ($turn->isNewThread) {
                $this->threads->discardIfEmpty($turn->threadId);
            }
        } catch (Throwable $e) {
            Log::error('ai_responses.rollback_failed ' . $turn->responseId . ' ' . $e->getMessage());
        }
    }

    /** @return array<string, mixed> */
    private function responseHead(AiResponseTurn $turn, string $status): array
    {
        $head = ['id' => $turn->responseId, 'object' => 'response', 'status' => $status, 'thread_id' => $turn->threadUid, 'search_mode' => $turn->request->searchMode];
        if (!$turn->owner->isMember()) {
            $head['client_id'] = $turn->owner->clientId;
        }
        if ($turn->resume !== null) {
            $head['previous_response_id'] = $turn->resume['previous_response_id'];
        }

        return $head;
    }

    private function systemPrompt(AiResponseTurn $turn): string
    {
        $prompt = "You are the movie-finding assistant of this video site. Only titles returned by catalog_search exist on this site; never recommend anything else.\n"
            . "Steps: optionally semantic_expand the request, call catalog_search (pass structured filters when the user gives year/area/language/genre/person), optionally rerank, "
            . "then call present_recommendations with the ids you recommend, optionally generate_followups with up to 3 short follow-up questions, "
            . 'and finally answer briefly in the language of the user.';
        if ($turn->request->clientTools !== []) {
            $prompt .= "\nThe page can also run player actions (" . implode(', ', $turn->request->clientTools) . '); call one only when the user asks to watch or control playback, '
                . 'using ids from catalog_search. If several titles share a name, use compare_candidates and let the user confirm the version.';
        }
        if ($turn->request->clientContext !== []) {
            $prompt .= "\nPage state: " . json_encode($turn->request->clientContext, JSON_UNESCAPED_UNICODE);
        }
        $context = $turn->request->movieContext;
        if ($context !== []) {
            $prompt .= "\nRequest context: " . json_encode($context, JSON_UNESCAPED_UNICODE);
        }

        return $prompt;
    }

    /**
     * @param bool $withImage 是否提供 `image_generation`
     *
     * @return list<array{name: string, description: string, parameters: array<string, mixed>}>
     */
    public static function toolDefinitions(bool $withImage = false): array
    {
        $query = ['type' => 'string', 'description' => 'search text'];

        $tools = [
            ['name' => 'semantic_expand', 'description' => 'Expand the request into related search terms.', 'parameters' => ['type' => 'object', 'properties' => ['query' => $query], 'required' => ['query']]],
            ['name' => 'catalog_search', 'description' => 'Search the site catalog. Returns matching titles with ids.', 'parameters' => ['type' => 'object', 'properties' => [
                'query'       => $query,
                'year'        => ['type' => 'integer'],
                'area'        => ['type' => 'string'],
                'language'    => ['type' => 'string'],
                'genre'       => ['type' => 'string'],
                'person_name' => ['type' => 'string'],
                'exclude_ids' => ['type' => 'array', 'items' => ['type' => 'integer']],
                'playable'    => ['type' => 'boolean'],
                'limit'       => ['type' => 'integer', 'minimum' => 1, 'maximum' => 20],
            ], 'required' => ['query']]],
            ['name' => 'rerank', 'description' => 'Re-rank the titles found so far by relevance to the query.', 'parameters' => ['type' => 'object', 'properties' => ['query' => $query], 'required' => ['query']]],
            ['name' => 'external_recall', 'description' => 'Look up the request in external movie databases (for context only; those titles are not on this site).', 'parameters' => ['type' => 'object', 'properties' => ['query' => $query], 'required' => ['query']]],
            ['name' => 'compare_candidates', 'description' => 'List the catalog titles sharing a name (different versions): id, year, area, number of playback sources.', 'parameters' => ['type' => 'object', 'properties' => [
                'variant_id' => ['type' => 'integer', 'description' => 'catalog id of one of the titles'],
                'title'      => ['type' => 'string', 'description' => 'exact title, when no id is known'],
            ]]],
            ['name' => 'present_recommendations', 'description' => 'Show these catalog titles to the user as recommendation cards.', 'parameters' => ['type' => 'object', 'properties' => ['ids' => ['type' => 'array', 'items' => ['type' => 'integer']]], 'required' => ['ids']]],
            ['name' => 'generate_followups', 'description' => 'Suggest up to 3 short follow-up questions.', 'parameters' => ['type' => 'object', 'properties' => ['questions' => ['type' => 'array', 'items' => ['type' => 'string']]], 'required' => ['questions']]],
        ];
        if ($withImage) {
            $tools[] = ['name' => 'image_generation', 'description' => 'Generate a poster or mood image when the user asks for one. The image is produced asynchronously; tell the user it is being generated.', 'parameters' => ['type' => 'object', 'properties' => ['prompt' => ['type' => 'string', 'description' => 'image description']], 'required' => ['prompt']]];
        }

        return $tools;
    }
}
