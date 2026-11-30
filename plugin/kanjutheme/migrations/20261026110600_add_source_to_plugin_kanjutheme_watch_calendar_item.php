<?php

declare(strict_types=1);

use think\migration\Migrator;

/** kanjutheme：追剧日历 item 增加 source（auto|pin），便于排查钉日条目。 */
final class AddSourceToPluginKanjuthemeWatchCalendarItem extends Migrator
{
    public function up(): void
    {
        $table = $this->table('plugin_kanjutheme_watch_calendar_item');
        if ($table->hasColumn('source')) {
            return;
        }
        $table
            ->addColumn('source', 'string', [
                'limit'   => 8,
                'null'    => false,
                'default' => 'auto',
                'comment' => 'auto|pin',
                'after'   => 'forecast_json',
            ])
            ->update();
    }

    public function down(): void
    {
        $table = $this->table('plugin_kanjutheme_watch_calendar_item');
        if ($table->hasColumn('source')) {
            $table->removeColumn('source')->update();
        }
    }
}
