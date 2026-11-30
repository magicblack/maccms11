<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * 下载器出厂数据：照 v10 `application/extra/voddowner.php` 的 `http`、`xunlei` 两条，
 * 换算口径同 `DownloaderPayloadConverter` + `DownloaderStep`（`name` 取 `from`；两条 v10 `sort` 都是 90，
 * 换成 v11 升序都是 0；`target` `_self` → 0，`ps` '0' → 0）。
 *
 * 供两处复用：
 *   - `database/migrations/20261010080101_seed_default_downloader.php`（全新安装落库，`down()` 判断哪些行仍是出厂原值）；
 *   - `migration\step\DownloaderStep`（`v10:migrate` 遇「账本为空 + 表里只有未改动的出厂行」时视同空表，
 *     正式迁移先清掉再迁入 v10 数据，做法同 #741 `LiveFactorySeed`）。
 */
final class DefaultDownloaderSeed
{
    /** @var array<int, string> 比对是否仍为出厂值的列（不含 id 与时间戳）。 */
    public const COMPARABLE_COLUMNS = ['code', 'name', 'show_name', 'status', 'sort', 'options'];

    /**
     * @return array<int, array{code: string, name: string, show_name: string, status: int, sort: int, options: string}>
     */
    public static function rows(): array
    {
        $rows = [];
        foreach (['http' => 'http下载', 'xunlei' => 'xunlei下载'] as $code => $show) {
            $rows[] = [
                'code'      => $code,
                'name'      => $code,
                'show_name' => $show,
                'status'    => 1,
                'sort'      => 0,
                'options'   => (string) json_encode([
                    'description' => 'des提示信息',
                    'tip'         => 'tip提示信息',
                    'target'      => 0,
                    'is_parse'    => 0,
                    'parse_url'   => '',
                    'i18n'        => new \stdClass(),
                ], \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES),
            ];
        }

        return $rows;
    }

    /**
     * 这一行是否仍与某条出厂行完全一致（`options` 按解码后的值比较，不受 JSON 键序、空白影响）。
     *
     * @param array<string, mixed> $row
     */
    public static function matches(array $row): bool
    {
        foreach (self::rows() as $seed) {
            if ((string) ($row['code'] ?? '') !== $seed['code']) {
                continue;
            }
            foreach (self::COMPARABLE_COLUMNS as $column) {
                $actual = $row[$column] ?? null;
                if ($column === 'options') {
                    if (!is_string($actual) || self::canonical($actual) !== self::canonical($seed['options'])) {
                        return false;
                    }
                } elseif ((string) $actual !== (string) $seed[$column]) {
                    return false;
                }
            }

            return true;
        }

        return false;
    }

    /**
     * 整张表是否只有未改动的出厂行（空表不算）。
     *
     * @param array<int, array<string, mixed>> $rows `downloader` 表全部行
     */
    public static function isPristine(array $rows): bool
    {
        if ($rows === [] || count($rows) > count(self::rows())) {
            return false;
        }

        foreach ($rows as $row) {
            if (!self::matches($row)) {
                return false;
            }
        }

        return true;
    }

    /**
     * MySQL JSON 列会重排对象键，比较前按键排序。
     *
     * @return array<string, mixed>|null
     */
    private static function canonical(string $json): ?array
    {
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return null;
        }
        ksort($decoded);

        return $decoded;
    }
}
