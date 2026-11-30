<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * `theme_display_config` 补 v10 默认模板首页直播区读取的 `theme.live`。
 *
 * 可空：NULL = 从未写过，读取时取 `ThemeDisplayConfigService` 默认值（同既有 JSON 列口径）。可逆、幂等：先判列是否存在。
 */
final class AddLiveToThemeDisplayConfigTable extends Migrator
{
    public function up(): void
    {
        $table = $this->table('theme_display_config');
        if (!$table->hasColumn('live_json')) {
            $table->addColumn('live_json', 'json', ['null' => true, 'default' => null, 'comment' => '首页直播区显隐/标题/条数（对应 v10 theme.live）', 'after' => 'homemenu_json'])
                ->update();
        }
    }

    public function down(): void
    {
        $table = $this->table('theme_display_config');
        if ($table->hasColumn('live_json')) {
            $table->removeColumn('live_json')->update();
        }
    }
}
