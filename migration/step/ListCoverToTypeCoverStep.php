<?php

declare(strict_types=1);

namespace migration\step;

use app\common\service\ListCoverToTypeCoverMigrator;
use app\common\util\CacheKey;
use migration\Report;
use migration\ReportCode;
use migration\Step;
use think\facade\Db;

/**
 * 主题 list_cover（h/v）→ type.extend.cover（比例 token）。须排在 TypeStep 与
 * ThemeDisplayConfigStep 之后（读目标库 type + theme_display_config.list_cover_json）。
 *
 * precheck 只读计划并写报告；run 幂等写入。活站同口径见 Phinx
 * `MigrateListCoverIntoTypeExtend`。
 */
final class ListCoverToTypeCoverStep implements Step
{
    public function __construct(private readonly CacheKey $cacheKey)
    {
    }

    public function name(): string
    {
        return 'list_cover_to_type_cover';
    }

    public function precheck(Report $report): void
    {
        if (!$this->tablesReady($report)) {
            return;
        }
        $this->reportPlan($report, ListCoverToTypeCoverMigrator::plan(
            ListCoverToTypeCoverMigrator::loadListCoverFromDb(),
            ListCoverToTypeCoverMigrator::loadTypesById(),
            ListCoverToTypeCoverMigrator::loadOrientRatiosFromDb(),
        ), dryRun: true);
    }

    public function run(Report $report): void
    {
        if (!$this->tablesReady($report)) {
            return;
        }
        $plan = ListCoverToTypeCoverMigrator::migrateFromDb($this->cacheKey);
        $this->reportPlan($report, $plan, dryRun: false);
    }

    private function tablesReady(Report $report): bool
    {
        try {
            Db::name('type')->field('id')->limit(1)->select();
            Db::name('theme_display_config')->field('id')->limit(1)->select();
        } catch (\Throwable $e) {
            $report->warn(
                $this->name(),
                ReportCode::LIST_COVER_MIGRATE_TABLE_MISSING,
                'type',
                0,
                'type 或 theme_display_config 表不可用，跳过 list_cover→cover 迁移：' . $e->getMessage(),
            );

            return false;
        }

        return true;
    }

    /**
     * @param array{
     *     updates: array<int, array{id: int, cover: string, extend: array<string, mixed>}>,
     *     updated: int,
     *     skipped_existing: int,
     *     missing_type: int,
     *     missing_ids: list<int>,
     *     live_skipped: bool,
     * } $plan
     */
    private function reportPlan(Report $report, array $plan, bool $dryRun): void
    {
        $prefix = $dryRun ? '预检' : '迁移';
        $report->info(
            $this->name(),
            ReportCode::LIST_COVER_MIGRATE_SUMMARY,
            'theme_display_config',
            1,
            sprintf(
                '%s list_cover→type.extend.cover：updated=%d skipped_existing=%d missing_type=%d live_skipped=%s',
                $prefix,
                $plan['updated'],
                $plan['skipped_existing'],
                $plan['missing_type'],
                $plan['live_skipped'] ? 'yes' : 'no',
            ),
        );

        foreach ($plan['updates'] as $item) {
            $report->info(
                $this->name(),
                ReportCode::LIST_COVER_MIGRATE_UPDATED,
                'type',
                $item['id'],
                ($dryRun ? '将写入' : '已写入') . ' cover=' . $item['cover'],
            );
        }

        foreach ($plan['missing_ids'] as $id) {
            $report->warn(
                $this->name(),
                ReportCode::LIST_COVER_MIGRATE_MISSING_TYPE,
                'list_cover.vod',
                $id,
                'list_cover.vod 引用的 type.id 在目标 type 表不存在，已跳过',
            );
        }

        if ($plan['live_skipped']) {
            $report->warn(
                $this->name(),
                ReportCode::LIST_COVER_MIGRATE_LIVE_SKIPPED,
                'list_cover',
                'live_default',
                'type.mid 无 live（直播不走分类表），live_default 无法写入 type.extend.cover，已跳过',
            );
        }
    }
}
