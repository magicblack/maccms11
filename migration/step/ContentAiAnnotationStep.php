<?php

declare(strict_types=1);

namespace migration\step;

use app\common\service\AiSuggestionService;
use migration\Report;
use migration\ReportCode;
use migration\Step;
use migration\support\Convert;
use migration\support\V10Tables;
use think\facade\Db;

/**
 * `mac_content_ai_annotation` → `ai_suggestion`。v10 一行标注同时含标签/简介/分类三项建议，v11 一条建议只含一项，
 * 按非空字段拆成至多 3 条：`ai_tags` 非空 → `tag`，`ai_summary` 非空 → `summary`，`ai_type_id>0` → `type_id`。
 *
 * - 状态：0 待采纳 → pending；1 已采纳 → accepted、2 已拒绝 → rejected（`processed_at` 取 `time_update`，`processed_by` 为 NULL，
 *   v10 不记操作人）；3 生成失败 → 三条 pending、`generation_error` 取 `error_msg`（空则 `v10_generation_failed`），可在 v11「重新生成」。
 * - `confidence` 是 v10 整条标注的置信度，写进拆出的每一条；`model` 写 `provider/model`；`ai_task_id=0`（v11 没有对应的调用台账），
 *   `prompt_version='v10-annotation'` 作为本步写入的标记。
 * - `original_value` 取目标内容迁移时的当前值（标签串按 `content_tag.sort`）——撤销已采纳的建议时写回它，不能留空。
 *   所以必须排在 vod/art 与标签步骤之后。v10 只支持 mid 1/2；目标内容不存在（被内容步骤跳过）或 mid 不对的行跳过，只报行数。
 * - 幂等：先删本步写入的行（`prompt_version='v10-annotation' AND ai_task_id=0`），再整表重写。报告不回显 AI 输出。
 * - 同一内容同一类型已有别处来的待确认建议（例如 `plugin_aicontent` 步骤建的）时不再建待确认行，维持「一组至多一条待确认」。
 * - 源表是可选表（旧版 v10 没有），不存在时按无数据结束。
 */
final class ContentAiAnnotationStep implements Step
{
    public const PROMPT_VERSION = 'v10-annotation';

    private const CHUNK = 500;

    private const FAILED_DEFAULT = 'v10_generation_failed';

    /** @var array<int, string> v10 mid => v11 内容表（v10 标注只支持视频与文章，mid 两边一致） */
    private const TABLE_BY_MID = [1 => 'vod', 2 => 'art'];

    public function name(): string
    {
        return 'content_ai_annotation';
    }

    public function precheck(Report $report): void
    {
        if (!V10Tables::exists('content_ai_annotation')) {
            return;
        }
        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');
        /** @var \think\db\Query $query */
        $query = $connection->newQuery();
        $count = (int) $query->name('content_ai_annotation')->count();
        if ($count === 0) {
            return;
        }
        $report->info($this->name(), ReportCode::CONTENT_AI_ANNOTATION_MIGRATED, 'mac_content_ai_annotation', 0, "mac_content_ai_annotation {$count} 行，按标签/简介/分类拆成 AI 建议迁入");
    }

    public function run(Report $report): void
    {
        if (!V10Tables::exists('content_ai_annotation')) {
            return;
        }

        Db::name('ai_suggestion')->where('prompt_version', self::PROMPT_VERSION)->where('ai_task_id', 0)->delete();

        $source  = 0;
        $written = 0;
        $skipped = 0;
        $dupes   = 0;
        $cursor  = 0;
        while (($rows = $this->fetchChunk($cursor)) !== []) {
            $cursor = (int) $rows[array_key_last($rows)]['id'];
            $source += count($rows);
            $current = $this->currentValues($rows);
            $pending = $this->otherPending($rows);
            $insert  = [];
            foreach ($rows as $row) {
                $mid = (int) $row['mid'];
                $rid = (int) $row['content_id'];
                if (!isset($current[$mid][$rid])) {
                    ++$skipped;

                    continue;
                }
                foreach ($this->split($row, $current[$mid][$rid]) as $suggestion) {
                    if ($suggestion['status'] === AiSuggestionService::STATUS_PENDING && isset($pending["{$mid}:{$rid}:{$suggestion['type']}"])) {
                        ++$dupes;

                        continue;
                    }
                    $insert[] = $suggestion;
                }
            }
            if ($insert !== []) {
                Db::name('ai_suggestion')->insertAll($insert);
                $written += count($insert);
            }
        }

        if ($source === 0) {
            return;
        }
        $report->info($this->name(), ReportCode::CONTENT_AI_ANNOTATION_MIGRATED, 'mac_content_ai_annotation', 0, "mac_content_ai_annotation {$source} 行，迁入 AI 建议 {$written} 条，已有待确认建议而未重复建立 {$dupes} 条");
        if ($skipped > 0) {
            $report->info($this->name(), ReportCode::CONTENT_AI_ANNOTATION_SKIPPED, 'mac_content_ai_annotation', 0, "{$skipped} 行标注的内容在 v11 不存在或模块不是视频/文章，未迁入");
        }
    }

    /**
     * @param array<string, mixed>                                   $row
     * @param array{tag: string, summary: string, type_id: string}   $current
     *
     * @return list<array<string, mixed>>
     */
    private function split(array $row, array $current): array
    {
        $v10Status = (int) $row['status'];
        $failed    = $v10Status === 3;
        $status    = match ($v10Status) {
            1       => AiSuggestionService::STATUS_ACCEPTED,
            2       => AiSuggestionService::STATUS_REJECTED,
            default => AiSuggestionService::STATUS_PENDING,
        };

        $values = [
            'tag'     => trim((string) $row['ai_tags']),
            'summary' => trim((string) $row['ai_summary']),
            'type_id' => (int) $row['ai_type_id'] > 0 ? (string) (int) $row['ai_type_id'] : '',
        ];

        $provider  = trim((string) $row['provider']);
        $model     = trim((string) $row['model']);
        $created   = Convert::unixToDatetime((int) $row['time_add']);
        $updated   = Convert::unixToDatetime((int) $row['time_update']) ?? $created;
        $processed = in_array($status, [AiSuggestionService::STATUS_ACCEPTED, AiSuggestionService::STATUS_REJECTED], true) ? $updated : null;
        $errorMsg  = trim((string) $row['error_msg']);

        $out = [];
        foreach ($values as $type => $value) {
            if (!$failed && $value === '') {
                continue;
            }
            $out[] = [
                'mid'              => (int) $row['mid'],
                'rid'              => (int) $row['content_id'],
                'type'             => $type,
                'status'           => $status,
                'ai_task_id'       => 0,
                'prompt_version'   => self::PROMPT_VERSION,
                'model'            => mb_substr($provider !== '' && $model !== '' ? $provider . '/' . $model : $provider . $model, 0, 100),
                'original_value'   => $current[$type],
                'suggested_value'  => $failed ? null : $value,
                'generation_error' => $failed ? mb_substr($errorMsg !== '' ? $errorMsg : self::FAILED_DEFAULT, 0, 500) : null,
                'confidence'       => $failed ? null : max(0.0, min(1.0, (float) $row['ai_confidence'])),
                'processed_by'     => null,
                'processed_at'     => $processed,
                'reverted_by'      => null,
                'reverted_at'      => null,
                'created_at'       => $created,
                'updated_at'       => $updated,
            ];
        }

        return $out;
    }

    /**
     * 目标内容的当前值，`[mid][rid] => [tag, summary, type_id]`；目标行不存在的不出现在结果里。
     *
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<int, array<int, array{tag: string, summary: string, type_id: string}>>
     */
    private function currentValues(array $rows): array
    {
        $out = [];
        foreach (self::TABLE_BY_MID as $mid => $table) {
            $rids = array_values(array_unique(array_map(
                static fn (array $r): int => (int) $r['content_id'],
                array_filter($rows, static fn (array $r): bool => (int) $r['mid'] === $mid),
            )));
            if ($rids === []) {
                continue;
            }
            foreach (Db::name($table)->whereIn('id', $rids)->field('id,blurb,type_id')->select()->toArray() as $content) {
                $out[$mid][(int) $content['id']] = ['tag' => '', 'summary' => (string) $content['blurb'], 'type_id' => (string) (int) $content['type_id']];
            }
            /** @var \think\db\Query $query */
            $query = Db::name('content_tag');
            $tags  = $query->alias('ct')->join('tag t', 'ct.tag_id = t.id')
                ->where('ct.mid', $mid)->whereIn('ct.rid', $rids)
                ->order('ct.rid', 'asc')->order('ct.sort', 'asc')
                ->field('ct.rid, t.name')->select()->toArray();
            $names = [];
            foreach ($tags as $tag) {
                $names[(int) $tag['rid']][] = (string) $tag['name'];
            }
            foreach ($names as $rid => $list) {
                if (isset($out[$mid][$rid])) {
                    $out[$mid][$rid]['tag'] = implode(',', $list);
                }
            }
        }

        return $out;
    }

    /**
     * 本批内容已有的、不是本步写入的待确认建议，键 `mid:rid:type`。
     *
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<string, true>
     */
    private function otherPending(array $rows): array
    {
        $out = [];
        foreach (array_keys(self::TABLE_BY_MID) as $mid) {
            $rids = array_values(array_unique(array_map(
                static fn (array $r): int => (int) $r['content_id'],
                array_filter($rows, static fn (array $r): bool => (int) $r['mid'] === $mid),
            )));
            if ($rids === []) {
                continue;
            }
            foreach (Db::name('ai_suggestion')->where('mid', $mid)->whereIn('rid', $rids)->where('status', AiSuggestionService::STATUS_PENDING)->field('rid,type')->select()->toArray() as $r) {
                $out["{$mid}:{$r['rid']}:{$r['type']}"] = true;
            }
        }

        return $out;
    }

    /** @return array<int, array<string, mixed>> */
    private function fetchChunk(int $afterId): array
    {
        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');
        /** @var \think\db\Query $query */
        $query = $connection->newQuery();

        /** @var array<int, array<string, mixed>> */
        return $query->name('content_ai_annotation')
            ->field('id,mid,content_id,ai_tags,ai_summary,ai_type_id,ai_confidence,status,provider,model,error_msg,time_add,time_update')
            ->where('id', '>', $afterId)
            ->order('id', 'asc')
            ->limit(self::CHUNK)
            ->select()
            ->toArray();
    }
}
