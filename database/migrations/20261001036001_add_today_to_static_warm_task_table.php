<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * `static_warm_task` 补 `today` 列：支撑 `POST /admin/page-cache/warm`/
 * `action_type=page_cache_prewarm` 新增的 `today` 参数（对应 v10 `Make.php` 的 `ac2=day`「今日更新」，
 * 见 `app\common\service\seo\StaticWarmTaskService::targetIds()`）。
 *
 * 登记时快照，与 `page_types`/`type_ids`/`devices` 同样「不随后续配置变更漂移」。`tinyint unsigned NOT NULL DEFAULT 0`：
 * 既有行与直接 `insertGetId()` 不提供这一列的测试夹具都取 0，即改动前的行为（不限定当日更新）。
 *
 * **幂等**：`up()` 用 `hasColumn()` 判断，已存在不再添加；`down()` 同样判断后再删，重复执行不报错。
 */
final class AddTodayToStaticWarmTaskTable extends Migrator
{
    public function up(): void
    {
        $table = $this->table('static_warm_task');

        if (!$table->hasColumn('today')) {
            $table->addColumn('today', 'boolean', [
                'signed'  => false,
                'null'    => false,
                'default' => 0,
                'after'   => 'force_refresh',
                'comment' => '只预热当日更新的内容（v10 ac2=day），登记时快照；0 表示不限定（改动前的行为）',
            ])->update();
        }
    }

    public function down(): void
    {
        $table = $this->table('static_warm_task');

        if ($table->hasColumn('today')) {
            $table->removeColumn('today')->update();
        }
    }
}
