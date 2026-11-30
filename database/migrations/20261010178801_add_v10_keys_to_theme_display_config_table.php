<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * `theme_display_config` 补 v10 `mctheme.php` 里 v11 没承接的四个根键：`cover_ratio`（封面比例）、`badge`（角标开关）、
 * `ad_slots`（结构化广告位）、`homemenu`（移动端快捷入口）。`play.chatroom` 与 `list_cover.live_default` 存进既有的
 * `theme_play_json`/`list_cover_json`，不加列。
 *
 * 全部可空：NULL = 从未写过，读取时取 `ThemeDisplayConfigService` 默认值（同既有 JSON 列口径）。可逆、幂等：逐列先判是否存在。
 */
final class AddV10KeysToThemeDisplayConfigTable extends Migrator
{
    private const COLUMNS = [
        'cover_ratio_json' => '封面比例 h_w/h_h/v_w/v_h（对应 v10 theme.cover_ratio）',
        'badge_json'       => '连载角标/封面副标题开关（对应 v10 theme.badge）',
        'ad_slots_json'    => '结构化广告位 banner1/banner_swiper/icon1/bottom/sitejs（对应 v10 theme.ad_slots）',
        'homemenu_json'    => '移动端首页快捷入口（对应 v10 theme.homemenu）',
    ];

    public function up(): void
    {
        $table   = $this->table('theme_display_config');
        $changed = false;
        foreach (self::COLUMNS as $column => $comment) {
            if (!$table->hasColumn($column)) {
                $table->addColumn($column, 'json', ['null' => true, 'default' => null, 'comment' => $comment, 'after' => 'ads_json']);
                $changed = true;
            }
        }
        if ($changed) {
            $table->update();
        }
    }

    public function down(): void
    {
        $table   = $this->table('theme_display_config');
        $changed = false;
        foreach (array_keys(self::COLUMNS) as $column) {
            if ($table->hasColumn($column)) {
                $table->removeColumn($column);
                $changed = true;
            }
        }
        if ($changed) {
            $table->update();
        }
    }
}
