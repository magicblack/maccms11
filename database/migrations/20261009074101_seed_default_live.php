<?php

declare(strict_types=1);

use app\common\util\DefaultLiveSeed;
use think\migration\Migrator;

/**
 * 全新安装播种 v10 出厂直播数据：4 个分类、17 个 CCTV 频道，
 * 数据定义见 `DefaultLiveSeed`（v10 `install.sql:1934-1938`、`:1979-1996`）。
 *
 * 幂等：
 *   - `up()`：`live_category` 或 `live` 任一表已有行即整体跳过——升级站点的直播
 *     数据由 `v10:migrate` 迁入，不能叠加出厂数据；重复执行也不会重复写入。
 *   - `down()`：只删除内容仍与出厂值一致的行（频道还要求线路未改、没有译文；
 *     分类还要求不再被任何频道引用），被改过或仍被引用的行保留并输出提示，
 *     不做静默数据丢失。
 *
 * 空库先 `migrate:run` 再 `v10:migrate` 时，出厂行由 `migration\support\LiveFactorySeed`
 * 在 `LiveCategoryStep`/`LiveStep` 写入前清掉，迁入结果等于 v10 源库。
 */
final class SeedDefaultLive extends Migrator
{
    public function up(): void
    {
        if ($this->fetchRow('SELECT `id` FROM `live_category` LIMIT 1') !== false
            || $this->fetchRow('SELECT `id` FROM `live` LIMIT 1')       !== false) {
            return;
        }

        $now = date('Y-m-d H:i:s');

        $categories = array_map(
            static fn (array $row): array => array_merge($row, ['created_at' => $now, 'updated_at' => $now]),
            DefaultLiveSeed::categories(),
        );
        $this->table('live_category')->insert($categories)->saveData();

        $cctv   = $this->fetchRow("SELECT `id` FROM `live_category` WHERE `en` = '" . DefaultLiveSeed::CHANNEL_CATEGORY_EN . "'");
        $cateId = is_array($cctv) ? (int) $cctv['id'] : 0;

        foreach (DefaultLiveSeed::channels() as $channel) {
            $this->table('live')->insert(array_merge($channel, [
                'cate_id'    => $cateId,
                'created_at' => $now,
                'updated_at' => $now,
            ]))->saveData();

            $live = $this->fetchRow("SELECT `id` FROM `live` WHERE `en` = '{$channel['en']}' ORDER BY `id` DESC LIMIT 1");
            $this->table('live_url')->insert([
                'live_id'  => is_array($live) ? (int) $live['id'] : 0,
                'sort'     => 1,
                'quality'  => DefaultLiveSeed::URL_QUALITY,
                'protocol' => DefaultLiveSeed::URL_PROTOCOL,
                'url'      => DefaultLiveSeed::urlFor($channel['en']),
            ])->saveData();
        }
    }

    public function down(): void
    {
        $columns = '`id`,`cate_id`,`' . implode('`,`', DefaultLiveSeed::LIVE_COMPARABLE_COLUMNS) . '`';
        foreach (DefaultLiveSeed::channels() as $seed) {
            /** @var array<int, array<string, mixed>> $rows */
            $rows = $this->fetchAll("SELECT {$columns} FROM `live` WHERE `en` = '{$seed['en']}'");
            foreach ($rows as $row) {
                $id = (int) $row['id'];
                /** @var array<int, array<string, mixed>> $urls */
                $urls    = $this->fetchAll("SELECT `sort`,`quality`,`protocol`,`url` FROM `live_url` WHERE `live_id` = {$id}");
                $hasI18n = $this->fetchRow("SELECT `live_id` FROM `live_i18n` WHERE `live_id` = {$id} LIMIT 1") !== false;

                if ($hasI18n || !DefaultLiveSeed::matchesChannel($row, $urls)) {
                    $this->getOutput()?->writeln("<comment>live id={$id}（{$seed['en']}）的内容已被修改，跳过删除（down 不覆盖站长改动，请手工处理）</comment>");

                    continue;
                }

                $this->execute("DELETE FROM `live_url` WHERE `live_id` = {$id}");
                $this->execute("DELETE FROM `live` WHERE `id` = {$id}");
            }
        }

        $columns = '`id`,`' . implode('`,`', DefaultLiveSeed::CATEGORY_COMPARABLE_COLUMNS) . '`';
        foreach (DefaultLiveSeed::categories() as $seed) {
            /** @var array<int, array<string, mixed>> $rows */
            $rows = $this->fetchAll("SELECT {$columns} FROM `live_category` WHERE `en` = '{$seed['en']}'");
            foreach ($rows as $row) {
                $id = (int) $row['id'];
                if (!DefaultLiveSeed::matchesCategory($row)) {
                    $this->getOutput()?->writeln("<comment>live_category id={$id}（{$seed['en']}）的内容已被修改，跳过删除（down 不覆盖站长改动，请手工处理）</comment>");

                    continue;
                }
                if ($this->fetchRow("SELECT `id` FROM `live` WHERE `cate_id` = {$id} LIMIT 1") !== false) {
                    $this->getOutput()?->writeln("<comment>live_category id={$id}（{$seed['en']}）仍有频道引用，跳过删除</comment>");

                    continue;
                }

                $this->execute("DELETE FROM `live_category` WHERE `id` = {$id}");
            }
        }
    }
}
