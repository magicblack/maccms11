<?php

declare(strict_types=1);

namespace app\common\service\cj;

/**
 * v10 `mac_cj_node` 行 → v11 节点字段。
 *
 * - 列名：`sourcecharset`→`source_charset`、`sourcetype`→`source_type`、`urlpage`→`url_page`，其余同名。
 * - `customize_config`：v10 以 `JSON_FORCE_OBJECT` 存成 `{"0":{...}}`（`admin/controller/Cj.php:53`），v11 是列表；`en_name` 不合 v11 规则或重复的项丢弃。
 * - `program_config`：v10 `{map: {库列名: 来源}, funcs: {库列名: 函数名}}`（`Cj.php:85-94`，发布时 `$funcs[$a]($value)` 调任意全局函数），
 *   v11 `{map: {目标: 来源}, convert: {目标: [转换]}}`（`CjNodeService::assertProgramConfig()`）。库列名去 `vod_`/`art_` 前缀、`type_id` → `type`；
 *   目标不在 v11 白名单（{@see CjNodeService::mapTargets()}，入库条目字段）的映射丢弃；函数只保留 v11 转换白名单内的（v11 取舍 9：不执行任意函数）。
 *
 * 返回的 `customize_config`/`program_config` 是数组（迁移写库前自行编码），`dropped` 是丢弃项说明。
 */
final class CjNodeV10Mapper
{
    private const CUSTOM_KEY_PATTERN = '/^[a-z][a-z0-9_]{0,29}$/';

    /**
     * 判定一份文档是 v10 节点行（有任一 v10 专有列名）。
     *
     * @param array<string, mixed> $row
     */
    public static function isV10Row(array $row): bool
    {
        return array_key_exists('nodeid', $row) || array_key_exists('sourcetype', $row) || array_key_exists('urlpage', $row);
    }

    /**
     * @param array<string, mixed> $row v10 节点行
     *
     * @return array{fields: array<string, mixed>, dropped: list<string>}
     */
    public static function map(array $row): array
    {
        $dropped = [];

        $custom = [];
        $seen   = [];
        $raw    = is_array($row['customize_config'] ?? null) ? $row['customize_config'] : json_decode((string) ($row['customize_config'] ?? ''), true);
        foreach (is_array($raw) ? $raw : [] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $enName = (string) ($item['en_name'] ?? '');
            $name   = trim((string) ($item['name'] ?? ''));
            if ($name === '' || preg_match(self::CUSTOM_KEY_PATTERN, $enName) !== 1 || isset($seen[$enName])) {
                $dropped[] = "customize_config.{$enName}";
                continue;
            }
            $seen[$enName] = true;
            $custom[]      = ['name' => $name, 'en_name' => $enName, 'rule' => (string) ($item['rule'] ?? ''), 'html_rule' => (string) ($item['html_rule'] ?? '')];
        }

        $map     = [];
        $convert = [];
        $program = is_array($row['program_config'] ?? null) ? $row['program_config'] : json_decode((string) ($row['program_config'] ?? ''), true);
        $program = is_array($program) ? $program : [];
        $funcs   = is_array($program['funcs'] ?? null) ? $program['funcs'] : [];
        foreach (is_array($program['map'] ?? null) ? $program['map'] : [] as $column => $source) {
            $target = self::target((string) $column);
            if (!in_array($target, CjNodeService::mapTargets(), true) || !is_string($source) || $source === '') {
                $dropped[] = "program_config.map.{$column}";
                continue;
            }
            $map[$target] = $source;
            $func         = trim((string) ($funcs[$column] ?? ''));
            if ($func === '') {
                continue;
            }
            if (in_array($func, CjNodeService::ALLOWED_CONVERTS, true)) {
                $convert[$target] = [$func];
            } else {
                $dropped[] = "program_config.funcs.{$column}={$func}";
            }
        }

        $str = static fn (string $key): string => (string) ($row[$key] ?? '');
        $int = static fn (string $key): int => (int) ($row[$key] ?? 0);

        return [
            'fields' => [
                'name'               => $str('name'),
                'mid'                => $int('mid'),
                'source_charset'     => $str('sourcecharset'),
                'source_type'        => $int('sourcetype'),
                'url_page'           => $str('urlpage'),
                'pagesize_start'     => $int('pagesize_start'),
                'pagesize_end'       => $int('pagesize_end'),
                'page_base'          => $str('page_base'),
                'par_num'            => $int('par_num'),
                'url_contain'        => $str('url_contain'),
                'url_except'         => $str('url_except'),
                'url_start'          => $str('url_start'),
                'url_end'            => $str('url_end'),
                'title_rule'         => $str('title_rule'),
                'title_html_rule'    => $str('title_html_rule'),
                'type_rule'          => $str('type_rule'),
                'type_html_rule'     => $str('type_html_rule'),
                'content_rule'       => $str('content_rule'),
                'content_html_rule'  => $str('content_html_rule'),
                'content_page_start' => $str('content_page_start'),
                'content_page_end'   => $str('content_page_end'),
                'content_page_rule'  => $int('content_page_rule'),
                'content_page'       => $int('content_page'),
                'content_nextpage'   => $str('content_nextpage'),
                'down_attachment'    => $int('down_attachment'),
                'watermark'          => $int('watermark'),
                'coll_order'         => $int('coll_order'),
                'customize_config'   => $custom,
                'program_config'     => ['map' => $map, 'convert' => $convert],
            ],
            'dropped' => $dropped,
        ];
    }

    /** v10 库列名 → v11 映射目标：`type_id` → `type`，其余去 `vod_`/`art_` 前缀。 */
    private static function target(string $column): string
    {
        if ($column === 'type_id') {
            return 'type';
        }

        return (string) preg_replace('/^(vod|art)_/', '', $column);
    }
}
