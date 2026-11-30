<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * `static_warm_task` 补三列：`unmade`（只预热未生成/更新后未生成的内容，v10 `ac2=nomake`）、
 * `vod_pages`（影片附带预热的页：play/down/role/plot，v10 `view.vod_play/vod_down/vod_role/vod_plot` 静态模式下随详情生成）、
 * `then_types`（详情预热完接着预热所选分类页，v10 `jump=1`）；另加 `progress_at`（最后一次进展时间）：详情页型不再截断后一次任务可能
 * 跑很久，看门狗改按它判定「无进展」，不按开始时间。
 *
 * 登记时快照，与其它任务参数列同样「不随后续配置变更漂移」。既有行：`unmade`/`then_types` 为 0、`vod_pages` 为 NULL，即改动前的行为。
 *
 * **幂等**：`up()` 逐列 `hasColumn()` 判断，已存在不再添加；`down()` 同样判断后再删，重复执行不报错。
 */
final class AddMakeOptionsToStaticWarmTaskTable extends Migrator
{
    public function up(): void
    {
        $columns = [
            'unmade'      => ['boolean', ['signed' => false, 'null' => false, 'default' => 0, 'after' => 'today', 'comment' => '只预热 made_at 为空或早于 updated_at 的内容（v10 nomake），登记时快照']],
            'vod_pages'   => ['json', ['null' => true, 'default' => null, 'after' => 'rss_variants', 'comment' => '影片附带预热的页（play/down/role/plot），登记时快照；NULL 表示只预热详情']],
            'progress_at' => ['datetime', ['null' => true, 'default' => null, 'after' => 'started_at', 'comment' => '最后一次处理目标的时间（成功或失败都刷新），看门狗按它判定无进展']],
            'then_types'  => ['boolean', ['signed' => false, 'null' => false, 'default' => 0, 'after' => 'vod_pages', 'comment' => '详情预热完接着预热 category_ids 分类页（v10 jump），登记时快照']],
        ];
        foreach ($columns as $name => [$type, $options]) {
            $table = $this->table('static_warm_task');
            if (!$table->hasColumn($name)) {
                $table->addColumn($name, $type, $options)->update();
            }
        }
    }

    public function down(): void
    {
        foreach (['progress_at', 'then_types', 'vod_pages', 'unmade'] as $name) {
            $table = $this->table('static_warm_task');
            if ($table->hasColumn($name)) {
                $table->removeColumn($name)->update();
            }
        }
    }
}
