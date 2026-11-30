<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * `static_warm_task` 补三列：`category_ids`（详情页按分类限定，v10 `Make.php` `info`/`plot_info` 的 `vodtype/arttype`）、
 * `labels`（自定义页名，v10 `label`）、`rss_variants`（RSS 变体，v10 `rss` 的 `ac2`）。
 *
 * 登记时快照，与 `page_types`/`type_ids`/`devices`/`site_ids` 同样「不随后续配置变更漂移」。均可空：既有行与不提供这几列的测试夹具都是 NULL，
 * 即改动前的行为（不限定分类、没有自定义页与 RSS 目标）。
 *
 * **幂等**：`up()` 逐列 `hasColumn()` 判断，已存在不再添加；`down()` 同样判断后再删，重复执行不报错。
 */
final class AddTargetsToStaticWarmTaskTable extends Migrator
{
    private const COLUMNS = [
        'category_ids' => ['after' => 'type_ids', 'comment' => '详情页按分类限定（type_id IN），登记时快照；NULL 表示不限定'],
        'labels'       => ['after' => 'category_ids', 'comment' => 'label 页型的自定义页名清单，登记时快照；NULL 表示没有 label 目标'],
        'rss_variants' => ['after' => 'labels', 'comment' => 'rss 页型的变体清单（index/baidu/google/so/sogou/bing/sm），登记时快照；NULL 表示没有 rss 目标'],
    ];

    public function up(): void
    {
        foreach (self::COLUMNS as $name => $options) {
            $table = $this->table('static_warm_task');
            if (!$table->hasColumn($name)) {
                $table->addColumn($name, 'json', ['null' => true, 'default' => null] + $options)->update();
            }
        }
    }

    public function down(): void
    {
        foreach (array_reverse(array_keys(self::COLUMNS)) as $name) {
            $table = $this->table('static_warm_task');
            if ($table->hasColumn($name)) {
                $table->removeColumn($name)->update();
            }
        }
    }
}
