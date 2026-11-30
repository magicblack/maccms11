<?php

declare(strict_types=1);

namespace migration\step;

use app\common\enum\ImageSyncFailureReason;
use app\common\service\image\ImageFieldScope;
use migration\Report;
use migration\ReportCode;
use migration\Step;
use migration\support\ImageErrMarker;
use migration\support\V10Tables;
use think\facade\Db;

/**
 * v10 封面字段的图片同步失败标记 → `image_sync_failure`。
 *
 * v10 在 `*_pic` 末尾追加 `#err`/`#errYYYY-MM-DD` 记失败（见 {@see ImageErrMarker}），后台「图片同步」按它筛选：
 * `opt=1` 跳过带标记的、`opt=2` 只跳过当日标记的、`opt=3` 只处理带标记的（`application/admin/controller/Images.php:107-114`）。
 * v11 的内容步骤写入时已去掉标记（不进内容字段），本步骤读源库带标记的行，在失败台账登记一条：`field=pic`、`url` 为去掉标记后的地址、
 * `failed_at` 取标记日期（不带日期的 `#err` 记 NULL——v10 `opt=2` 从不把它当成当日失败）、`reason=unknown`（v10 不记原因）。
 *
 * 只在目标行当前的 `pic` 仍等于去掉标记后的地址时登记：目标行不存在（被内容步骤跳过）或已被改成别的地址时，这条失败已不成立。
 * 幂等：唯一键 `(mid, rid, field)` 上 upsert，重复执行不累加 `attempts`。必须排在七个内容步骤之后（读目标行）。
 */
final class ImageErrMarkerStep implements Step
{
    /** v10 打标记的模块：图片同步六个模块（Images.php:53-97）+ 漫画（v10 Manga.php:40 同样按 #err 筛选）。 */
    private const TABLES = ['vod', 'art', 'topic', 'actor', 'role', 'website', 'manga'];

    private const CHUNK = 500;

    public function name(): string
    {
        return 'image_err_marker';
    }

    public function precheck(Report $report): void
    {
        foreach ($this->sourceTables() as $table) {
            $marked = 0;
            $cursor = 0;
            while (($rows = $this->fetchMarkedChunk($table, $cursor)) !== []) {
                $marked += count($rows);
                $cursor = (int) $rows[array_key_last($rows)]['id'];
            }
            if ($marked > 0) {
                $report->info($this->name(), ReportCode::IMAGE_ERR_MARKER_CONVERTED, 'mac_' . $table, 0, "封面带 #err 标记 {$marked} 行，迁移时去掉标记并登记为同步失败");
            }
        }
    }

    public function run(Report $report): void
    {
        foreach ($this->sourceTables() as $table) {
            $mid = ImageFieldScope::midForTable($table);
            if ($mid === null) {
                continue;
            }
            $marked     = 0;
            $registered = 0;
            $cursor     = 0;
            while (($rows = $this->fetchMarkedChunk($table, $cursor)) !== []) {
                $marked += count($rows);
                $cursor = (int) $rows[array_key_last($rows)]['id'];
                /** @var array<int|string, string> $current */
                $current = Db::name($table)->whereIn('id', array_column($rows, 'id'))->column('pic', 'id');
                foreach ($rows as $row) {
                    $parsed = ImageErrMarker::parse((string) $row['pic']);
                    $id     = (int) $row['id'];
                    if ($parsed === null || $parsed['url'] === '' || !isset($current[$id]) || (string) $current[$id] !== $parsed['url']) {
                        continue;
                    }
                    $this->register($mid, $id, $parsed['url'], $parsed['date']);
                    ++$registered;
                }
            }
            if ($marked > 0) {
                $report->info($this->name(), ReportCode::IMAGE_ERR_MARKER_CONVERTED, 'mac_' . $table, 0, "封面带 #err 标记 {$marked} 行，登记同步失败 {$registered} 条");
            }
        }
    }

    /** @return list<string> 源库里存在的表（旧版本 v10 没有 mac_manga，同 V10Tables 的口径按无数据处理） */
    private function sourceTables(): array
    {
        return array_values(array_filter(self::TABLES, static fn (string $table): bool => V10Tables::exists($table)));
    }

    private function register(int $mid, int $rid, string $url, ?string $date): void
    {
        $url      = mb_substr($url, 0, 1024);
        $failedAt = $date === null ? null : $date . ' 00:00:00';

        /** @var \think\db\Query $query */
        $query = Db::name('image_sync_failure');
        $query
            ->duplicate(['url' => $url, 'reason' => ImageSyncFailureReason::Unknown->value, 'failed_at' => $failedAt])
            ->insert([
                'mid'       => $mid,
                'rid'       => $rid,
                'field'     => 'pic',
                'url'       => $url,
                'reason'    => ImageSyncFailureReason::Unknown->value,
                'attempts'  => 1,
                'failed_at' => $failedAt,
            ]);
    }

    /** @return array<int, array{id: int|string, pic: string}> */
    private function fetchMarkedChunk(string $table, int $afterId): array
    {
        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');
        /** @var \think\db\Query $query */
        $query = $connection->newQuery();

        /** @var array<int, array{id: int|string, pic: string}> */
        return $query->name($table)
            ->field("{$table}_id AS id, {$table}_pic AS pic")
            ->where("{$table}_id", '>', $afterId)
            ->whereLike("{$table}_pic", '%' . ImageErrMarker::NEEDLE . '%')
            ->order("{$table}_id", 'asc')
            ->limit(self::CHUNK)
            ->select()
            ->toArray();
    }
}
