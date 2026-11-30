<?php

declare(strict_types=1);

namespace app\common\service\legacyapi;

use app\common\service\ConfigService;
use app\common\service\PlayerSourceOrder;
use think\facade\Db;

/**
 * v10 `application/common.php::mac_play_list()`/`mac_play_list_one()`/
 * `mac_manga_list()` 的 v11 落点（阶段 19L「v10 旧入口兼容」计划批次五）。
 *
 * `mac_play_list()` 的输入是 v10 主表四列 `$$$` 串 + `vodplayer`/`voddowner`/
 * `vodserver` 三份配置文件；v11 对应 `vod_play_source`/`vod_play_url`（或
 * `down` 两表）+ `player`/`downloader`/`play_server` 三张表。输出形状逐键
 * 照抄：以 `sid`（1 起）为键的分组，每组 `sid/player_info/server_info/from/
 * url/server/note/url_count/urls`，`urls` 以 `nid`（1 起）为键，每集
 * `name/url/from/nid`。
 *
 * 照抄的两条筛选/排序规则：
 * - **播放器（下载器）未启用或未登记的分组整组丢弃**（v10 `$player_info
 *   ['status'] == '1'` 才收录——未登记时 `$player_info` 是 `null`，同样被
 *   丢弃）。
 * - `legacy.player_sort` 开启时（v10 `MAC_PLAYER_SORT=='1'`，前台/API 入口
 *   生效）按播放器排序值重排后以原 `sid` 重新作键。v10 是按 `sort` 降序
 *   （越大越靠前），v11 `player.sort` 是"越小越靠前"（迁移 CLI 已做降序→
 *   升序换算），因此这里按 v11 `sort` 升序排，二者排出的先后一致（排序由
 *   `PlayerSourceOrder` 与原生详情共用）。
 * - **`player_info.sort`/`server_info.sort` 输出回到 v10 方向**：旧客户端
 *   （含 v10 默认模板脚本 `vod-play-ajax-render.js` 的 `sr()`）按这个数值降序给线路排序，
 *   所以输出 `同表全部行的最大 sort - 本行 sort`（字符串整数，越大越靠前；相对次序与并列
 *   保持，表里只有一行时为 0）。绝对值不要求与 v10 原值相同——v11 表里没有降序列、迁移时
 *   的基准 `max` 没保留（类别 1：表里物理上没有该值）。
 *
 * `player_info`/`server_info` 是 v10 配置文件条目形状（全部字符串值）：
 * `status/from/show/des/target/ps/parse/sort/tip/id`（播放器）、
 * `status/from/show/des/ps/parse/sort/tip/id`（下载器）、
 * `status/from/show/des/sort/tip/id`（服务器），由 v11 表行反向换算
 * （正向换算见 `app\common\service\v10\PlayerPayloadConverter` 等）。下载器 `ps/parse/tip`、
 * 服务器 `tip` 取 `options`。
 *
 * 按语言覆盖：
 * 传入非默认语言时，`player_info` 的 `show/des/tip`、`server_info` 的 `show/tip` 用
 * `options.i18n[lang]` 里非空的译文覆盖。v10 兼容 API 不传语言（v10 API 不设当前语言，恒为默认语言）。
 */
final class LegacyPlayList
{
    public function __construct(private readonly ConfigService $configService)
    {
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function vod(int $vodId, string $flag, ?string $lang = null): array
    {
        $overlayLang = ($lang !== null && $lang !== '' && $lang !== (string) $this->configService->get('lang')['default']) ? $lang : null;

        [$sourceTable, $urlTable, $playerTable] = $flag === 'play'
            ? ['vod_play_source', 'vod_play_url', 'player']
            : ['vod_down_source', 'vod_down_url', 'downloader'];

        $sources = Db::name($sourceTable)->where('vod_id', $vodId)->order('sid', 'asc')->select()->toArray();
        if ($sources === []) {
            return [];
        }

        $urls             = Db::name($urlTable)->whereIn('source_id', array_column($sources, 'id'))->order('sid', 'asc')->order('nid', 'asc')->select()->toArray();
        $episodesBySource = [];
        foreach ($urls as $url) {
            $episodesBySource[(int) $url['source_id']][] = $url;
        }

        $players   = $this->configRows($playerTable);
        $servers   = $this->configRows('play_server');
        $playerMax = self::maxSort($players);
        $serverMax = self::maxSort($servers);

        $list = [];
        $sort = [];
        foreach (array_values($sources) as $k => $source) {
            $from   = (string) $source['flag'];
            $player = $players[$from] ?? null;
            if ($player === null || (int) $player['status'] !== 1) {
                continue;
            }

            $server   = (string) ($source['server'] ?? '');
            $episodes = [];
            foreach ($episodesBySource[(int) $source['id']] ?? [] as $i => $ep) {
                $nid            = $i + 1;
                $episodes[$nid] = ['name' => (string) $ep['name'], 'url' => (string) $ep['url'], 'from' => $from, 'nid' => $nid];
            }

            $sid        = $k + 1;
            $sort[$sid] = (int) $player['sort'];
            $list[$sid] = [
                'sid'         => $sid,
                'player_info' => self::overlay(
                    $flag === 'play' ? self::playerInfo($player, $playerMax) : self::downerInfo($player, $playerMax),
                    $player,
                    ['show' => 'show_name', 'des' => 'description', 'tip' => 'tip'],
                    $overlayLang,
                ),
                'server_info' => isset($servers[$server]) ? self::overlay(self::serverInfo($servers[$server], $serverMax), $servers[$server], ['show' => 'name', 'tip' => 'tip'], $overlayLang) : null,
                'from'        => $from,
                'url'         => implode('#', array_map(static fn (array $e): string => $e['name'] . '$' . $e['url'], $episodes)),
                'server'      => $server,
                'note'        => (string) ($source['note'] ?? ''),
                'url_count'   => count($episodes),
                'urls'        => $episodes,
            ];
        }

        if ((bool) $this->configService->get('legacy')['player_sort'] && count($list) > 1) {
            $ordered = [];
            foreach (PlayerSourceOrder::orderedSids($sort) as $sid) {
                $ordered[$sid] = $list[$sid];
            }
            $list = $ordered;
        }

        return $list;
    }

    /**
     * v10 `mac_manga_list()`：同 `mac_play_list()` 的分组形状，但没有
     * `player_info`/`server_info`，也不按播放器筛选/排序。v10 `Manga::
     * infoData()` 传入的第三、四个参数 `manga_play_server`/`manga_play_note`
     * 在 `mac_manga` 表里并不存在（读未定义下标得 `null`，v10 `common.php`
     * 把 `error_reporting` 压到 `E_ERROR|E_PARSE`，不抛），因此每组
     * `server` 恒为 `(string) null` = 空串、`note` 恒为 `null`，照抄。
     *
     * @return array<int, array<string, mixed>>
     */
    public static function manga(string $chapterFrom, string $chapterUrl): array
    {
        $froms = $chapterFrom === '' ? [] : explode('$$$', $chapterFrom);
        $urls  = $chapterUrl  === '' ? [] : explode('$$$', $chapterUrl);

        $list = [];
        foreach ($froms as $k => $from) {
            $episodes     = self::episodes($urls[$k] ?? '', $from);
            $list[$k + 1] = [
                'sid'       => $k + 1,
                'from'      => $from,
                'url'       => $urls[$k] ?? null,
                'server'    => '',
                'note'      => null,
                'url_count' => count($episodes),
                'urls'      => $episodes,
            ];
        }

        return $list;
    }

    /**
     * v10 `mac_play_list_one()`。
     *
     * @return array<int, array{name: string, url: string, from: string, nid: int}>
     */
    public static function episodes(string $urlOne, string $fromOne): array
    {
        $list = [];
        foreach (explode('#', $urlOne) as $key => $val) {
            if ($val === '' || $val === '0') {
                continue;
            }

            $parts = explode('$', $val);
            $title = $parts[0];
            $url   = $parts[1] ?? '';
            $from  = $parts[2] ?? '';

            $nid        = $key + 1;
            $list[$nid] = [
                'name' => ($url === '' || $url === '0') ? '第' . $nid . '集' : $title,
                'url'  => ($url === '' || $url === '0') ? $title : $url,
                'from' => ($from === '' || $from === '0') ? $fromOne : $from,
                'nid'  => $nid,
            ];
        }

        return $list;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function configRows(string $table): array
    {
        $rows = Db::name($table)->select()->toArray();

        $map = [];
        foreach ($rows as $row) {
            $map[(string) $row['code']] = $row;
        }

        return $map;
    }

    /**
     * 前台播放页给 MacPlayer 内核（`public/static/js/player.js`，与 v10 同一文件）的
     * `MacPlayerConfig`，形状照 v10 `static/js/playerconfig.js`：`play` 组参数
     * （v10 `System::configplay()` 原样存表单字符串，这里把 v11 的 int/bool 换回字符串）
     * 加 `player_list`/`downer_list`/`server_list`（v10 `Base::_cache_clear()`
     * `application/admin/controller/Base.php:127-156`，三份字典全部条目，不按状态过滤）。
     *
     * 内核按 `player_list[from].ps` 决定是否走解析接口（`ps=1` 时加载
     * `/static/player/parse.js`，解析地址取 `player_list[from].parse`，为空取 `parse`）。
     * 没有这份配置时播放页垫片会把每个播放器都当成 `ps=0`。
     *
     * @return array<string, mixed>
     */
    public function macPlayerConfig(): array
    {
        $config = [];
        foreach ($this->configService->get('play') as $key => $value) {
            $config[$key] = is_bool($value) ? ($value ? '1' : '0') : (string) $value;
        }

        $players = [];
        foreach ($this->configRows('player') as $code => $row) {
            $players[$code] = [
                'show'  => (string) $row['show_name'],
                'des'   => self::description($row),
                'ps'    => (string) (int) $row['is_parse'],
                'parse' => (string) $row['parse_url'],
            ];
        }
        $downers = [];
        foreach ($this->configRows('downloader') as $code => $row) {
            $options        = self::options($row);
            $downers[$code] = ['show' => (string) $row['show_name'], 'des' => self::description($row), 'ps' => (string) (int) ($options['is_parse'] ?? 0), 'parse' => (string) ($options['parse_url'] ?? '')];
        }
        $servers = [];
        foreach ($this->configRows('play_server') as $code => $row) {
            $servers[$code] = ['show' => (string) $row['name'], 'des' => self::description($row)];
        }

        // 空字典按 JSON 对象输出：内核按键取值，`{}` 与 v10 `json_encode([])` 的 `[]` 效果相同。
        return $config + [
            'player_list' => $players === [] ? new \stdClass() : $players,
            'downer_list' => $downers === [] ? new \stdClass() : $downers,
            'server_list' => $servers === [] ? new \stdClass() : $servers,
        ];
    }

    /**
     * 同表全部行（含未启用的）的最大 `sort`，用来把 v11 升序值换回 v10 的降序方向。
     *
     * @param array<string, array<string, mixed>> $rows `configRows()` 的结果
     */
    private static function maxSort(array $rows): int
    {
        $max = 0;
        foreach ($rows as $row) {
            $max = max($max, (int) $row['sort']);
        }

        return $max;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, string>
     */
    private static function playerInfo(array $row, int $maxSort): array
    {
        return [
            'status' => (string) (int) $row['status'],
            'from'   => (string) $row['code'],
            'show'   => (string) $row['show_name'],
            'des'    => self::description($row),
            'target' => (int) $row['target'] === 1 ? '_blank' : '_self',
            'ps'     => (string) (int) $row['is_parse'],
            'parse'  => (string) $row['parse_url'],
            'sort'   => (string) ($maxSort - (int) $row['sort']),
            'tip'    => (string) $row['tip'],
            'id'     => (string) $row['code'],
        ];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, string>
     */
    private static function downerInfo(array $row, int $maxSort): array
    {
        $options = self::options($row);

        return [
            'status' => (string) (int) $row['status'],
            'from'   => (string) $row['code'],
            'show'   => (string) $row['show_name'],
            'des'    => self::description($row),
            'ps'     => (string) (int) ($options['is_parse'] ?? 0),
            'parse'  => (string) ($options['parse_url'] ?? ''),
            'sort'   => (string) ($maxSort - (int) $row['sort']),
            'tip'    => (string) ($options['tip'] ?? ''),
            'id'     => (string) $row['code'],
        ];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, string>
     */
    private static function serverInfo(array $row, int $maxSort): array
    {
        return [
            'status' => (string) (int) $row['status'],
            'from'   => (string) $row['code'],
            'show'   => (string) $row['name'],
            'des'    => self::description($row),
            'sort'   => (string) ($maxSort - (int) $row['sort']),
            'tip'    => (string) (self::options($row)['tip'] ?? ''),
            'id'     => (string) $row['code'],
        ];
    }

    /**
     * v10 `mac_config_lang_overlay()`：`$lang` 为 null（默认语言或未给）时原样返回；否则对 `$fields`
     * （v10 键 => `options.i18n[lang]` 子键）逐个用非空译文覆盖。
     *
     * @param array<string, string> $info
     * @param array<string, mixed>  $row
     * @param array<string, string> $fields
     *
     * @return array<string, string>
     */
    private static function overlay(array $info, array $row, array $fields, ?string $lang): array
    {
        if ($lang === null) {
            return $info;
        }

        $i18n  = self::options($row)['i18n'] ?? null;
        $entry = is_array($i18n) && is_array($i18n[$lang] ?? null) ? $i18n[$lang] : [];
        foreach ($fields as $v10Key => $i18nKey) {
            if (is_string($entry[$i18nKey] ?? null) && $entry[$i18nKey] !== '') {
                $info[$v10Key] = $entry[$i18nKey];
            }
        }

        return $info;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function options(array $row): array
    {
        $options = is_string($row['options'] ?? null) ? json_decode((string) $row['options'], true) : null;

        return is_array($options) ? $options : [];
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function description(array $row): string
    {
        return (string) (self::options($row)['description'] ?? '');
    }
}
