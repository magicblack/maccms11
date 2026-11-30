<?php

declare(strict_types=1);

namespace app\common\service\aichat;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use think\facade\Db;

/**
 * AI 找片客户端动作。
 *
 * 智能档里模型调用客户端工具时，`AiResponsesService` 暂停工具循环，用 {@see create()} 记一条待回传动作（连同续接要用的消息快照）；
 * 前端执行后 `POST /api/ai/responses/client-tool-results`，{@see prepareResult()} 校验并**抢占**这条动作（`UPDATE ... WHERE status=1`，
 * 只有一个请求能推进），返回续接用的 `AiResponseTurn`。续接失败或客户端断开时 {@see release()} 把动作放回待回传。
 */
final class AiClientActionService
{
    public const STATUS_PENDING  = 1;
    public const STATUS_CONSUMED = 2;

    /** 交给模型的 `result` 截断长度（字符）。 */
    public const MAX_RESULT_CHARS = 2000;

    private const BODY_KEYS     = ['response_id', 'action_id', 'action', 'ok', 'status', 'snapshot', 'result'];
    private const SNAPSHOT_KEYS = ['variant_id', 'title', 'episode', 'playback_group_id'];

    public function __construct(
        private readonly AiThreadService $threads,
    ) {
    }

    /**
     * 记一条待回传动作，返回下发给前端的 `{action_id, action, arguments}`。
     *
     * @param array<string, mixed>       $arguments
     * @param list<array{role: string, content: string, tool_calls?: array<int, array{id: string, name: string, arguments: string}>, tool_call_id?: string}> $history 暂停时的模型消息（不含这次工具调用的结果）
     *
     * @return array{action_id: string, action: string, arguments: array<string, mixed>|object}
     */
    public function create(AiResponseTurn $turn, string $name, array $arguments, string $toolCallId, array $history, AiAgentState $state, int $calls): array
    {
        $actionId = 'act_' . bin2hex(random_bytes(12));
        Db::name('ai_client_action')->insert([
            'action_id'   => $actionId,
            'thread_id'   => $turn->threadId,
            'response_id' => $turn->responseId,
            'name'        => $name,
            'arguments'   => json_encode((object) $arguments, JSON_UNESCAPED_UNICODE),
            'status'      => self::STATUS_PENDING,
            'state'       => json_encode([
                'history'      => $history,
                'agent'        => $state->toArray(),
                'calls'        => $calls,
                'tool_call_id' => $toolCallId,
                'request'      => $turn->request->toStored(),
            ], JSON_UNESCAPED_UNICODE),
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        return ['action_id' => $actionId, 'action' => $name, 'arguments' => $arguments === [] ? (object) [] : $arguments];
    }

    /**
     * 校验回传并抢占动作，返回续接用的一轮。
     *
     * 判定顺序：形状 422 → 不是自己的 404 → 工具名不一致 422 → 快照对不上 422（`ai_client_snapshot_invalid`，动作保持待回传）
     * → 会话消息已满 409 → 已回传过 409（`ai_client_action_consumed`）。
     *
     * @param array<string, mixed> $body
     *
     * @throws ApiException
     */
    public function prepareResult(AiThreadOwner $owner, array $body): AiResponseTurn
    {
        if (array_diff(array_keys($body), self::BODY_KEYS)                                                           !== []
            || !is_string($body['response_id'] ?? null) || preg_match('/^resp_[0-9a-f]{24}$/', $body['response_id']) !== 1
            || !is_string($body['action_id'] ?? null) || preg_match('/^act_[0-9a-f]{24}$/', $body['action_id'])      !== 1
            || !is_string($body['action'] ?? null) || !is_bool($body['ok'] ?? null)
            || (isset($body['status']) && (!is_string($body['status']) || mb_strlen($body['status']) > 40))
            || (isset($body['snapshot']) && (!is_array($body['snapshot']) || array_diff(array_keys($body['snapshot']), self::SNAPSHOT_KEYS) !== []))
        ) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $row = Db::name('ai_client_action')->where('action_id', $body['action_id'])->where('response_id', $body['response_id'])->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }
        $thread = $this->threads->ownedById($owner, (int) $row['thread_id']);
        if ($thread === null) {
            throw new ApiException(ErrorCode::NotFound);
        }
        if ($body['action'] !== (string) $row['name']) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $snapshot = null;
        if (isset($body['snapshot'])) {
            $snapshot = self::validateSnapshot($body['snapshot']);
        }
        if ((int) $thread['message_count'] + 1 > AiThreadService::MAX_MESSAGES) {
            throw new ApiException(ErrorCode::AiThreadMessageLimit);
        }

        $consumed = Db::name('ai_client_action')->where('id', (int) $row['id'])->where('status', self::STATUS_PENDING)
            ->update(['status' => self::STATUS_CONSUMED, 'consumed_at' => date('Y-m-d H:i:s')]);
        if ($consumed === 0) {
            throw new ApiException(ErrorCode::AiClientActionConsumed);
        }

        $stored = json_decode((string) $row['state'], true);
        $stored = is_array($stored) ? $stored : [];
        $agent  = is_array($stored['agent'] ?? null) ? $stored['agent'] : [];
        if ((string) $row['name'] === 'confirm_version' && $body['ok'] === true) {
            $agent['version_confirmed'] = true;
        }

        $tool = ['ok' => $body['ok']];
        if (isset($body['status'])) {
            $tool['status'] = $body['status'];
        }
        if ($snapshot !== null) {
            $tool['snapshot'] = $snapshot;
        }
        if (array_key_exists('result', $body) && $body['result'] !== null) {
            $result         = is_string($body['result']) ? $body['result'] : (string) json_encode($body['result'], JSON_UNESCAPED_UNICODE);
            $tool['result'] = mb_substr($result, 0, self::MAX_RESULT_CHARS);
        }

        return new AiResponseTurn(
            $owner,
            AiResponsesRequest::restore(is_array($stored['request'] ?? null) ? $stored['request'] : []),
            'resp_' . bin2hex(random_bytes(12)),
            (int) $thread['id'],
            (string) $thread['uid'],
            false,
            0,
            [
                'action_row_id'        => (int) $row['id'],
                'previous_response_id' => (string) $row['response_id'],
                'history'              => self::history($stored['history'] ?? null),
                'state'                => $agent,
                'calls'                => (int) ($stored['calls'] ?? 0),
                'tool_call_id'         => (string) ($stored['tool_call_id'] ?? ''),
                'tool_result'          => (string) json_encode($tool, JSON_UNESCAPED_UNICODE),
            ],
        );
    }

    /**
     * 存下的消息快照按驱动要的形状还原，形状不对的条目丢弃。
     *
     * @return list<array{role: string, content: string, tool_calls?: array<int, array{id: string, name: string, arguments: string}>, tool_call_id?: string}>
     */
    private static function history(mixed $raw): array
    {
        $out = [];
        foreach (is_array($raw) ? $raw : [] as $m) {
            if (!is_array($m) || !is_string($m['role'] ?? null) || !is_string($m['content'] ?? null)) {
                continue;
            }
            $item = ['role' => $m['role'], 'content' => $m['content']];
            if (is_string($m['tool_call_id'] ?? null)) {
                $item['tool_call_id'] = $m['tool_call_id'];
            }
            if (is_array($m['tool_calls'] ?? null)) {
                $calls = [];
                foreach ($m['tool_calls'] as $c) {
                    if (is_array($c) && is_string($c['id'] ?? null) && is_string($c['name'] ?? null) && is_string($c['arguments'] ?? null)) {
                        $calls[] = ['id' => $c['id'], 'name' => $c['name'], 'arguments' => $c['arguments']];
                    }
                }
                $item['tool_calls'] = $calls;
            }
            $out[] = $item;
        }

        return $out;
    }

    /** 续接没有完成：动作放回待回传，前端可以重试。 */
    public function release(int $actionRowId): void
    {
        Db::name('ai_client_action')->where('id', $actionRowId)->where('status', self::STATUS_CONSUMED)
            ->update(['status' => self::STATUS_PENDING, 'consumed_at' => null]);
    }

    /**
     * 快照里的影片 / 线路 / 集逐个与库核对；片名以库为准。
     *
     * @param array<string, mixed> $snapshot
     *
     * @return array<string, mixed>
     *
     * @throws ApiException ai_client_snapshot_invalid
     */
    private static function validateSnapshot(array $snapshot): array
    {
        if (!isset($snapshot['variant_id'])) {
            if (isset($snapshot['playback_group_id']) || isset($snapshot['episode'])) {
                throw new ApiException(ErrorCode::AiClientSnapshotInvalid);
            }

            return [];
        }
        $target = AiClientTools::validateTarget($snapshot['variant_id'], $snapshot['playback_group_id'] ?? null, $snapshot['episode'] ?? null);
        if ($target === null) {
            throw new ApiException(ErrorCode::AiClientSnapshotInvalid);
        }

        return array_filter($target, static fn ($v): bool => $v !== null);
    }
}
