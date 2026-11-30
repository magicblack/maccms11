<?php

declare(strict_types=1);

use app\common\service\ListCoverToTypeCoverMigrator;
use app\common\util\CacheKey;
use think\migration\Migrator;

/**
 * 活站 v11 升级：把 `theme_display_config.list_cover_json`（h/v）写入尚无合法
 * `type.extend.cover` 的分类（比例 token）。口径与 v10→v11 步骤
 * `ListCoverToTypeCoverStep` 共用 {@see ListCoverToTypeCoverMigrator}。
 *
 * 幂等：已有 OPTIONS 合法 cover 不覆盖；重复执行 updated=0。
 * 不写 `cover_orient`。live_default 因 type 无 live mid 跳过。
 *
 * down 不回滚分类 cover（站长可能已在后台改过；应急请手工或从备份恢复）。
 */
final class MigrateListCoverIntoTypeExtend extends Migrator
{
    public function up(): void
    {
        if (!$this->hasTable('type') || !$this->hasTable('theme_display_config')) {
            return;
        }

        ListCoverToTypeCoverMigrator::migrateFromDb(app(CacheKey::class));
    }

    public function down(): void
    {
        // 有意空：不撤销已写入的 cover（可能与站长后续编辑纠缠）。
    }
}
