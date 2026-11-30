<?php

declare(strict_types=1);

namespace app\common\service\plugin\kanjutheme;

use app\common\model\Type;
use app\common\service\ConfigService;
use app\common\service\ThemeAdsService;
use app\common\service\ThemeDisplayConfigService;
use think\facade\Db;

/**
 * kanjutheme 插件配置读取助手：主题 / 控制器只经此读，不直连 Db 配表。
 */
final class KanjuThemeConfig
{
    /**
     * 首页区块未绑定时的名称候选（先后即优先级）。
     * `cn` 按默认语言树的简体字面名匹配顶级/二级；其余四区保留请求语言树的顶级名称匹配。
     * 国产分区的跨语言修复不能改变已有四区的取片行为（PR #1998 第五轮审核）。
     *
     * @var array<string, list<string>>
     */
    public const SECTION_TYPE_NAME_FALLBACKS = [
        'cn'        => ['国产新剧', '国产剧', '连续剧'],
        'movie'     => ['电影'],
        'hot_movie' => ['电影'],
        'kr'        => ['电视剧'],
        'us'        => ['综艺'],
    ];

    public function __construct(
        private readonly ConfigService $config,
        private readonly ThemeDisplayConfigService $themeDisplay,
        private readonly ThemeAdsService $themeAds,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        return $this->config->get('plugin.kanjutheme');
    }


    /**
     * 主题渲染用配置袋：插件字段 + apk / ads（ThemeDisplay ad_slots.icon1）/ hero_suggest 派生。
     * 控制器 / 模板统一走此方法；广告统一用主题「广告设置」，不再读插件 ad_* 键。
     *
     * @return array<string, mixed>
     */
    public function bag(): array
    {
        return $this->all() + [
            // apk 只读主题呈现 site_card（插件不再单独配下载组）
            'apk'          => $this->apkUrls(),
            'ads'          => $this->adSlots(),
            'hero_suggest' => $this->heroSuggestChips(),
        ];
    }

    /**
     * 首页「推荐输入」芯片。配置项 `hero_suggest_chips`：每项「文案」或「文案|搜索词」。
     *
     * @return list<array{label: string, wd: string, accent: bool}>
     */
    public function heroSuggestChips(): array
    {
        $raw = $this->all()['hero_suggest_chips'] ?? null;
        if (!is_array($raw)) {
            $raw = [];
        }
        $out = [];
        foreach ($raw as $line) {
            $line = trim((string) $line);
            if ($line === '') {
                continue;
            }
            $label = $line;
            $wd    = $line;
            $pipe  = strpos($line, '|');
            if ($pipe !== false) {
                $label = trim(substr($line, 0, $pipe));
                $wd    = trim(substr($line, $pipe + 1));
                if ($wd === '') {
                    $wd = $label;
                }
                if ($label === '') {
                    $label = $wd;
                }
            }
            if ($wd === '') {
                continue;
            }
            $out[] = [
                'label'  => $label,
                'wd'     => $wd,
                'accent' => $out === [],
            ];
            if (count($out) >= 8) {
                break;
            }
        }

        return $out;
    }


    /**
     * 应用下载链：只读主题呈现 `site_card`（与 default / 后台「主题配置」同源）。
     *
     * @return array{android: string, ios: string, tv: string}
     */
    public function apkUrls(): array
    {
        $card = $this->themeDisplay->get()['site_card'] ?? [];
        if (!is_array($card)) {
            $card = [];
        }

        $pick = static function (array $keys) use ($card): string {
            foreach ($keys as $k) {
                $c = trim((string) ($card[$k] ?? ''));
                if ($c !== '') {
                    return $c;
                }
            }

            return '';
        };

        return [
            'android' => $pick(['apk_android_url', 'apk_url']),
            'ios'     => $pick(['apk_ios_url']),
            // site_card 默认无 tv 键；保留槽位以免模板/调用方解构失败
            'tv' => $pick(['apk_tv_url', 'apk_tv']),
        ];
    }

    /**
     * 推广宫格：走主题「广告设置」里的 ad_slots.icon1（与 ads_visible / ad_slot_rows 同源）。
     * 插件旧键 ad_image_urls / ad_link_urls 已移除。
     *
     * @return list<array{image: string, link: string}>
     */
    public function adSlots(): array
    {
        if (!$this->themeAds->visible()) {
            return [];
        }
        $out = [];
        foreach ($this->themeAds->slotRows('icon1') as $row) {
            $img = trim((string) ($row['image'] ?? ''));
            if ($img === '') {
                continue;
            }
            $out[] = [
                'image' => $img,
                'link'  => trim((string) ($row['url'] ?? '')),
            ];
        }

        return $out;
    }

    /**
     * @param 'short_drama'|'midnight' $which
     */
    public function resolvedTypeId(string $which): int
    {
        return $this->resolvedTypeIds($which)[0] ?? 0;
    }

    /**
     * 已启用的 vod 分类（配置根校验后经 {@see expandTypeIdsWithChildren} 展开为递归生效集）。
     * 午夜剧场可存逗号分隔的多个 id，旧数据里的单个整数仍然有效。
     *
     * @param 'short_drama'|'midnight' $which
     *
     * @return list<int>
     */
    public function resolvedTypeIds(string $which): array
    {
        $key = $which === 'midnight' ? 'midnight_type_id' : 'short_drama_type_id';
        return $this->expandEnabledTypeIds($this->parseTypeIds($this->all()[$key] ?? 0));
    }

    /**
     * 午夜剧场「伦理」tab 的分类：独立配置为空时沿用 {@see resolvedTypeIds('midnight')}，
     * 这样老站点不配也能用；配了则只影响伦理 tab。
     *
     * @return list<int>
     */
    public function ethicsTypeIds(): array
    {
        $ids = $this->parseTypeIds($this->all()['midnight_eth_type_ids'] ?? '');

        return $ids === [] ? $this->resolvedTypeIds('midnight') : $this->expandEnabledTypeIds($ids);
    }

    /**
     * 伦理 tab 封面适配：auto / poster(2:3) / poster34(3:4) / wide(16:9) / full(不裁切)。
     */
    public function ethicsCover(): string
    {
        $v = (string) ($this->all()['midnight_eth_cover'] ?? 'auto');

        return in_array($v, ['auto', 'poster', 'poster34', 'wide', 'full'], true) ? $v : 'auto';
    }

    /**
     * 配置里的多选分类：兼容旧数据里的单个整数、逗号串与数组。
     *
     * @return list<int>
     */
    private function parseTypeIds(mixed $raw): array
    {
        $ids = [];
        if (is_array($raw)) {
            $parts = $raw;
        } elseif (is_int($raw) || (is_string($raw) && preg_match('/^\d+$/', $raw) === 1)) {
            $parts = [$raw];
        } elseif (is_string($raw) && $raw !== '') {
            $parts = explode(',', $raw);
        } else {
            $parts = [];
        }

        foreach ($parts as $part) {
            $part = trim((string) $part);
            if (preg_match('/^\d+$/', $part) !== 1) {
                continue;
            }
            $one = (int) $part;
            if ($one > 0 && !in_array($one, $ids, true)) {
                $ids[] = $one;
            }
        }

        return $ids;
    }

    /**
     * 只保留 mid=1 且 status=1 的分类，再展开为「配置根 + 递归子孙」（BFS）；配置根仍排在先入序前部。
     *
     * @param list<int> $ids
     *
     * @return list<int>
     */
    private function expandEnabledTypeIds(array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            $row = Type::where('id', $id)->where('mid', 1)->where('status', 1)->find();
            if ($row !== null) {
                $out[] = $id;
            }
        }

        return $this->expandTypeIdsWithChildren($out);
    }

    /**
     * ：前台公开列表须排除的午夜剧场分类 id（配置根与递归子孙，调用方只按 `type_id` 排除，同会员组隐藏口径）。
     * 仅当 `kanjutheme` 插件启用（status=2）且配置解析出非空午夜分类时返回，否则空数组（与未配置一致）。
     * 排除集与选中生效集同为 {@see resolvedTypeIds('midnight')}（递归 BFS），不再只扩一层 `pid IN`。
     * 午夜自身 feed/catalog 仍用 {@see resolvedTypeIds()}。不做实例缓存：本类在容器里共享，长驻的队列 worker 会一直拿旧值。
     *
     * @return list<int>
     */
    public function publicExcludedTypeIds(): array
    {
        if ((int) Db::name('plugin')->where('slug', 'kanjutheme')->where('status', 2)->count() === 0) {
            return [];
        }

        // 伦理区可以单独配分类（midnight_eth_type_ids），这部分同样是 18+ 内容，必须一并从公开列表摘掉。
        return array_values(array_unique(array_merge(
            $this->resolvedTypeIds('midnight'),
            $this->ethicsTypeIds(),
        )));
    }

    /**
     * ：从两级分类树（`TypeService::publicTree()` 形状）里摘掉 {@see publicExcludedTypeIds()} 的根与子，
     * 供 kanju 首页触底流 `data-k-chans` 使用；不靠分类名判断午夜。
     *
     * @param array<int, array<string, mixed>> $categories
     * @param list<int>                        $excludeIds
     *
     * @return list<array<string, mixed>>
     */
    public static function withoutTypeIds(array $categories, array $excludeIds): array
    {
        $excludeSet = array_fill_keys($excludeIds, true);
        $out        = [];
        foreach ($categories as $cat) {
            if (isset($excludeSet[(int) ($cat['id'] ?? 0)])) {
                continue;
            }
            $children = [];
            foreach (is_array($cat['children'] ?? null) ? $cat['children'] : [] as $ch) {
                if (is_array($ch) && !isset($excludeSet[(int) ($ch['id'] ?? 0)])) {
                    $children[] = $ch;
                }
            }
            $cat['children'] = $children;
            $out[]           = $cat;
        }

        return $out;
    }

    /**
     * 首页分区绑定的视频分类。未配置或分类未启用时返回 0，调用方再按名称回落。
     *
     * @param 'movie'|'hot_movie'|'kr'|'us'|'cn' $which
     */
    public function sectionTypeId(string $which): int
    {
        $key = match ($which) {
            'movie'     => 'sec_movie_type_id',
            'hot_movie' => 'sec_hot_movie_type_id',
            'kr'        => 'sec_kr_type_id',
            'us'        => 'sec_us_type_id',
            'cn'        => 'sec_cn_type_id',
        };
        $id = (int) ($this->all()[$key] ?? 0);
        if ($id <= 0) {
            return 0;
        }
        $row = Type::where('id', $id)->where('mid', 1)->where('status', 1)->find();

        return $row === null ? 0 : $id;
    }

    /**
     * 首页五个区块当前配置的分类 id（0=未绑定）。
     *
     * @return array{cn: int, movie: int, hot_movie: int, kr: int, us: int}
     */
    public function configuredSectionTypeIds(): array
    {
        $out = [];
        foreach (['cn', 'movie', 'hot_movie', 'kr', 'us'] as $which) {
            $out[$which] = $this->sectionTypeId($which);
        }

        return $out;
    }

    /**
     * 首页区块分类 id：显式绑定优先，未绑定按 {@see self::SECTION_TYPE_NAME_FALLBACKS} 回落。
     *
     * `$defaultTree` 用于 cn，避免请求语言译名使其失配；cn 同时索引顶级与二级（顶级优先）。
     * `$requestTree` 用于其余四区，保留原有的请求语言顶级名称匹配，不扩大此次修复范围。
     *
     * @param array<int, array<string, mixed>> $defaultTree 默认语言分类树
     * @param array<int, array<string, mixed>> $requestTree 请求语言分类树
     * @param array<string, int>              $configured  显式绑定的分类 id，键同返回值
     *
     * @return array{cn: int, movie: int, hot_movie: int, kr: int, us: int}
     */
    public static function resolveSectionTypeIds(array $defaultTree, array $requestTree, array $configured = []): array
    {
        $rootTidByName = [];
        foreach ($requestTree as $cat) {
            $name = (string) ($cat['name'] ?? '');
            $id   = (int) ($cat['id'] ?? 0);
            if ((int) ($cat['mid'] ?? 0) === 1 && $name !== '' && $id > 0) {
                $rootTidByName[$name] = $id;
            }
        }
        $tidByName = [];
        foreach ($defaultTree as $cat) {
            if ((int) ($cat['mid'] ?? 0) !== 1) {
                continue;
            }
            $name = (string) ($cat['name'] ?? '');
            $id   = (int) ($cat['id'] ?? 0);
            if ($name !== '' && $id > 0) {
                $tidByName[$name] = $id;
            }
            foreach (is_array($cat['children'] ?? null) ? $cat['children'] : [] as $child) {
                if (!is_array($child) || (int) ($child['mid'] ?? 0) !== 1) {
                    continue;
                }
                $childName = (string) ($child['name'] ?? '');
                $childId   = (int) ($child['id'] ?? 0);
                if ($childName !== '' && $childId > 0 && !isset($tidByName[$childName])) {
                    $tidByName[$childName] = $childId;
                }
            }
        }

        $out = [];
        foreach (self::SECTION_TYPE_NAME_FALLBACKS as $which => $names) {
            $id = (int) ($configured[$which] ?? 0);
            if ($id <= 0) {
                $byName = $which === 'cn' ? $tidByName : $rootTidByName;
                foreach ($names as $name) {
                    if (($byName[$name] ?? 0) > 0) {
                        $id = $byName[$name];
                        break;
                    }
                }
            }
            $out[$which] = $id;
        }

        return $out;
    }

    /**
     * 追剧日历物化规则：真源在 plugin.kanjutheme 配置；每次 materialize 重读。
     *
     * `source_type_ids` / `exclude_type_ids` 已含直接与递归子类（选中根则含其下全部子孙）。
     *
     * @return array{
     *     auto_enabled: bool,
     *     source_type_ids: list<int>,
     *     exclude_type_ids: list<int>,
     *     max_per_day: int,
     *     daily_target: int,
     *     pins: list<array{bucket_date: string, vod_id: int, label: string}>,
     *     exclude_vod_ids: list<int>
     * }
     */
    public function watchCalendarRules(): array
    {
        $cfg         = $this->all();
        $rawAuto     = $cfg['cal_auto_enabled'] ?? true;
        $autoEnabled = $rawAuto === true || $rawAuto === 1 || $rawAuto === '1';

        $maxPerDay = (int) ($cfg['cal_max_per_day'] ?? 0);
        if ($maxPerDay < 0) {
            $maxPerDay = 0;
        }
        if ($maxPerDay > 500) {
            $maxPerDay = 500;
        }

        $pinsRaw = $cfg['cal_pins'] ?? [];
        if (!is_array($pinsRaw)) {
            $pinsRaw = [];
        }
        $excludeRaw = $cfg['cal_exclude_vod_ids'] ?? [];
        if (!is_array($excludeRaw)) {
            $excludeRaw = [];
        }

        return [
            'auto_enabled'     => $autoEnabled,
            'source_type_ids'  => $this->expandTypeIdsWithChildren($this->normalizeConfigIdList($cfg['cal_source_type_ids'] ?? [])),
            'exclude_type_ids' => $this->expandTypeIdsWithChildren($this->normalizeConfigIdList($cfg['cal_exclude_type_ids'] ?? [])),
            'max_per_day'      => $maxPerDay,
            'daily_target'     => $maxPerDay === 0 ? 12 : $maxPerDay,
            'pins'             => self::parseCalPins($pinsRaw),
            'exclude_vod_ids'  => self::parseCalExcludeVodIds($excludeRaw),
        ];
    }

    /**
     * 钉日纯函数：`YYYY-MM-DD#vod_id` 或 `YYYY-MM-DD#vod_id#标签`；非法行跳过。
     * 同周同片多行由调用方按 list 顺序后者胜（本函数保留全部合法解析结果，不去重）。
     *
     * @param array<mixed> $raw
     *
     * @return list<array{bucket_date: string, vod_id: int, label: string}>
     */
    public static function parseCalPins(array $raw): array
    {
        $out = [];
        foreach ($raw as $item) {
            if (!is_string($item) && !is_int($item) && !is_float($item)) {
                continue;
            }
            $line = trim((string) $item);
            if ($line === '') {
                continue;
            }
            $parts = explode('#', $line, 3);
            if (count($parts) < 2) {
                continue;
            }
            $date = trim($parts[0]);
            $vod  = trim($parts[1]);
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
                continue;
            }
            $dt = \DateTimeImmutable::createFromFormat('Y-m-d', $date);
            if ($dt === false || $dt->format('Y-m-d') !== $date) {
                continue;
            }
            if (preg_match('/^\d+$/', $vod) !== 1) {
                continue;
            }
            $vodId = (int) $vod;
            if ($vodId <= 0) {
                continue;
            }
            $label = isset($parts[2]) ? trim($parts[2]) : '';
            $out[] = [
                'bucket_date' => $date,
                'vod_id'      => $vodId,
                'label'       => $label,
            ];
        }

        return $out;
    }

    /**
     * 排除 vod_id 纯函数：只收纯数字正整数；非数字跳过。
     *
     * @param array<mixed> $raw
     *
     * @return list<int>
     */
    public static function parseCalExcludeVodIds(array $raw): array
    {
        $out = [];
        foreach ($raw as $item) {
            if (is_int($item)) {
                if ($item > 0 && !in_array($item, $out, true)) {
                    $out[] = $item;
                }
                continue;
            }
            if (!is_string($item) && !is_float($item)) {
                continue;
            }
            $s = trim((string) $item);
            if ($s === '' || preg_match('/^\d+$/', $s) !== 1) {
                continue;
            }
            $id = (int) $s;
            if ($id > 0 && !in_array($id, $out, true)) {
                $out[] = $id;
            }
        }

        return $out;
    }

    /**
     * @param mixed $raw
     *
     * @return list<int>
     */
    private function normalizeConfigIdList(mixed $raw): array
    {
        $ids = [];
        if (is_int($raw) || (is_string($raw) && preg_match('/^\d+$/', $raw) === 1)) {
            $one = (int) $raw;
            if ($one > 0) {
                $ids[] = $one;
            }

            return $ids;
        }
        if (is_string($raw) && $raw !== '') {
            foreach (explode(',', $raw) as $part) {
                $part = trim($part);
                if (preg_match('/^\d+$/', $part) !== 1) {
                    continue;
                }
                $one = (int) $part;
                if ($one > 0 && !in_array($one, $ids, true)) {
                    $ids[] = $one;
                }
            }

            return $ids;
        }
        if (!is_array($raw)) {
            return [];
        }
        foreach ($raw as $item) {
            if (is_int($item) || (is_string($item) && preg_match('/^\d+$/', trim($item)) === 1)) {
                $one = (int) $item;
                if ($one > 0 && !in_array($one, $ids, true)) {
                    $ids[] = $one;
                }
            }
        }

        return $ids;
    }

    /**
     * 追剧频道列纯函数：`显示名#id1,id2`；空 type_ids 的项丢弃（隐藏）；最多 4 列。
     *
     * @param array<mixed> $raw
     *
     * @return list<array{name: string, type_ids: list<int>}>
     */
    public static function parseCalChannels(array $raw): array
    {
        $out = [];
        foreach ($raw as $item) {
            if (!is_string($item) && !is_int($item) && !is_float($item)) {
                continue;
            }
            $line = trim((string) $item);
            if ($line === '' || !str_contains($line, '#')) {
                continue;
            }
            [$name, $idsPart] = array_pad(explode('#', $line, 2), 2, '');
            $name             = trim($name);
            if ($name === '') {
                continue;
            }
            $typeIds = [];
            foreach (explode(',', $idsPart) as $p) {
                $p = trim($p);
                if (preg_match('/^\d+$/', $p) !== 1) {
                    continue;
                }
                $id = (int) $p;
                if ($id > 0 && !in_array($id, $typeIds, true)) {
                    $typeIds[] = $id;
                }
            }
            if ($typeIds === []) {
                continue; // 隐藏
            }
            $out[] = ['name' => mb_substr($name, 0, 40), 'type_ids' => $typeIds];
            if (count($out) >= 4) {
                break;
            }
        }

        return $out;
    }

    /**
     * 解析配置中的追剧频道列；空/非法 → 现网默认四列。
     *
     * @param array<mixed>|null $raw
     *
     * @return list<array{key: string, name: string, match: string, kinds: list<string>, type_ids: list<int>, configured_type_ids: list<int>, more: string}>
     */
    public function resolveCalChannels(?array $raw = null): array
    {
        $cfg = $this->all();
        $raw = $raw ?? ($cfg['cal_channels'] ?? []);
        if (!is_array($raw)) {
            $raw = [];
        }
        $parsed = self::parseCalChannels($raw);
        if ($parsed === []) {
            return self::defaultCalChannels();
        }
        $cols = [];
        foreach ($parsed as $i => $row) {
            $configured = $row['type_ids'];
            $cols[]     = [
                'key'                 => 'c' . $i,
                'name'                => $row['name'],
                'match'               => 'types',
                'kinds'               => [],
                'type_ids'            => $this->expandTypeIdsWithChildren($configured),
                'configured_type_ids' => $configured,
                'more'                => $this->channelMoreUrl($configured),
            ];
        }

        return $cols;
    }

    /**
     * 现网默认四列：剧(series+anime) / 电影 / 综艺 / 热播。
     *
     * @return list<array{key: string, name: string, match: string, kinds: list<string>, type_ids: list<int>, configured_type_ids: list<int>, more: string}>
     */
    public static function defaultCalChannels(): array
    {
        return [
            ['key' => 'series', 'name' => '电视剧', 'match' => 'kinds', 'kinds' => ['series', 'anime'], 'type_ids' => [], 'configured_type_ids' => [], 'more' => '/type/tv.html'],
            ['key' => 'movie', 'name' => '电影', 'match' => 'kinds', 'kinds' => ['movie'], 'type_ids' => [], 'configured_type_ids' => [], 'more' => '/type/movie.html'],
            ['key' => 'variety', 'name' => '综艺', 'match' => 'kinds', 'kinds' => ['variety'], 'type_ids' => [], 'configured_type_ids' => [], 'more' => '/type/variety.html'],
            ['key' => 'hits', 'name' => '热播', 'match' => 'hits', 'kinds' => [], 'type_ids' => [], 'configured_type_ids' => [], 'more' => '/vod'],
        ];
    }

    /**
     * 单分类 → /type/{en}.html；多分类或无 en → /vod 或 /vod?tid=。
     *
     * @param list<int> $configuredTypeIds
     */
    public function channelMoreUrl(array $configuredTypeIds): string
    {
        if (count($configuredTypeIds) !== 1) {
            return '/vod';
        }
        $id = $configuredTypeIds[0];
        $en = trim((string) (Db::name('type')->where('id', $id)->where('mid', 1)->value('en') ?? ''));
        if ($en !== '') {
            return '/type/' . rawurlencode($en) . '.html';
        }

        return '/vod?tid=' . $id;
    }

    /**
     * 选中根则含直接与递归子类（BFS）；空入参返回空。
     *
     * @param list<int> $ids
     *
     * @return list<int>
     */
    public function expandTypeIdsWithChildren(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $seen = [];
        foreach ($ids as $id) {
            if ($id > 0) {
                $seen[$id] = true;
            }
        }
        $frontier = array_keys($seen);
        while ($frontier !== []) {
            /** @var list<int|string> $children */
            $children = Db::name('type')->where('mid', 1)->whereIn('pid', $frontier)->column('id');
            $frontier = [];
            foreach ($children as $cid) {
                $cid = (int) $cid;
                if ($cid <= 0 || isset($seen[$cid])) {
                    continue;
                }
                $seen[$cid] = true;
                $frontier[] = $cid;
            }
        }

        return array_map('intval', array_keys($seen));
    }
}
