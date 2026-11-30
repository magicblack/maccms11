<?php

declare(strict_types=1);

namespace migration\step;

use app\common\util\CacheKey;
use migration\Report;
use migration\ReportCode;
use migration\Step;
use migration\support\Convert;
use migration\support\Ledger;
use migration\support\RowHash;
use migration\support\TargetGuard;
use think\facade\Db;

/**
 * `mac_vod_audit_rule` → `vod_audit_rule`（阶段 2E1 计划「2E1」第 4 条）。去
 * `rule_` 前缀；时间按全局规则 5（0 → NULL）；`type` 限定
 * `title_keyword|pic_empty|pic_invalid`，`action` 限定 0-2，任一不合规都整行
 * 拒绝、不写入；幂等同地基（主键 `id` 保留 v10 `rule_id`）。
 */
final class VodAuditRuleStep implements Step
{
    private const ALLOWED_TYPES = ['title_keyword', 'pic_empty', 'pic_invalid'];

    private const ALLOWED_ACTIONS = [0, 1, 2];

    public function __construct(private readonly CacheKey $cacheKey)
    {
    }

    public function name(): string
    {
        return 'vod_audit_rule';
    }

    public function precheck(Report $report): void
    {
        $prepared = $this->transformRows($this->sourceRows(), $report);
        $this->guardTarget($prepared, $report);
    }

    public function run(Report $report): void
    {
        $prepared = $this->transformRows($this->sourceRows(), $report);

        if (!$this->guardTarget($prepared, $report)) {
            return;
        }

        Db::transaction(function () use ($prepared): void {
            $hashes = [];
            foreach ($prepared as $attributes) {
                $this->upsert($attributes);
                $hashes[$attributes['id']] = RowHash::compute($attributes);
            }
            (new Ledger())->markFinished($this->name(), $hashes);
        });

        // 与 app\common\service\VodAuditRuleService 读缓存所用域一致
        // （`enabledRules()`/create()/update()/delete() 均 bump 'vod_audit_rule'）。
        $this->cacheKey->bumpDomain('vod_audit_rule');
    }

    /**
     * @param array<int, array<string, mixed>> $prepared
     */
    private function guardTarget(array $prepared, Report $report): bool
    {
        /** @var array<int, array<string, mixed>> $existing */
        $existing = Db::name('vod_audit_rule')->select()->toArray();

        $targetRows = array_map(
            static fn (array $row): array => [
                'id'         => (int) $row['id'],
                'key'        => null,
                'attributes' => self::attributesForHash($row),
            ],
            $existing,
        );

        $incomingRows = array_map(
            static fn (array $row): array => ['id' => (int) $row['id'], 'key' => null],
            $prepared,
        );

        return (new TargetGuard())->check(
            $report,
            $this->name(),
            'mac_vod_audit_rule',
            array_column($prepared, 'id'),
            $targetRows,
            $incomingRows,
        );
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function attributesForHash(array $row): array
    {
        return array_intersect_key($row, array_flip([
            'id', 'name', 'type', 'pattern', 'action', 'remark', 'status', 'sort', 'created_at', 'updated_at',
        ]));
    }

    /** @return array<int, array<string, mixed>> */
    private function sourceRows(): array
    {
        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');
        /** @var \think\db\Query $query */
        $query = $connection->newQuery();

        return $query->name('vod_audit_rule')->order('rule_id', 'asc')->select()->toArray();
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<int, array<string, mixed>>
     */
    public function transformRows(array $rows, Report $report): array
    {
        $prepared = [];

        foreach ($rows as $row) {
            $id = (int) $row['rule_id'];

            $type = (string) $row['rule_type'];
            if (!in_array($type, self::ALLOWED_TYPES, true)) {
                $report->error($this->name(), ReportCode::AUDIT_RULE_TYPE_INVALID, 'mac_vod_audit_rule', $id, "rule_type='{$type}' 不在允许集合 {title_keyword,pic_empty,pic_invalid} 内，已跳过、不写入");

                continue;
            }

            $action = (int) $row['rule_action'];
            if (!in_array($action, self::ALLOWED_ACTIONS, true)) {
                $report->error($this->name(), ReportCode::AUDIT_RULE_ACTION_INVALID, 'mac_vod_audit_rule', $id, "rule_action={$action} 不在允许集合 {0,1,2} 内，已跳过、不写入");

                continue;
            }

            $prepared[] = [
                'id'         => $id,
                'name'       => (string) $row['rule_name'],
                'type'       => $type,
                'pattern'    => (string) $row['rule_pattern'],
                'action'     => $action,
                'remark'     => (string) $row['rule_remark'],
                'status'     => (int) $row['rule_status'],
                'sort'       => (int) $row['rule_sort'],
                'created_at' => Convert::unixToDatetime((int) $row['rule_time_add']),
                'updated_at' => Convert::unixToDatetime((int) $row['rule_time']),
            ];
        }

        return $prepared;
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function upsert(array $attributes): void
    {
        /** @var \think\db\Query $query */
        $query = Db::name('vod_audit_rule');
        $query->duplicate(array_diff(array_keys($attributes), ['id']))->insert($attributes);
    }
}
