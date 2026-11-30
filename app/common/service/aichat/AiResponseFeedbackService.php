<?php

declare(strict_types=1);

namespace app\common\service\aichat;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use think\facade\Db;

/**
 * AI 找片响应反馈：前台 `POST /api/ai/responses/{response_id}/feedback`，
 * 后台 `GET /admin/ai-feedback`（权限点 `ai_feedback.read`）。
 *
 * 归属同会话（{@see AiThreadOwner}）：响应不在调用者自己的会话里一律 404。`feedback`（评价）每个调用者对每个响应只保留一条，
 * 再提交覆盖；`bug_report`（报错）每次一行，单响应最多 {@see MAX_BUG_REPORTS} 条。
 * 播放报错不走这里，走既有 `POST /api/play-fails`（`PlayFailReportService`）。
 */
final class AiResponseFeedbackService
{
    public const KIND_FEEDBACK   = 'feedback';
    public const KIND_BUG_REPORT = 'bug_report';

    public const MAX_BUG_REPORTS = 5;
    public const MAX_REASON      = 500;

    private const MAX_DETAIL_KEYS  = 20;
    private const MAX_DETAIL_VALUE = 200;

    public function __construct(
        private readonly AiThreadService $threads,
    ) {
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     *
     * @throws ApiException validation_failed / not_found / ai_feedback_limit
     */
    public function submit(AiThreadOwner $owner, string $responseId, array $body): array
    {
        if (array_diff(array_keys($body), ['kind', 'rating', 'reason', 'detail']) !== []
            || !in_array($body['kind'] ?? null, [self::KIND_FEEDBACK, self::KIND_BUG_REPORT], true)
            || (isset($body['rating']) && !in_array($body['rating'], ['up', 'down'], true))
            || (isset($body['reason']) && (!is_string($body['reason']) || mb_strlen($body['reason']) > self::MAX_REASON))
        ) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $kind   = (string) $body['kind'];
        $rating = isset($body['rating']) ? (string) $body['rating'] : '';
        $reason = isset($body['reason']) ? trim(strip_tags((string) $body['reason'])) : '';
        if ($kind === self::KIND_FEEDBACK && $rating === '' && $reason === '') {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $detail = self::detail($body['detail'] ?? null);

        $threadId = (int) Db::name('ai_thread_message')->where('response_id', $responseId)->where('role', 'assistant')->value('thread_id');
        if ($this->threads->ownedById($owner, $threadId) === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        $now   = date('Y-m-d H:i:s');
        $where = ['response_id' => $responseId, 'kind' => $kind, 'user_id' => $owner->userId, 'client_id' => $owner->isMember() ? '' : $owner->clientId];
        $data  = ['rating' => $rating, 'reason' => $reason, 'detail' => $detail === [] ? null : json_encode($detail, JSON_UNESCAPED_UNICODE), 'updated_at' => $now];

        if ($kind === self::KIND_FEEDBACK) {
            $id = (int) Db::name('ai_response_feedback')->where($where)->value('id');
            if ($id > 0) {
                Db::name('ai_response_feedback')->where('id', $id)->update($data);
            } else {
                $id = (int) Db::name('ai_response_feedback')->insertGetId($where + $data + ['thread_id' => $threadId, 'created_at' => $now]);
            }
        } else {
            if (Db::name('ai_response_feedback')->where($where)->count() >= self::MAX_BUG_REPORTS) {
                throw new ApiException(ErrorCode::AiFeedbackLimit);
            }
            $id = (int) Db::name('ai_response_feedback')->insertGetId($where + $data + ['thread_id' => $threadId, 'created_at' => $now]);
        }

        return self::present((array) Db::name('ai_response_feedback')->where('id', $id)->find());
    }

    /**
     * 后台列表：按 id 倒序，可按 `kind` / `rating` / `response_id` 过滤。
     *
     * @param array<string, mixed> $query
     *
     * @return array{items: list<array<string, mixed>>, page: int, per_page: int, total: int}
     *
     * @throws ApiException validation_failed
     */
    public function adminList(array $query): array
    {
        if (array_diff(array_keys($query), ['page', 'per_page', 'kind', 'rating', 'response_id']) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $page    = self::uint($query['page'] ?? '1');
        $perPage = self::uint($query['per_page'] ?? '20');
        if ($page === null || $page < 1 || $perPage === null || $perPage < 1 || $perPage > 100) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $builder = Db::name('ai_response_feedback');
        if (isset($query['kind'])) {
            if (!in_array($query['kind'], [self::KIND_FEEDBACK, self::KIND_BUG_REPORT], true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $builder->where('kind', $query['kind']);
        }
        if (isset($query['rating'])) {
            if (!in_array($query['rating'], ['up', 'down'], true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $builder->where('rating', $query['rating']);
        }
        if (isset($query['response_id'])) {
            if (!is_string($query['response_id']) || preg_match('/^resp_[0-9a-f]{24}$/', $query['response_id']) !== 1) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $builder->where('response_id', $query['response_id']);
        }

        $total   = (clone $builder)->count();
        $rows    = $builder->order('id', 'desc')->page($page, $perPage)->select()->toArray();
        $answers = $rows === [] ? [] : Db::name('ai_thread_message')->where('role', 'assistant')
            ->whereIn('response_id', array_values(array_unique(array_column($rows, 'response_id'))))->column('content', 'response_id');

        $items = [];
        foreach ($rows as $row) {
            $items[] = self::present($row) + [
                'user_id' => (int) $row['user_id'],
                'answer'  => mb_substr((string) ($answers[$row['response_id']] ?? ''), 0, 200),
            ];
        }

        return ['items' => $items, 'page' => $page, 'per_page' => $perPage, 'total' => (int) $total];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function present(array $row): array
    {
        $detail = is_string($row['detail'] ?? null) ? json_decode($row['detail'], true) : null;

        return [
            'id'          => (int) $row['id'],
            'response_id' => (string) $row['response_id'],
            'kind'        => (string) $row['kind'],
            'rating'      => (string) $row['rating'] !== '' ? (string) $row['rating'] : null,
            'reason'      => (string) $row['reason'],
            'detail'      => is_array($detail) && $detail !== [] ? $detail : (object) [],
            'created_at'  => (string) $row['created_at'],
            'updated_at'  => (string) $row['updated_at'],
        ];
    }

    /**
     * `detail`：标量键值，最多 20 个键，字符串值截断 200 字。
     *
     * @return array<string, scalar|null>
     *
     * @throws ApiException
     */
    private static function detail(mixed $detail): array
    {
        if ($detail === null) {
            return [];
        }
        if (!is_array($detail) || count($detail) > self::MAX_DETAIL_KEYS || array_is_list($detail) && $detail !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $out = [];
        foreach ($detail as $key => $value) {
            if (mb_strlen((string) $key) > 40 || ($value !== null && !is_scalar($value))) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $out[(string) $key] = is_string($value) ? mb_substr(strip_tags($value), 0, self::MAX_DETAIL_VALUE) : $value;
        }

        return $out;
    }

    private static function uint(mixed $v): ?int
    {
        if (is_int($v)) {
            return $v;
        }

        return is_string($v) && ctype_digit($v) ? (int) $v : null;
    }
}
