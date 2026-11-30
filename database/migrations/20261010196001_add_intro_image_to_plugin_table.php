<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * ：`plugin` 表补 `intro`、`image` 两列，供后台本地插件列表展示（照 v10 `Addon::downloaded` 行里的
 * `intro`/`image`）。市场插件安装登记时从 manifest 的可选同名字段写入；内置插件没有这两项，保持空串。
 *
 * 幂等：逐列 `hasColumn()` 判断，重复执行不报错；`down()` 同样逐列判断后删除，只删本迁移新增的两列。
 */
final class AddIntroImageToPluginTable extends Migrator
{
    public function up(): void
    {
        $table = $this->table('plugin');
        if (!$table->hasColumn('intro')) {
            $table->addColumn('intro', 'string', ['limit' => 500, 'null' => false, 'default' => '', 'comment' => '简介（manifest intro）', 'after' => 'author']);
        }
        if (!$table->hasColumn('image')) {
            $table->addColumn('image', 'string', ['limit' => 500, 'null' => false, 'default' => '', 'comment' => '封面图地址（manifest image）', 'after' => 'intro']);
        }
        $table->update();
    }

    public function down(): void
    {
        $table = $this->table('plugin');
        foreach (['image', 'intro'] as $column) {
            if ($table->hasColumn($column)) {
                $table->removeColumn($column);
            }
        }
        $table->update();
    }
}
