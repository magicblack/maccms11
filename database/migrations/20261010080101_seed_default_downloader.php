<?php

declare(strict_types=1);

use app\common\util\DefaultDownloaderSeed;
use think\migration\Migrator;

/**
 * 全新安装播种 v10 出厂下载器：`http`、`xunlei` 两条，数据定义见 `DefaultDownloaderSeed`
 * （v10 `application/extra/voddowner.php`）。
 *
 * 幂等：
 *   - `up()`：`downloader` 表已有行即整体跳过——升级站点的下载器由 `v10:migrate` 迁入，不能叠加出厂数据；
 *     重复执行也不会重复写入。
 *   - `down()`：只删除内容仍与出厂值一致的行，被改过的行保留并输出提示，不做静默数据丢失。
 *
 * 空库先 `migrate:run` 再 `v10:migrate` 时，出厂行由 `migration\step\DownloaderStep` 在写入前清掉，
 * 迁入结果等于 v10 源库。
 */
final class SeedDefaultDownloader extends Migrator
{
    public function up(): void
    {
        if ($this->fetchRow('SELECT `id` FROM `downloader` LIMIT 1') !== false) {
            return;
        }

        $now  = date('Y-m-d H:i:s');
        $rows = array_map(
            static fn (array $row): array => array_merge($row, ['created_at' => $now, 'updated_at' => $now]),
            DefaultDownloaderSeed::rows(),
        );
        $this->table('downloader')->insert($rows)->saveData();
    }

    public function down(): void
    {
        $columns = '`id`,`' . implode('`,`', DefaultDownloaderSeed::COMPARABLE_COLUMNS) . '`';
        foreach (DefaultDownloaderSeed::rows() as $seed) {
            /** @var array<int, array<string, mixed>> $rows */
            $rows = $this->fetchAll("SELECT {$columns} FROM `downloader` WHERE `code` = '{$seed['code']}'");
            foreach ($rows as $row) {
                $id = (int) $row['id'];
                if (!DefaultDownloaderSeed::matches($row)) {
                    $this->getOutput()?->writeln("<comment>downloader id={$id}（{$seed['code']}）的内容已被修改，跳过删除（down 不覆盖站长改动，请手工处理）</comment>");

                    continue;
                }

                $this->execute("DELETE FROM `downloader` WHERE `id` = {$id}");
            }
        }
    }
}
