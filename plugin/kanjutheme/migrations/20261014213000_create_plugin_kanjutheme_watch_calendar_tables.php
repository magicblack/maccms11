<?php

declare(strict_types=1);

use think\migration\Migrator;

/** kanjutheme：追剧日历周快照 + 条目桶。 */
final class CreatePluginKanjuthemeWatchCalendarTables extends Migrator
{
    public function change(): void
    {
        $this->table('plugin_kanjutheme_watch_calendar_snapshot', [
            'id'          => false,
            'primary_key' => 'id',
            'engine'      => 'InnoDB',
            'collation'   => 'utf8mb4_0900_ai_ci',
            'comment'     => 'kanjutheme：追剧日历周快照',
        ])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true])
            ->addColumn('week_start_date', 'date', ['null' => false, 'comment' => '周一日期'])
            ->addColumn('generated_at', 'datetime', ['null' => false, 'comment' => '生成时间'])
            ->addColumn('item_count', 'integer', ['signed' => false, 'null' => false, 'default' => 0])
            ->addIndex(['week_start_date'], ['unique' => true, 'name' => 'uk_week_start'])
            ->create();

        $this->table('plugin_kanjutheme_watch_calendar_item', [
            'id'          => false,
            'primary_key' => 'id',
            'engine'      => 'InnoDB',
            'collation'   => 'utf8mb4_0900_ai_ci',
            'comment'     => 'kanjutheme：追剧日历条目',
        ])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true])
            ->addColumn('snapshot_id', 'biginteger', ['signed' => false, 'null' => false, 'comment' => '快照 id'])
            ->addColumn('vod_id', 'integer', ['signed' => false, 'null' => false, 'comment' => 'vod.id'])
            ->addColumn('bucket_date', 'date', ['null' => false, 'comment' => '归组日期'])
            ->addColumn('content_kind', 'string', ['limit' => 16, 'null' => false, 'default' => 'series', 'comment' => 'series|anime|movie|variety'])
            ->addColumn('title', 'string', ['limit' => 120, 'null' => false, 'default' => ''])
            ->addColumn('poster_url', 'string', ['limit' => 500, 'null' => false, 'default' => ''])
            ->addColumn('year', 'integer', ['signed' => false, 'null' => false, 'default' => 0])
            ->addColumn('heat_score', 'decimal', ['precision' => 12, 'scale' => 2, 'null' => false, 'default' => '0'])
            ->addColumn('latest_episode_label', 'string', ['limit' => 80, 'null' => false, 'default' => ''])
            ->addColumn('forecast_json', 'json', ['null' => true, 'comment' => '预测/实际上线语义'])
            ->addColumn('created_at', 'datetime', ['null' => false])
            ->addIndex(['snapshot_id', 'bucket_date', 'content_kind', 'heat_score'], ['name' => 'idx_snap_day_kind_heat'])
            ->addIndex(['snapshot_id', 'vod_id'], ['unique' => true, 'name' => 'uk_snap_vod'])
            ->create();
    }
}
