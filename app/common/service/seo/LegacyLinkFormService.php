<?php

declare(strict_types=1);

namespace app\common\service\seo;

use app\common\service\ConfigService;
use app\common\service\UrlRuleService;
use app\common\util\LegacyRewriteRoute;
use app\common\util\LegacyStaticPath;

/**
 * v10 兼容模板的地址函数（`V10UrlBuilder`：`mac_url()`、`mac_url_type()`、分页 `PAGELINK`）按站点在 v10 里的地址形态生成链接
 * ：
 * - {@see staticLink()}：页型开了静态（`legacy.static_paths`）时按静态路径生成；
 * - {@see routeLink()}：伪静态开关（`legacy.rewrite_route_status`）打开、有目标相同且必填变量都给得出的规则时按规则反向生成；
 * - 都不满足返回 `null`，调用方保持 v11 地址。
 *
 * 详情、播放、分类页的 v11 地址本来就走 `url_rule`（迁移/开关已按 v10 形态派生模板），这里补的是 `url_rule` 管不到的部分：`{md5}`
 * 等换算不成模板的静态路径、分页、列表首页、筛选与搜索等。
 */
final class LegacyLinkFormService
{
    /** v10「控制器/动作」 => 静态页型键。 */
    private const STATIC_MODELS = [
        'vod/detail'    => 'vod_detail', 'art/detail' => 'art_detail', 'manga/detail' => 'manga_detail', 'actor/detail' => 'actor_detail',
        'role/detail'   => 'role_detail', 'topic/detail' => 'topic_detail', 'website/detail' => 'website_detail',
        'vod/play'      => 'vod_play', 'vod/down' => 'vod_down', 'manga/play' => 'manga_play',
        'vod/role'      => 'vod_role', 'vod/plot' => 'vod_plot', 'plot/detail' => 'plot_detail',
        'vod/type'      => 'vod_type', 'art/type' => 'art_type', 'actor/type' => 'actor_type', 'website/type' => 'website_type',
        'topic/index'   => 'topic_index', 'actor/index' => 'actor_index', 'role/index' => 'role_index', 'plot/index' => 'plot_index',
        'website/index' => 'website_index', 'index/index' => 'index', 'map/index' => 'map',
    ];

    /** 静态页型键 => v10 行的字段前缀（`<前缀>_id`、`<前缀>_en`、`<前缀>_time`）。 */
    private const ROW_KIND = [
        'vod_detail'   => 'vod', 'art_detail' => 'art', 'manga_detail' => 'manga', 'actor_detail' => 'actor', 'role_detail' => 'role',
        'topic_detail' => 'topic', 'website_detail' => 'website', 'vod_play' => 'vod', 'vod_down' => 'vod', 'manga_play' => 'manga',
        'vod_role'     => 'vod', 'vod_plot' => 'vod', 'plot_detail' => 'vod',
        'vod_type'     => 'type', 'art_type' => 'type', 'actor_type' => 'type', 'website_type' => 'type',
    ];

    public function __construct(
        private readonly ConfigService $configService,
        private readonly UrlRuleService $urlRuleService,
    ) {
    }

    /**
     * 该页型开了静态时的 v10 静态地址；没开、或取不到内容 id 时 `null`。
     *
     * @param array<string, string> $param v10 参数（已去空值；`page` 可为 `PAGELINK`）
     * @param array<string, mixed>  $info  v10 形状的行（详情、分类页需要）
     */
    public function staticLink(string $model, array $param, array $info = []): ?string
    {
        $key = str_starts_with($model, 'label/') ? 'label' : (self::STATIC_MODELS[$model] ?? null);
        if ($key === null) {
            return null;
        }
        $legacy = $this->configService->get('legacy');
        $entry  = null;
        foreach ((array) ($legacy['static_paths'] ?? []) as $line) {
            $parsed = is_string($line) ? LegacyStaticPath::parseEntry($line) : null;
            if ($parsed !== null && $parsed['key'] === $key) {
                $entry = $parsed;

                break;
            }
        }
        if ($entry === null) {
            return null;
        }

        $values = [];
        if ($key === 'label') {
            $values['file'] = substr($model, 6);
        } elseif (isset(self::ROW_KIND[$key])) {
            $values = self::rowValues(self::ROW_KIND[$key], $info);
            if ($values === null) {
                return null;
            }
        }

        return LegacyStaticPath::build(
            $entry,
            $values,
            (string) ($legacy['static_page_sp'] ?? '_'),
            (string) ($legacy['static_suffix'] ?? 'html'),
            (string) ($param['page'] ?? ''),
            max(1, (int) ($param['sid'] ?? 1)),
            max(1, (int) ($param['nid'] ?? 1)),
        );
    }

    /**
     * 伪静态规则形态：开关打开时，第一条目标为 `$model`、必填变量都在 `$vars` 里的规则反向生成；否则 `null`。`$vars` 是 v10 变量
     * （`id` 已按 id_mode 呈现），`page` 缺省按 v10 `mac_url()` 补空串（第 1 页）。
     *
     * @param array<string, string> $vars
     */
    public function routeLink(string $model, array $vars): ?string
    {
        $legacy = $this->configService->get('legacy');
        if (!(bool) ($legacy['rewrite_route_status'] ?? false)) {
            return null;
        }
        $vars += ['page' => ''];
        foreach ((array) ($legacy['rewrite_routes'] ?? []) as $line) {
            $route = is_string($line) ? LegacyRewriteRoute::parse($line) : null;
            if ($route === null || $route['target'] !== $model) {
                continue;
            }
            $url = LegacyRewriteRoute::build($route, $vars, (bool) ($legacy['rewrite_suffix_hide'] ?? false));
            if ($url !== null) {
                return $url;
            }
        }

        return null;
    }

    /**
     * 分类在 v10 地址里的 id 取值（`rewrite.type_id`：0 数字、1 `type_en`、2 编码，v11 `url_rule.type_id_mode`）。
     *
     * @param array<string, mixed> $typeRow v10 形状分类行
     */
    public function typeIdValue(array $typeRow): string
    {
        $id = (int) ($typeRow['type_id'] ?? 0);

        return $id < 1 ? '' : $this->urlRuleService->resolveAlias('type', $id, (string) ($typeRow['type_en'] ?? ''));
    }

    /**
     * @param array<string, mixed> $info
     *
     * @return array<string, int|string>|null
     */
    private static function rowValues(string $kind, array $info): ?array
    {
        $id = (int) ($info[$kind . '_id'] ?? 0);
        if ($id < 1) {
            return null;
        }
        $type   = is_array($info['type'] ?? null) ? $info['type'] : [];
        $parent = is_array($info['type_1'] ?? null) ? $info['type_1'] : [];
        $values = [
            'id'       => $id,
            'en'       => (string) ($info[$kind . '_en'] ?? ''),
            'md5'      => md5((string) $id),
            'type_id'  => $kind === 'type' ? $id : (int) ($info['type_id'] ?? 0),
            'type_en'  => $kind === 'type' ? (string) ($info['type_en'] ?? '') : (string) ($type['type_en'] ?? ''),
            'type_pid' => (string) ($parent['type_id'] ?? ''),
            'type_pen' => (string) ($parent['type_en'] ?? ''),
        ];
        $time = $info[$kind . '_time'] ?? null;
        $ts   = is_numeric($time) ? (int) $time : (is_string($time) ? strtotime($time) : false);
        if (is_int($ts) && $ts > 0) {
            $values += ['year' => date('Y', $ts), 'month' => date('m', $ts), 'day' => date('d', $ts)];
        }

        return $values;
    }
}
