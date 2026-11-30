<?php

declare(strict_types=1);

namespace app\common\service\bulkio;

use app\common\service\collect\PlayListCodec;

/**
 * 批量导入：v10 列名行 → v11 内容 Service 的 `create()/update()` 入参。
 * 与 `LegacyContentRows`（v11 → v10 列名的导出换算）一一对应的反向映射，**只接受 v11 内容 Service 允许写入的列**；
 * 其余列（计数、时间戳、关联 id、章节串等）由调用方列入「被忽略列」。纯静态、不查库：已存在记录的详情由调用方传入。
 *
 * 取值：整型列 `''` → 0、纯数字串 → int（其它值原样交给 Service，由它拒绝并给出行级原因）；评分列数字串 → float；
 * 名称列表（标签、分类、演员…）按英文逗号拆分、去空去重；`$$$` / `#` / `$` 串用 `PlayListCodec` 反解。
 *
 * **更新时的拆分数据**：Service 对拆分数据（播放 / 下载源、人员、剧情、页、章节、标签、分类、译文）是「缺省视为清空」的全量替换语义，
 * 而 v10 对文件里没出现的列是不动的。所以更新一条已存在记录时，这些键先取已有详情，再用文件里出现的列覆盖——文件没有的列保持原值。
 */
final class BulkImportRowMapper
{
    /** 类型：s 字符串、i 非负整数、f 评分。 */
    private const SCALARS = [
        'vod' => [
            'type_id'          => ['type_id', 'i'], 'group_id' => ['group_id', 'i'], 'vod_name' => ['name', 's'], 'vod_sub' => ['sub', 's'],
            'vod_en'           => ['en', 's'], 'vod_status' => ['status', 'i'], 'vod_audit_remark' => ['audit_remark', 's'], 'vod_letter' => ['letter', 's'],
            'vod_color'        => ['color', 's'], 'vod_pic' => ['pic', 's'], 'vod_pic_thumb' => ['pic_thumb', 's'], 'vod_pic_slide' => ['pic_slide', 's'],
            'vod_pic_original' => ['pic_original', 's'], 'vod_blurb' => ['blurb', 's'], 'vod_remarks' => ['remarks', 's'],
            'vod_pubdate'      => ['pubdate', 's'], 'vod_total' => ['total', 'i'], 'vod_serial' => ['serial', 's'], 'vod_tv' => ['tv', 's'],
            'vod_weekday'      => ['weekday', 's'], 'vod_area' => ['area', 's'], 'vod_lang' => ['lang', 's'], 'vod_year' => ['year', 'i'],
            'vod_version'      => ['version', 's'], 'vod_state' => ['state', 's'], 'vod_author' => ['author', 's'], 'vod_jumpurl' => ['jump_url', 's'],
            'vod_tpl'          => ['tpl', 's'], 'vod_tpl_play' => ['tpl_play', 's'], 'vod_tpl_down' => ['tpl_down', 's'], 'vod_isend' => ['is_end', 'i'],
            'vod_lock'         => ['is_locked', 'i'], 'vod_level' => ['level', 'i'], 'vod_copyright' => ['copyright', 'i'], 'vod_points' => ['points', 'i'],
            'vod_points_play'  => ['points_play', 'i'], 'vod_points_down' => ['points_down', 'i'], 'vod_duration' => ['duration', 's'],
            'vod_trysee'       => ['try_see', 'i'], 'vod_douban_id' => ['douban_id', 'i'], 'vod_douban_score' => ['douban_score', 'f'],
            'vod_reurl'        => ['reurl', 's'], 'vod_pwd' => ['pwd', 's'], 'vod_pwd_url' => ['pwd_url', 's'], 'vod_pwd_play' => ['pwd_play', 's'],
            'vod_pwd_play_url' => ['pwd_play_url', 's'], 'vod_pwd_down' => ['pwd_down', 's'], 'vod_pwd_down_url' => ['pwd_down_url', 's'],
            'vod_content'      => ['content', 's'],
        ],
        'art' => [
            'type_id'           => ['type_id', 'i'], 'group_id' => ['group_id', 'i'], 'art_name' => ['name', 's'], 'art_sub' => ['sub', 's'],
            'art_en'            => ['en', 's'], 'art_status' => ['status', 'i'], 'art_letter' => ['letter', 's'], 'art_color' => ['color', 's'],
            'art_from'          => ['source_name', 's'], 'art_author' => ['author', 's'], 'art_pic' => ['pic', 's'], 'art_pic_thumb' => ['pic_thumb', 's'],
            'art_pic_slide'     => ['pic_slide', 's'], 'art_blurb' => ['blurb', 's'], 'art_remarks' => ['remarks', 's'], 'art_jumpurl' => ['jump_url', 's'],
            'art_tpl'           => ['tpl', 's'], 'art_level' => ['level', 'i'], 'art_lock' => ['is_locked', 'i'], 'art_points' => ['points', 'i'],
            'art_points_detail' => ['points_detail', 'i'], 'art_pwd' => ['pwd', 's'], 'art_pwd_url' => ['pwd_url', 's'],
        ],
        'manga' => [
            'type_id'         => ['type_id', 'i'], 'group_id' => ['group_id', 'i'], 'manga_name' => ['name', 's'], 'manga_sub' => ['sub', 's'],
            'manga_en'        => ['en', 's'], 'manga_status' => ['status', 'i'], 'manga_letter' => ['letter', 's'], 'manga_color' => ['color', 's'],
            'manga_from'      => ['source_name', 's'], 'manga_author' => ['author', 's'], 'manga_pic' => ['pic', 's'],
            'manga_pic_thumb' => ['pic_thumb', 's'], 'manga_pic_slide' => ['pic_slide', 's'], 'manga_blurb' => ['blurb', 's'],
            'manga_remarks'   => ['remarks', 's'], 'manga_jumpurl' => ['jump_url', 's'], 'manga_tpl' => ['tpl', 's'], 'manga_level' => ['level', 'i'],
            'manga_lock'      => ['is_locked', 'i'], 'manga_points' => ['points', 'i'], 'manga_points_detail' => ['points_detail', 'i'],
            'manga_pwd'       => ['pwd', 's'], 'manga_pwd_url' => ['pwd_url', 's'], 'manga_content' => ['content', 's'], 'manga_serial' => ['serial', 's'],
            'manga_total'     => ['total', 'i'], 'manga_age_rating' => ['age_rating', 'i'], 'manga_orientation' => ['orientation', 'i'],
            'manga_is_vip'    => ['is_vip', 'i'], 'manga_copyright_info' => ['copyright_info', 's'],
        ],
    ];

    /** 需要专门换算的列（标签、截图、人员、播放源、剧情、页、发布时间）。 */
    private const SPECIAL = [
        'vod' => [
            'vod_tag', 'vod_class', 'vod_pic_screenshot', 'vod_actor', 'vod_director', 'vod_writer', 'vod_behind', 'vod_publish_time',
            'vod_play_from', 'vod_play_server', 'vod_play_note', 'vod_play_url',
            'vod_down_from', 'vod_down_server', 'vod_down_note', 'vod_down_url',
            'vod_plot_name', 'vod_plot_detail',
        ],
        'art'   => ['art_tag', 'art_class', 'art_pic_screenshot', 'art_title', 'art_note', 'art_content'],
        'manga' => ['manga_tag', 'manga_class', 'manga_pic_screenshot'],
    ];

    /** 更新时需要从已有详情带过去的拆分数据键。 */
    private const CARRY = [
        'vod'   => ['play_sources', 'down_sources', 'persons', 'plots', 'tags', 'classes', 'i18n'],
        'art'   => ['pages', 'tags', 'classes', 'i18n'],
        'manga' => ['chapter_sources', 'tags', 'classes', 'i18n'],
    ];

    private const ID_COLUMN = ['vod' => 'vod_id', 'art' => 'art_id', 'manga' => 'manga_id'];

    private const NAME_COLUMN = ['vod' => 'vod_name', 'art' => 'art_name', 'manga' => 'manga_name'];

    private const PERSON_ROLES = ['vod_actor' => 'actor', 'vod_director' => 'director', 'vod_writer' => 'writer', 'vod_behind' => 'behind'];

    private function __construct()
    {
    }

    public static function idColumn(string $kind): string
    {
        return self::ID_COLUMN[$kind];
    }

    public static function nameColumn(string $kind): string
    {
        return self::NAME_COLUMN[$kind];
    }

    /**
     * 可导入的 v10 列（不含 id 列）。文件里其它列都是被忽略列。
     *
     * @return list<string>
     */
    public static function importableColumns(string $kind): array
    {
        return array_merge(array_keys(self::SCALARS[$kind]), self::SPECIAL[$kind]);
    }

    /**
     * @return list<string> 更新时要从已有详情带过去的键
     */
    public static function carryKeys(string $kind): array
    {
        return self::CARRY[$kind];
    }

    /**
     * @param array<string, string>     $row            文件行：v10 列名 => 单元格文本（只含可导入列与 id 列，调用方已过滤）
     * @param array<string, mixed>|null $existingDetail 已存在记录的 `detail()`（新增时 null）
     *
     * @return array<string, mixed> 内容 Service 入参
     *
     * @throws BulkRowException
     */
    public static function toPayload(string $kind, array $row, ?array $existingDetail): array
    {
        $payload = [];

        if ($existingDetail !== null) {
            foreach (self::CARRY[$kind] as $key) {
                if (array_key_exists($key, $existingDetail)) {
                    $payload[$key] = $existingDetail[$key];
                }
            }
        }

        // 详情里的剧情带 `nid`，而 Service 入参只认 `name` / `detail`（nid 由 Service 按顺序重新编号）。
        if (isset($payload['plots']) && is_array($payload['plots'])) {
            $payload['plots'] = array_map(
                static fn (array $plot): array => ['name' => (string) ($plot['name'] ?? ''), 'detail' => (string) ($plot['detail'] ?? '')],
                array_values($payload['plots']),
            );
        }

        foreach (self::SCALARS[$kind] as $column => [$key, $type]) {
            if (array_key_exists($column, $row)) {
                $payload[$key] = self::scalar($type, $row[$column]);
            }
        }

        $prefix = $kind;
        foreach (['tag' => 'tags', 'class' => 'classes'] as $suffix => $key) {
            if (array_key_exists($prefix . '_' . $suffix, $row)) {
                $payload[$key] = self::names($row[$prefix . '_' . $suffix]);
            }
        }
        if (array_key_exists($prefix . '_pic_screenshot', $row)) {
            $payload['pic_screenshot'] = PlayListCodec::parseScreenshots($row[$prefix . '_pic_screenshot']);
        }

        match ($kind) {
            'vod'   => self::applyVod($payload, $row, $existingDetail),
            'art'   => self::applyArt($payload, $row, $existingDetail),
            default => null,
        };

        return $payload;
    }

    // ---------------------------------------------------------------------

    /**
     * @param array<string, mixed>      $payload
     * @param array<string, string>     $row
     * @param array<string, mixed>|null $existing
     */
    private static function applyVod(array &$payload, array $row, ?array $existing): void
    {
        $persons = $existing['persons'] ?? ['actor' => [], 'director' => [], 'writer' => [], 'behind' => []];
        $touched = false;
        foreach (self::PERSON_ROLES as $column => $role) {
            if (array_key_exists($column, $row)) {
                $persons[$role] = self::names($row[$column]);
                $touched        = true;
            }
        }
        if ($touched || $existing === null) {
            $payload['persons'] = array_merge(['actor' => [], 'director' => [], 'writer' => [], 'behind' => []], $persons);
        }

        if (array_key_exists('vod_publish_time', $row)) {
            $ts = ctype_digit(trim($row['vod_publish_time'])) ? (int) trim($row['vod_publish_time']) : 0;
            if ($ts > 0) {
                $payload['published_at'] = date('Y-m-d H:i:s', $ts);
            }
        }

        foreach (['play' => 'play_sources', 'down' => 'down_sources'] as $prefix => $key) {
            $columns = ['from', 'server', 'note', 'url'];
            $present = array_filter($columns, static fn (string $c): bool => array_key_exists('vod_' . $prefix . '_' . $c, $row));
            if ($present === []) {
                continue;
            }

            $cell          = static fn (string $c): ?array => array_key_exists('vod_' . $prefix . '_' . $c, $row) ? PlayListCodec::splitGroups($row['vod_' . $prefix . '_' . $c]) : null;
            $payload[$key] = self::sources($cell('from') ?? [], $cell('server'), $cell('note'), $cell('url') ?? [], $existing[$key] ?? []);
        }

        if (array_key_exists('vod_plot_name', $row) || array_key_exists('vod_plot_detail', $row)) {
            $names   = array_key_exists('vod_plot_name', $row) ? PlayListCodec::splitGroups($row['vod_plot_name']) : null;
            $details = array_key_exists('vod_plot_detail', $row) ? PlayListCodec::splitGroups($row['vod_plot_detail']) : null;
            $old     = $existing['plots'] ?? [];
            $count   = max(count($names ?? []), count($details ?? []));
            if ($names === null || $details === null) {
                $count = max($count, count($old));
            }
            $plots = [];
            for ($i = 0; $i < $count; ++$i) {
                $plots[] = [
                    'name'   => $names   !== null ? ($names[$i] ?? '') : (string) ($old[$i]['name'] ?? ''),
                    'detail' => $details !== null ? ($details[$i] ?? '') : (string) ($old[$i]['detail'] ?? ''),
                ];
            }
            $payload['plots'] = $plots;
        }
    }

    /**
     * v10 `$$$` 分组串 → `play_sources` / `down_sources`。`server` / `note` 文件里没有对应列时按来源标识沿用已有值。
     *
     * @param array<int, string>                $flags
     * @param array<int, string>|null           $servers 文件里没有 server 列时为 null（沿用已有值）；有列但全空时是空数组（清空）
     * @param array<int, string>|null           $notes   同上
     * @param array<int, string>                $urls
     * @param array<int, array<string, mixed>>  $existing
     *
     * @return list<array{flag: string, server: string, note: string, urls: list<array{name: string, url: string}>}>
     *
     * @throws BulkRowException
     */
    private static function sources(array $flags, ?array $servers, ?array $notes, array $urls, array $existing): array
    {
        $oldByFlag = [];
        foreach ($existing as $source) {
            $oldByFlag[(string) $source['flag']] = $source;
        }

        $count   = max(count($flags), count($urls));
        $sources = [];
        for ($i = 0; $i < $count; ++$i) {
            $flag   = trim($flags[$i] ?? '');
            $urlOne = $urls[$i] ?? '';
            if ($flag === '' && PlayListCodec::phpEmpty($urlOne)) {
                continue;
            }
            if ($flag === '') {
                throw new BulkRowException('validation_failed', '第 ' . ($i + 1) . ' 组播放 / 下载地址缺少来源标识');
            }

            $episodes = PlayListCodec::parseEpisodes($urlOne)['episodes'];

            $sources[] = [
                'flag'   => $flag,
                'server' => $servers !== null ? trim($servers[$i] ?? '') : (string) ($oldByFlag[$flag]['server'] ?? ''),
                'note'   => $notes   !== null ? trim($notes[$i] ?? '') : (string) ($oldByFlag[$flag]['note'] ?? ''),
                'urls'   => array_map(static fn (array $e): array => ['name' => $e['name'], 'url' => $e['url']], $episodes),
            ];
        }

        return $sources;
    }

    /**
     * @param array<string, mixed>      $payload
     * @param array<string, string>     $row
     * @param array<string, mixed>|null $existing
     */
    private static function applyArt(array &$payload, array $row, ?array $existing): void
    {
        $present = array_filter(['art_title', 'art_note', 'art_content'], static fn (string $c): bool => array_key_exists($c, $row));
        if ($present === []) {
            // 新增文章而文件没有任何页列：Service 要求至少一页，补一页空页（v10 允许正文为空）。
            if ($existing === null) {
                $payload['pages'] = [['title' => '', 'note' => '', 'content' => '']];
            }

            return;
        }

        $old   = $existing['pages'] ?? [];
        $split = static fn (string $column): ?array => array_key_exists($column, $row) ? PlayListCodec::splitGroups($row[$column]) : null;
        $title = $split('art_title');
        $note  = $split('art_note');
        $body  = $split('art_content');

        $count = max(count($title ?? []), count($note ?? []), count($body ?? []));
        if ($title === null || $note === null || $body === null) {
            $count = max($count, count($old));
        }

        $pages = [];
        for ($i = 0; $i < $count; ++$i) {
            $pages[] = [
                'title'   => $title !== null ? ($title[$i] ?? '') : (string) ($old[$i]['title'] ?? ''),
                'note'    => $note  !== null ? ($note[$i] ?? '') : (string) ($old[$i]['note'] ?? ''),
                'content' => $body  !== null ? ($body[$i] ?? '') : (string) ($old[$i]['content'] ?? ''),
            ];
        }
        $payload['pages'] = $pages === [] ? [['title' => '', 'note' => '', 'content' => '']] : $pages;
    }

    private static function scalar(string $type, string $cell): mixed
    {
        return match ($type) {
            'i'     => self::uint($cell),
            'f'     => self::score($cell),
            default => $cell,
        };
    }

    private static function uint(string $cell): mixed
    {
        $cell = trim($cell);
        if ($cell === '') {
            return 0;
        }

        return ctype_digit($cell) && strlen($cell) <= 18 ? (int) $cell : $cell;
    }

    private static function score(string $cell): mixed
    {
        $cell = trim($cell);
        if ($cell === '') {
            return 0.0;
        }

        return is_numeric($cell) ? (float) $cell : $cell;
    }

    /**
     * 英文逗号拆名称，去空去重（保持首次出现的顺序）。
     *
     * @return list<string>
     */
    private static function names(string $cell): array
    {
        $names = [];
        foreach (explode(',', $cell) as $part) {
            $part = trim($part);
            if ($part !== '' && !in_array($part, $names, true)) {
                $names[] = $part;
            }
        }

        return $names;
    }
}
