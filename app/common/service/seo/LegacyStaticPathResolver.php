<?php

declare(strict_types=1);

namespace app\common\service\seo;

use app\common\service\ConfigService;
use app\common\util\LegacyStaticPath;
use think\facade\Db;

/**
 * v10 静态生成旧地址的同址识别。规则来自 `legacy.static_paths`（迁移步骤 `url_rule_config` 按 v10
 * `view.<页型>=2` 的 `path.<页型>` 写入），按顺序逐条用 {@see LegacyStaticPath::match()} 匹配，第一条命中的决定去向。
 * 排在 `app\web\controller\UrlRuleDispatch` 兜底链里现行 `url_rule` 之后：迁移已把能换算的页型写成现行模板（目录形态），
 * 这里接住其余形态（`index.html` 文件形态、分页、`{md5}`/`{type_*}`/日期占位、`?id-sid-nid` 集数、列表首页等）。
 *
 * 识别后**同址 200**（照 v10：旧地址就是页面本身），结果形状与 {@see LegacyRewriteLinkResolver} 的 `forward` 一致：
 * `['forward' => 处理器, 'args' => [...], 'query' => [...]]`，由 `UrlRuleDispatch::forwardLegacyPage()` 落到 v11 控制器。处理器：
 * `detail`（args: type, id）`episode`（type, id, sid, nid）`art_page` `type` `topic` `actor` `role` `plot_index` `website`
 * `plot` `vod_role` `index` `map` `label`。内容不存在时返回 `null`，兜底链继续往下走（最终 404）。
 *
 * 内容 id：`{id}` 原样；只有 `{en}` 时按该表 `en` 列查；只有 `{md5}` 时按 `MD5(id)` 查（v10 `md5($info['<x>_id'])`）。`{id}` 与
 * `{md5}` 同时出现时要求一致，不一致视为不存在。分类页的 `{id}`/`{en}`/`{md5}` 指分类本身。
 */
final class LegacyStaticPathResolver
{
    /** 详情类页型键 => [表, v11 页型]。 */
    private const DETAIL = [
        'vod_detail'     => ['vod', 'vod'],
        'art_detail'     => ['art', 'art'],
        'manga_detail'   => ['manga', 'manga'],
        'actor_detail'   => ['actor', 'actor'],
        'role_detail'    => ['role', 'role'],
        'topic_detail'   => ['topic', 'topic'],
        'website_detail' => ['website', 'website'],
        'plot_detail'    => ['vod', 'plot'],
        'vod_plot'       => ['vod', 'plot'],
        'vod_role'       => ['vod', 'vod_role'],
    ];

    /** 播放类页型键 => [表, v11 页型]。 */
    private const EPISODE = [
        'vod_play'   => ['vod', 'play'],
        'vod_down'   => ['vod', 'down'],
        'manga_play' => ['manga', 'manga_chapter'],
    ];

    /** 列表首页页型键 => 处理器。 */
    private const LIST = [
        'topic_index'   => 'topic',
        'actor_index'   => 'actor',
        'role_index'    => 'role',
        'plot_index'    => 'plot_index',
        'website_index' => 'website',
    ];

    /** 有 `en` 列的表（v11 `role` 没有，v10 `role_detail` 的 `{en}` 取的是演员的 en，识别不了）。 */
    private const EN_TABLES = ['vod', 'art', 'manga', 'actor', 'topic', 'website'];

    public function __construct(private readonly ConfigService $configService)
    {
    }

    /**
     * @param string $path  `Route::miss()` 传来的 `$request->pathinfo()`（无前导 `/`，后缀原样保留）
     * @param string $query 原始查询串
     *
     * @return array{forward: string, args: array<string, int|string>, query: array<string, string>}|null
     */
    public function resolve(string $path, string $query = ''): ?array
    {
        $legacy = $this->configService->get('legacy');
        $lines  = (array) ($legacy['static_paths'] ?? []);
        if ($lines === [] || strlen($path) > LegacyStaticPath::MAX_PATH) {
            return null;
        }
        $sp     = (string) ($legacy['static_page_sp'] ?? '_');
        $suffix = (string) ($legacy['static_suffix'] ?? 'html');

        foreach ($lines as $line) {
            $entry = is_string($line) ? LegacyStaticPath::parseEntry($line) : null;
            if ($entry === null) {
                continue;
            }
            $hit = LegacyStaticPath::match($entry, $path, $sp, $suffix, $query);
            if ($hit !== null) {
                return $this->dispatch($entry['key'], $hit);
            }
        }

        return null;
    }

    /**
     * @param array{vars: array<string, string>, page: ?int, sid: ?int, nid: ?int} $hit
     *
     * @return array{forward: string, args: array<string, int|string>, query: array<string, string>}|null
     */
    private function dispatch(string $key, array $hit): ?array
    {
        $vars  = $hit['vars'];
        $page  = $hit['page'] !== null && $hit['page'] >= 2 ? $hit['page'] : null;
        $query = $page === null ? [] : ['page' => (string) $page];

        if (isset(self::DETAIL[$key])) {
            [$table, $type] = self::DETAIL[$key];
            $id             = $this->rowId($table, $vars);
            if ($id === null) {
                return null;
            }

            return match ($type) {
                'plot'     => ['forward' => 'plot', 'args' => ['id' => $id], 'query' => $query],
                'vod_role' => ['forward' => 'vod_role', 'args' => ['id' => $id], 'query' => []],
                default    => $type === 'art' && $page !== null
                    ? ['forward' => 'art_page', 'args' => ['id' => $id, 'page' => $page], 'query' => []]
                    : ['forward' => 'detail', 'args' => ['type' => $type, 'id' => $id], 'query' => []],
            };
        }

        if (isset(self::EPISODE[$key])) {
            [$table, $type] = self::EPISODE[$key];
            $id             = $this->rowId($table, $vars);
            if ($id === null || $hit['sid'] === null || $hit['nid'] === null) {
                return null;
            }

            return ['forward' => 'episode', 'args' => ['type' => $type, 'id' => $id, 'sid' => $hit['sid'], 'nid' => $hit['nid']], 'query' => []];
        }

        if (LegacyStaticPath::KEYS[$key] === 'type') {
            $typeId = $this->rowId('type', $vars);
            $en     = $typeId === null ? null : Db::name('type')->where('id', $typeId)->where('status', 1)->value('en');

            return is_string($en) && $en !== '' ? ['forward' => 'type', 'args' => ['en' => $en], 'query' => $query] : null;
        }

        if (isset(self::LIST[$key])) {
            return ['forward' => self::LIST[$key], 'args' => [], 'query' => $query];
        }

        return match ($key) {
            'index' => ['forward' => 'index', 'args' => [], 'query' => []],
            'map'   => ['forward' => 'map', 'args' => [], 'query' => []],
            'label' => isset($vars['file']) ? ['forward' => $vars['file'] === 'rank' ? 'label_rank' : 'label', 'args' => ['file' => $vars['file']], 'query' => []] : null,
            default => null,
        };
    }

    /**
     * @param array<string, string> $vars
     */
    private function rowId(string $table, array $vars): ?int
    {
        if (isset($vars['id'])) {
            if (!ctype_digit($vars['id']) || (strlen($vars['id']) > 1 && $vars['id'][0] === '0')) {
                return null;
            }
            $id = (int) $vars['id'];

            return !isset($vars['md5']) || $vars['md5'] === md5((string) $id) ? $id : null;
        }
        if (isset($vars['en']) && in_array($table, self::EN_TABLES, true)) {
            $id = Db::name($table)->where('en', $vars['en'])->order('id', 'asc')->value('id');

            return $id === null ? null : (int) $id;
        }
        if (isset($vars['en']) && $table === 'type') {
            $id = Db::name('type')->where('en', $vars['en'])->value('id');

            return $id === null ? null : (int) $id;
        }
        if (isset($vars['md5'])) {
            $id = Db::name($table)->whereRaw('MD5(`id`) = ?', [$vars['md5']])->value('id');

            return $id === null ? null : (int) $id;
        }

        return null;
    }
}
