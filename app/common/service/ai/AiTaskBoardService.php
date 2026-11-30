<?php

declare(strict_types=1);

namespace app\common\service\ai;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\AiSuggestionService;
use think\facade\Db;

/**
 * AI 内容任务看板：只看 `scope=ai_content` 的 `ai_task`
 * （v10 `mac_ai_task` 由 `PluginAicontentStep` 迁入的历史，以及读 `ai_content` 凭据发起的任务）。
 *
 * - {@see list()}：照 v10 `Admin::index`，按 id 倒序、每页 20，附四项统计（统计不受状态筛选影响）。
 * - {@see show()}：照 v10 `Admin::view`，输出 JSON 解码后返回；不返回提示词、`context`、`params` 原文。
 * - {@see delete()}：照 v10 `Admin::delete`，另外删掉只挂在这些任务上、仍待确认的 AI 建议（v10 没有建议表；v11 建议没了任务
 *   就无从追溯，待确认的留着只会变成永远采纳不了的孤儿）。已采纳、驳回、撤销的建议是审核记录，保留。
 *
 * 状态：v10 三态（`AiTask.php:18-20`）对外照用——`pending` = v11 排队中 + 运行中，`done`，`failed`；另给 v11 四态 `state`。
 */
final class AiTaskBoardService
{
    public const SCOPE = 'ai_content';

    public const PER_PAGE = 20;

    /** 对外状态 => v11 `ai_task.status`。 */
    public const STATUS_FILTERS = [
        'pending' => [AiJobService::STATUS_QUEUED, AiJobService::STATUS_PROCESSING],
        'done'    => [AiJobService::STATUS_DONE],
        'failed'  => [AiJobService::STATUS_FAILED],
    ];

    private const STATES = [
        AiJobService::STATUS_QUEUED     => 'queued',
        AiJobService::STATUS_PROCESSING => 'processing',
        AiJobService::STATUS_DONE       => 'done',
        AiJobService::STATUS_FAILED     => 'failed',
    ];

    /** v10 `content_type` => v11 mid。 */
    private const V10_CONTENT_MID = ['video' => 1, 'article' => 2, 'topic' => 3];

    /** mid => 内容表（取名称）。 */
    private const CONTENT_TABLE = [1 => 'vod', 2 => 'art', 3 => 'topic', 12 => 'manga'];

    /**
     * @return array{stats: array{total: int, done: int, pending: int, failed: int}, items: list<array<string, mixed>>, total: int}
     */
    public function list(?string $status, int $page): array
    {
        // `group()` 只在 Query 上声明，同 `CollectRunService::resumable()` 加标注收窄。
        /** @var \think\db\Query $grouped */
        $grouped = Db::name('ai_task')->where('scope', self::SCOPE);
        $counts  = $grouped->group('status')->column('COUNT(*)', 'status');
        $count   = static fn (array $states): int => (int) array_sum(array_map(static fn (int $s): int => (int) ($counts[$s] ?? 0), $states));
        $stats   = [
            'total'   => (int) array_sum($counts),
            'done'    => $count(self::STATUS_FILTERS['done']),
            'pending' => $count(self::STATUS_FILTERS['pending']),
            'failed'  => $count(self::STATUS_FILTERS['failed']),
        ];

        $query = Db::name('ai_task')->where('scope', self::SCOPE);
        if ($status !== null) {
            $query->whereIn('status', self::STATUS_FILTERS[$status]);
        }
        $total = (int) (clone $query)->count();
        /** @var list<array<string, mixed>> $rows */
        $rows = $query->order('id', 'desc')->page(max(1, $page), self::PER_PAGE)
            ->field(['id', 'status', 'driver', 'model', 'error', 'attempts', 'context', 'params', 'created_at', 'updated_at'])
            ->select()->toArray();

        return ['stats' => $stats, 'items' => $this->present($rows), 'total' => $total];
    }

    /**
     * @return array<string, mixed>
     */
    public function show(int $id): array
    {
        /** @var array<string, mixed>|null $row */
        $row = Db::name('ai_task')->where('id', $id)->where('scope', self::SCOPE)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        $output = $row['output'] === null || (string) $row['output'] === '' ? null : (string) $row['output'];
        if ($output !== null) {
            $decoded = json_decode($output, true);
            $output  = is_array($decoded) ? $decoded : $output;
        }

        return $this->present([$row])[0] + [
            'output'        => $output,
            'output_tokens' => $row['output_tokens'] === null ? null : (int) $row['output_tokens'],
            'cost_cents'    => $row['cost_cents']    === null ? null : (int) $row['cost_cents'],
        ];
    }

    /**
     * @param list<int> $ids
     *
     * @return array{deleted: int, suggestions_deleted: int}
     */
    public function delete(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return ['deleted' => 0, 'suggestions_deleted' => 0];
        }

        return Db::transaction(static function () use ($ids): array {
            $own = array_map('intval', Db::name('ai_task')->where('scope', self::SCOPE)->whereIn('id', $ids)->lock(true)->column('id'));
            if ($own === []) {
                return ['deleted' => 0, 'suggestions_deleted' => 0];
            }
            $suggestions = (int) Db::name('ai_suggestion')->whereIn('ai_task_id', $own)->where('status', AiSuggestionService::STATUS_PENDING)->delete();

            return ['deleted' => (int) Db::name('ai_task')->whereIn('id', $own)->delete(), 'suggestions_deleted' => $suggestions];
        });
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<array<string, mixed>>
     */
    private function present(array $rows): array
    {
        $refs  = array_map(fn (array $row): array => $this->contentRef($row), $rows);
        $names = [];
        foreach ($refs as $ref) {
            if ($ref['mid'] !== null && $ref['name'] === null && isset(self::CONTENT_TABLE[$ref['mid']])) {
                $names[$ref['mid']][] = $ref['rid'];
            }
        }
        foreach ($names as $mid => $rids) {
            $names[$mid] = Db::name(self::CONTENT_TABLE[$mid])->whereIn('id', array_unique($rids))->column('name', 'id');
        }

        $out = [];
        foreach ($rows as $i => $row) {
            $ref     = $refs[$i];
            $content = null;
            if ($ref['mid'] !== null) {
                $content = ['mid' => $ref['mid'], 'rid' => $ref['rid'], 'name' => $ref['name'] ?? (isset($names[$ref['mid']][$ref['rid']]) ? (string) $names[$ref['mid']][$ref['rid']] : null)];
            }
            $state = (int) $row['status'];
            $out[] = [
                'id'         => (int) $row['id'],
                'status'     => $state === AiJobService::STATUS_DONE ? 'done' : ($state === AiJobService::STATUS_FAILED ? 'failed' : 'pending'),
                'state'      => self::STATES[$state] ?? 'queued',
                'content'    => $content,
                'kind'       => $ref['kind'],
                'driver'     => (string) $row['driver'],
                'model'      => (string) $row['model'],
                'error'      => $row['error'] === null ? null : (string) $row['error'],
                'attempts'   => (int) $row['attempts'],
                'created_at' => $row['created_at'] === null ? null : (string) $row['created_at'],
                'updated_at' => $row['updated_at'] === null ? null : (string) $row['updated_at'],
            ];
        }

        return $out;
    }

    /**
     * 任务关联的内容：v10 迁入行在 `params.v10_content_*`（名称用 v10 存的 `content_name`），v11 建议任务在 `context` JSON 的 `mid/rid/type`。
     *
     * @param array<string, mixed> $row
     *
     * @return array{mid: ?int, rid: int, name: ?string, kind: ?string}
     */
    private function contentRef(array $row): array
    {
        $params = is_string($row['params'] ?? null) ? json_decode((string) $row['params'], true) : null;
        if (is_array($params) && isset($params['v10_content_type'])) {
            $type = (string) $params['v10_content_type'];
            $rid  = (int) ($params['v10_content_id'] ?? 0);

            return [
                'mid'  => $rid > 0 ? (self::V10_CONTENT_MID[$type] ?? null) : null,
                'rid'  => $rid,
                'name' => isset($params['v10_content_name']) && (string) $params['v10_content_name'] !== '' ? (string) $params['v10_content_name'] : null,
                'kind' => $type                                                                      !== '' ? $type : null,
            ];
        }

        $context = is_string($row['context'] ?? null) ? json_decode((string) $row['context'], true) : null;
        if (is_array($context) && isset($context['mid'], $context['rid']) && (int) $context['rid'] > 0) {
            return ['mid' => (int) $context['mid'], 'rid' => (int) $context['rid'], 'name' => null, 'kind' => isset($context['type']) ? (string) $context['type'] : null];
        }

        return ['mid' => null, 'rid' => 0, 'name' => null, 'kind' => null];
    }
}
