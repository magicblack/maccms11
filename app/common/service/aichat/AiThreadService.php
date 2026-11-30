<?php

declare(strict_types=1);

namespace app\common\service\aichat;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ai\MemberAiImageService;
use think\facade\Db;

/**
 * AI 找片会话。所有读写都带归属条件（{@see AiThreadOwner}）：不是自己的会话一律 404，
 * 不区分「不存在」与「不是你的」。会员看不到游客会话，反之亦然。
 */
final class AiThreadService
{
    /** 每个会话最多的消息数（一问一答算 2 条）。 */
    public const MAX_MESSAGES = 40;

    /** 列表最多返回的会话数。 */
    public const LIST_LIMIT = 20;

    /** 续聊时带给模型的最近轮数（一问一答为一轮）。 */
    public const CONTEXT_TURNS = 6;

    public const STATUS_ACTIVE   = 1;
    public const STATUS_ARCHIVED = 2;

    public function __construct(private readonly MemberAiImageService $memberImage)
    {
    }

    /**
     * 最近的会话（按最近对话时间倒序）。
     *
     * @return list<array<string, mixed>>
     */
    public function list(AiThreadOwner $owner, bool $archived): array
    {
        if ($owner->isAnonymous()) {
            return [];
        }
        $rows = $this->ownedQuery($owner)
            ->where('status', $archived ? self::STATUS_ARCHIVED : self::STATUS_ACTIVE)
            ->order('updated_at', 'desc')->order('id', 'desc')
            ->limit(self::LIST_LIMIT)
            ->select()->toArray();

        return array_values(array_map(fn (array $row): array => $this->present($row), $rows));
    }

    /**
     * 会话详情与全部消息。
     *
     * @return array<string, mixed>
     *
     * @throws ApiException not_found
     */
    public function show(AiThreadOwner $owner, string $uid): array
    {
        $thread   = $this->findOwned($owner, $uid);
        $messages = Db::name('ai_thread_message')->where('thread_id', (int) $thread['id'])->order('id', 'asc')->select()->toArray();

        return $this->present($thread) + ['messages' => array_map(function (array $m) use ($owner): array {
            $payload = is_string($m['payload']) ? json_decode($m['payload'], true) : null;
            // ：image_generation 建的出图任务回填最新状态与图片地址（写入时是入队时的 queued）。
            if (is_array($payload) && isset($payload['images'])) {
                $payload['images'] = $this->memberImage->refreshStored($owner->userId, $payload['images']);
            }

            return [
                'id'          => (int) $m['id'],
                'response_id' => (string) $m['response_id'],
                'role'        => (string) $m['role'],
                'content'     => (string) $m['content'],
                'payload'     => $payload,
                'created_at'  => (string) $m['created_at'],
            ];
        }, $messages)];
    }

    /** @throws ApiException not_found */
    public function archive(AiThreadOwner $owner, string $uid): void
    {
        $thread = $this->findOwned($owner, $uid);
        Db::name('ai_thread')->where('id', (int) $thread['id'])->update(['status' => self::STATUS_ARCHIVED]);
    }

    /** @throws ApiException not_found */
    public function delete(AiThreadOwner $owner, string $uid): void
    {
        $thread = $this->findOwned($owner, $uid);
        Db::transaction(static function () use ($thread): void {
            Db::name('ai_thread_message')->where('thread_id', (int) $thread['id'])->delete();
            Db::name('ai_thread')->where('id', (int) $thread['id'])->delete();
        });
    }

    /**
     * 本次对话所在的会话：带 `thread_id` 用它；否则带 `previous_response_id` 用产生那条响应的会话；都没有就新建。
     * 返回 `[会话行, 是否新建]`。会话消息已满时 409 `ai_thread_message_limit`。
     *
     * @return array{0: array<string, mixed>, 1: bool}
     *
     * @throws ApiException not_found / ai_thread_message_limit
     */
    public function resolveForTurn(AiThreadOwner $owner, ?string $threadUid, ?string $previousResponseId, string $input, string $searchMode): array
    {
        if ($threadUid !== null && $threadUid !== '') {
            $thread = $this->findOwned($owner, $threadUid);
        } elseif ($previousResponseId !== null && $previousResponseId !== '') {
            $threadId = (int) Db::name('ai_thread_message')->where('response_id', $previousResponseId)->value('thread_id');
            $thread   = $threadId > 0 ? $this->ownedQuery($owner)->where('id', $threadId)->find() : null;
            if ($thread === null) {
                throw new ApiException(ErrorCode::NotFound);
            }
        } else {
            $now = date('Y-m-d H:i:s');
            $uid = 'thr_' . bin2hex(random_bytes(12));
            $id  = (int) Db::name('ai_thread')->insertGetId([
                'uid'         => $uid,
                'user_id'     => $owner->userId,
                'client_id'   => $owner->clientId,
                'title'       => mb_substr(trim($input), 0, 40),
                'search_mode' => $searchMode,
                'status'      => self::STATUS_ACTIVE,
                'created_at'  => $now,
                'updated_at'  => $now,
            ]);

            return [(array) Db::name('ai_thread')->where('id', $id)->find(), true];
        }

        if ((int) $thread['message_count'] + 2 > self::MAX_MESSAGES) {
            throw new ApiException(ErrorCode::AiThreadMessageLimit);
        }

        return [$thread, false];
    }

    /**
     * 续聊上下文：最近 {@see CONTEXT_TURNS} 轮的模型层消息，按时间正序。
     *
     * @return list<array{role: string, content: string}>
     */
    public function context(int $threadId): array
    {
        $rows = Db::name('ai_thread_message')->where('thread_id', $threadId)->order('id', 'desc')->limit(self::CONTEXT_TURNS * 2)->column('context');
        $out  = [];
        foreach (array_reverse($rows) as $raw) {
            $item = is_string($raw) ? json_decode($raw, true) : null;
            if (is_array($item) && is_string($item['role'] ?? null) && is_string($item['content'] ?? null) && in_array($item['role'], ['user', 'assistant'], true)) {
                $out[] = ['role' => $item['role'], 'content' => $item['content']];
            }
        }

        return $out;
    }

    /**
     * 写入一轮问答并更新会话。
     *
     * @param array<string, mixed> $payload
     */
    public function appendTurn(int $threadId, string $responseId, string $input, string $answer, array $payload, string $searchMode): void
    {
        $now = date('Y-m-d H:i:s');
        Db::transaction(static function () use ($threadId, $responseId, $input, $answer, $payload, $searchMode, $now): void {
            /** @var \think\db\Query $query */
            $query = Db::name('ai_thread');
            $query->where('id', $threadId)->inc('message_count', 2)->update([
                'last_response_id' => $responseId,
                'search_mode'      => $searchMode,
                'updated_at'       => $now,
            ]);
            Db::name('ai_thread_message')->insertAll([
                ['thread_id'  => $threadId, 'response_id' => $responseId, 'role' => 'user', 'content' => $input, 'payload' => null,
                    'context' => json_encode(['role' => 'user', 'content' => $input], JSON_UNESCAPED_UNICODE), 'created_at' => $now],
                ['thread_id'  => $threadId, 'response_id' => $responseId, 'role' => 'assistant', 'content' => $answer,
                    'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE), 'context' => json_encode(['role' => 'assistant', 'content' => $answer], JSON_UNESCAPED_UNICODE), 'created_at' => $now],
            ]);
        });
    }

    /**
     * 客户端动作回传后续接生成的回答：只写一条助手消息。
     *
     * @param array<string, mixed> $payload
     */
    public function appendAssistant(int $threadId, string $responseId, string $answer, array $payload): void
    {
        $now = date('Y-m-d H:i:s');
        Db::transaction(static function () use ($threadId, $responseId, $answer, $payload, $now): void {
            /** @var \think\db\Query $query */
            $query = Db::name('ai_thread');
            $query->where('id', $threadId)->inc('message_count', 1)->update(['last_response_id' => $responseId, 'updated_at' => $now]);
            Db::name('ai_thread_message')->insert([
                'thread_id' => $threadId, 'response_id' => $responseId, 'role' => 'assistant', 'content' => $answer,
                'payload'   => json_encode($payload, JSON_UNESCAPED_UNICODE), 'context' => json_encode(['role' => 'assistant', 'content' => $answer], JSON_UNESCAPED_UNICODE), 'created_at' => $now,
            ]);
        });
    }

    /**
     * 按内部 id 取调用者自己的会话；不是自己的返回 null。
     *
     * @return array<string, mixed>|null
     */
    public function ownedById(AiThreadOwner $owner, int $threadId): ?array
    {
        if ($owner->isAnonymous() || $threadId <= 0) {
            return null;
        }
        $row = $this->ownedQuery($owner)->where('id', $threadId)->find();

        return $row === null ? null : (array) $row;
    }

    /** 本轮失败或客户端断开时，丢掉本轮新建、还没有任何消息的会话。 */
    public function discardIfEmpty(int $threadId): void
    {
        Db::name('ai_thread')->where('id', $threadId)->where('message_count', 0)->delete();
    }

    /**
     * 会员直连 `POST /api/ai/images` 落会话：合法 `thr_…` 续聊，否则新建。
     * （智能档 `image_generation` 工具不走这里——它由 {@see AiResponsesService} 在 `appendTurn` 里带 `images`。）
     *
     * @return array<string, mixed> 会话行
     *
     * @throws ApiException not_found / ai_thread_message_limit
     */
    public function resolveOrCreateForImage(AiThreadOwner $owner, ?string $threadUid, string $prompt): array
    {
        if (!$owner->isMember()) {
            throw new ApiException(ErrorCode::NotFound);
        }
        $uid = is_string($threadUid) ? trim($threadUid) : '';
        if ($uid !== '' && preg_match('/^thr_[0-9a-f]{24}$/', $uid) === 1) {
            $thread = $this->findOwned($owner, $uid);
            if ((int) $thread['message_count'] + 2 > self::MAX_MESSAGES) {
                throw new ApiException(ErrorCode::AiThreadMessageLimit);
            }

            return $thread;
        }

        $now = date('Y-m-d H:i:s');
        $new = 'thr_' . bin2hex(random_bytes(12));
        $id  = (int) Db::name('ai_thread')->insertGetId([
            'uid'         => $new,
            'user_id'     => $owner->userId,
            'client_id'   => '',
            'title'       => mb_substr(trim($prompt), 0, 40),
            'search_mode' => 'fast',
            'status'      => self::STATUS_ACTIVE,
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);

        return (array) Db::name('ai_thread')->where('id', $id)->find();
    }

    /**
     * 直连文生图写入一问一答（助手 `payload.images` = 任务公开视图，详情里 {@see MemberAiImageService::refreshStored} 回填）。
     *
     * @param array{id: int, status: string, url: string|null, error: string|null, thread_id: string|null, created_at: string} $task
     */
    public function appendImageTurn(int $threadId, string $prompt, array $task, string $searchMode = 'fast'): void
    {
        $responseId = 'img_' . bin2hex(random_bytes(12));
        $answer     = (string) lang('ai_chat.r_tool_image_generation');
        $this->appendTurn($threadId, $responseId, $prompt, $answer, ['images' => [$task]], $searchMode);
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ApiException not_found
     */
    private function findOwned(AiThreadOwner $owner, string $uid): array
    {
        if ($owner->isAnonymous() || preg_match('/^thr_[0-9a-f]{24}$/', $uid) !== 1) {
            throw new ApiException(ErrorCode::NotFound);
        }
        $row = $this->ownedQuery($owner)->where('uid', $uid)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return (array) $row;
    }

    private function ownedQuery(AiThreadOwner $owner): \think\db\Query
    {
        /** @var \think\db\Query $query */
        $query = Db::name('ai_thread');

        return $owner->isMember()
            ? $query->where('user_id', $owner->userId)
            : $query->where('user_id', 0)->where('client_id', $owner->clientId);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function present(array $row): array
    {
        return [
            'id'               => (string) $row['uid'],
            'title'            => (string) $row['title'],
            'search_mode'      => (string) $row['search_mode'],
            'archived'         => (int) $row['status'] === self::STATUS_ARCHIVED,
            'message_count'    => (int) $row['message_count'],
            'last_response_id' => (string) $row['last_response_id'],
            'created_at'       => (string) $row['created_at'],
            'updated_at'       => (string) $row['updated_at'],
        ];
    }
}
