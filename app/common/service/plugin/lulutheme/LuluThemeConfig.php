<?php

declare(strict_types=1);

namespace app\common\service\plugin\lulutheme;

use app\common\model\Type;
use app\common\service\ConfigService;

/**
 * lulutheme 插件配置读取助手：主题 / 控制器只经此读，不直连 Db 配表。
 */
final class LuluThemeConfig
{
    /** 首页下方分类轨配置键：多选 type_id，逗号分隔；空串则整块不渲染。 */
    public const FEED_TYPE_IDS_KEY = 'feed_type_ids';

    /**
     * 轮播下 catalog 三行：只读配套多选 type_id（逗号分隔）。留空则该行不显示，无写死回落。
     *
     * @var array<string, array{key: string, label: string}>
     */
    public const CATALOG_FIELDS = [
        'category' => ['key' => 'catalog_type_ids',          'label' => '分类'],
        'hot'      => ['key' => 'catalog_hot_type_ids',      'label' => '热门'],
        'featured' => ['key' => 'catalog_featured_type_ids', 'label' => '精选'],
    ];

    public function __construct(
        private readonly ConfigService $config,
    ) {
    }

    /**
     * 首页广告槽 → 配套配置 media_rows 键。
     *
     * @var array<string, string>
     */
    public const HOME_AD_FIELDS = [
        'grid_h'     => 'ad_home_grid_h',
        'carousel'   => 'ad_home_carousel',
        'vip_grid'   => 'ad_home_vip_grid',
        'cat_banner' => 'ad_home_cat_banner',
        'floating'   => 'ad_home_floating',
    ];

    /**
     * 分类页广告槽 → 配套配置 media_rows 键（与首页槽同类解析，互不串用）。
     *
     * @var array<string, string>
     */
    public const TYPE_AD_FIELDS = [
        'carousel' => 'ad_type_carousel',
        'insert'   => 'ad_type_insert',
    ];

    /**
     * 剧集专页广告槽 → 配套配置 media_rows 键（与首页/分类槽同类形状，互不串用）。
     *
     * @var array<string, string>
     */
    public const SERIES_AD_FIELDS = [
        'icons' => 'ad_series_icons',
        'list'  => 'ad_series_list',
    ];

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        return $this->config->get('plugin.lulutheme');
    }

    /**
     * 各首页广告槽已配置的素材（不含 ad_slots / demo 回落），供模板注入。
     *
     * @return array<string, list<array{image: string, image_mobile: string, url: string, text: string, note: string}>>
     */
    public function homeAdsBag(): array
    {
        $out = [];
        foreach (array_keys(self::HOME_AD_FIELDS) as $slot) {
            $out[$slot] = $this->homeAdRows($slot);
        }

        return $out;
    }

    /**
     * 读取某一首页槽的配套配置行，已滤空图；形状对齐 ad_slot_rows。
     *
     * @return list<array{image: string, image_mobile: string, url: string, text: string, note: string}>
     */
    public function homeAdRows(string $slot): array
    {
        $key = self::HOME_AD_FIELDS[$slot] ?? '';
        if ($key === '') {
            return [];
        }

        return $this->companionMediaRows($key);
    }

    /**
     * 各分类页广告槽已配置的素材（不含 ad_slots / demo 回落），供模板注入。
     *
     * @return array<string, list<array{image: string, image_mobile: string, url: string, text: string, note: string}>>
     */
    public function typeAdsBag(): array
    {
        $out = [];
        foreach (array_keys(self::TYPE_AD_FIELDS) as $slot) {
            $out[$slot] = $this->typeAdRows($slot);
        }

        return $out;
    }

    /**
     * 读取某一分类页槽的配套配置行，已滤空图；形状对齐 ad_slot_rows / homeAdRows。
     *
     * @return list<array{image: string, image_mobile: string, url: string, text: string, note: string}>
     */
    public function typeAdRows(string $slot): array
    {
        $key = self::TYPE_AD_FIELDS[$slot] ?? '';
        if ($key === '') {
            return [];
        }

        return $this->companionMediaRows($key);
    }

    /**
     * 各剧集页广告槽已配置的素材（不含 ad_slots / demo 回落），供模板注入。
     * 条目须同时有配图和跳转链接，缺任一则丢弃。
     *
     * @return array<string, list<array{image: string, image_mobile: string, url: string, text: string, note: string}>>
     */
    public function seriesAdsBag(): array
    {
        $out = [];
        foreach (array_keys(self::SERIES_AD_FIELDS) as $slot) {
            $out[$slot] = $this->seriesAdRows($slot);
        }

        return $out;
    }

    /**
     * 读取某一剧集页槽的配套配置行：必须有图+链接，不回落全站广告位、不补演示。
     *
     * @return list<array{image: string, image_mobile: string, url: string, text: string, note: string}>
     */
    public function seriesAdRows(string $slot): array
    {
        $key = self::SERIES_AD_FIELDS[$slot] ?? '';
        if ($key === '') {
            return [];
        }

        return $this->companionMediaRowsRequireLink($key);
    }

    /**
     * 解析配套 media_rows：只保留有图的行，不回落全站广告位、不补演示。
     *
     * @return list<array{image: string, image_mobile: string, url: string, text: string, note: string}>
     */
    private function companionMediaRows(string $key): array
    {
        $raw = $this->all()[$key] ?? [];
        if (!is_array($raw)) {
            return [];
        }
        $rows = [];
        foreach ($raw as $row) {
            if (!is_array($row)) {
                continue;
            }
            $image = trim((string) ($row['image'] ?? ''));
            $link  = trim((string) ($row['link'] ?? ''));
            if ($image === '') {
                continue;
            }
            $rows[] = [
                'image'        => $image,
                'image_mobile' => '',
                'url'          => $link,
                'text'         => trim((string) ($row['text'] ?? '')),
                'note'         => trim((string) ($row['note'] ?? '')),
            ];
        }

        return $rows;
    }

    /**
     * AI 案例列表（配套 ai_cases）：每条须有图片 + 提示词；text=标题（可空则提示词前缀）。
     * 创作链默认 /ai/create/:id。留空返回 []，不回落写死素材。
     *
     * @return list<array{id: string, title: string, prompt: string, tool_name: string, original: string, result: string, thumb: string, create_href: string}>
     */
    public function aiCases(string $defaultCreateHref = '/ai/create/43', string $toolName = 'AI 生图'): array
    {
        $out = [];
        foreach ($this->companionMediaRows('ai_cases') as $i => $row) {
            $image  = trim($row['image']);
            $prompt = trim($row['note']);
            if ($image === '' || $prompt === '') {
                continue;
            }
            // 卡片标题：优先 text；否则取提示词前若干字
            $title = trim($row['text']);
            if ($title === '') {
                $title = function_exists('mb_substr')
                    ? (string) mb_substr($prompt, 0, 24)
                    : substr($prompt, 0, 24);
            }
            $href = trim($row['url']);
            if ($href === '') {
                $href = $defaultCreateHref;
            }
            $qPos = strpos($href, '?');
            if ($qPos !== false) {
                $href = substr($href, 0, $qPos);
            }
            if ($href === '') {
                $href = $defaultCreateHref;
            }
            $out[] = [
                'id'          => 'ai-case-' . ($i + 1),
                'title'       => $title,
                'prompt'      => $prompt,
                'tool_name'   => $toolName,
                'original'    => '',
                'result'      => $image,
                'thumb'       => $image,
                'create_href' => $href,
            ];
        }

        return $out;
    }

    /**
     * 剧集广告：必须同时有配图和跳转链接，缺任一则该行不渲染。不改首页/分类页只滤空图的策略。
     *
     * @return list<array{image: string, image_mobile: string, url: string, text: string, note: string}>
     */
    private function companionMediaRowsRequireLink(string $key): array
    {
        $rows = [];
        foreach ($this->companionMediaRows($key) as $row) {
            if (trim($row['image']) === '' || trim($row['url']) === '') {
                continue;
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * 前台品牌：直接读 ConfigService `site` 原值（name / site_logo / site_waplogo）。
     * 不走 ThemeRenderer 按站群域名覆盖后的 site.name（本域内部名会变成 theme-lulu）。
     * logo 都空时调用方改用名称文字，不回落主题字标；名称也空则都空，不回落「噜噜视频」。
     *
     * @return array{name: string, logo: string, logo_wap: string, has_logo: bool}
     */
    public function brandBag(): array
    {
        $site = $this->config->get('site');
        $name = trim((string) ($site['name'] ?? ''));
        $logo = trim((string) ($site['site_logo'] ?? ''));
        $wap  = trim((string) ($site['site_waplogo'] ?? ''));
        if ($wap === '') {
            $wap = $logo;
        }

        return [
            'name'     => $name,
            'logo'     => $logo,
            'logo_wap' => $wap,
            'has_logo' => $logo !== '' || $wap !== '',
        ];
    }

    /**
     * 主题渲染用配置袋（首页 `k_cfg`）。
     *
     * @return array<string, mixed>
     */
    public function bag(): array
    {
        return $this->all();
    }

    /**
     * 首页分区绑定的视频分类。未配置或分类未启用时返回 0，调用方再按名称回落。
     *
     * @param 'series'|'playing'|'today'|'movie'|'short' $which
     */
    public function sectionTypeId(string $which): int
    {
        $key = match ($which) {
            'series'  => 'sec_series_type_id',
            'playing' => 'sec_playing_type_id',
            'today'   => 'sec_today_type_id',
            'movie'   => 'sec_movie_type_id',
            'short'   => 'short_drama_type_id',
        };

        return $this->validatedTypeId((int) ($this->all()[$key] ?? 0));
    }

    /** 「/series」专页过滤分类；0 = 不过滤。 */
    public function seriesPageTypeId(): int
    {
        return $this->validatedTypeId((int) ($this->all()['series_type_id'] ?? 0));
    }

    /**
     * @return array{title: string}
     */
    public function sectionTitle(string $which): array
    {
        $key = match ($which) {
            'series'  => 'sec_series_title',
            'playing' => 'sec_playing_title',
            'today'   => 'sec_today_title',
            'movie'   => 'sec_movie_title',
            'short'   => 'sec_short_title',
            default   => 'sec_' . $which . '_title',
        };
        $title = trim((string) ($this->all()[$key] ?? ''));

        return ['title' => $title];
    }

    /**
     * 首页下方分类轨：只渲染配套 feed_type_ids 中已配且仍启用的本地分类。
     * 标题用 CMS type.name（改名后首页跟随）；按配置顺序，条数=有效配置条数。
     * 留空则返回空数组（模板/脚本整块不渲染）。不回落写死映射、全部一级分类或旧 feed_* 槽位。
     *
     * @param array<string, int>                   $nameToTid   保留形参以兼容 Index::luluHomeData 调用，不再按名称回落
     * @param array<int, array<string, mixed>>     $categories
     *
     * @return list<array{id: int, name: string}>
     */
    public function resolveFeedChannels(array $nameToTid, array $categories = []): array
    {
        unset($nameToTid);
        $idToName = self::flattenTypeIds($categories);
        $out      = [];
        $seen     = [];
        foreach ($this->parseTypeIdList($this->all()[self::FEED_TYPE_IDS_KEY] ?? '') as $tid) {
            if ($tid <= 0 || isset($seen[$tid]) || !isset($idToName[$tid])) {
                continue;
            }
            if ($this->validatedTypeId($tid) <= 0) {
                continue;
            }
            $name = trim((string) $idToName[$tid]);
            if ($name === '') {
                continue;
            }
            $seen[$tid] = true;
            $out[]      = [
                'id'   => $tid,
                'name' => $name,
            ];
        }

        return $out;
    }

    /**
     * 轮播下 catalog 三行：只渲染配套已配且仍启用的本地分类（本地名 + /type/{id}，按配置顺序）。
     * 某行留空则不输出该行；三行都空则返回空数组（模板整块不渲染）。不回落一级分类 / 写死映射 / feed_*。
     *
     * @param array<string, int>               $nameToTid  保留形参（调用方仍传入），本方法不再使用
     * @param array<int, array<string, mixed>> $categories
     *
     * @return list<array{kind: string, label: string, chips: list<array{text: string, href: string, tid: int}>}>
     */
    public function resolveCatalog(array $nameToTid, array $categories = []): array
    {
        unset($nameToTid); // 保留形参以兼容 Index::luluHomeData 调用，不再按名称/写死映射回落
        $idToName = self::flattenTypeIds($categories);
        $rows     = [];
        foreach (self::CATALOG_FIELDS as $kind => $meta) {
            $chips = $this->catalogChipsFromConfig($meta['key'], $idToName);
            if ($chips === []) {
                continue;
            }
            $rows[] = [
                'kind'  => $kind,
                'label' => $meta['label'],
                'chips' => $chips,
            ];
        }

        return $rows;
    }

    /**
     * 读取某一 catalog 行的已配 type_id（逗号分隔），仅保留仍启用且在滤后树内的本地分类，按配置顺序。
     * 已停用 / 已删除 / 非 mid=1 跳过；禁 /search 冒充，不回落写死映射。
     *
     * @param array<int, string> $idToName
     *
     * @return list<array{text: string, href: string, tid: int}>
     */
    private function catalogChipsFromConfig(string $key, array $idToName): array
    {
        $seen  = [];
        $chips = [];
        foreach ($this->parseTypeIdList($this->all()[$key] ?? '') as $tid) {
            if ($tid <= 0 || isset($seen[$tid]) || !isset($idToName[$tid])) {
                continue;
            }
            if ($this->validatedTypeId($tid) <= 0) {
                continue;
            }
            $name = trim((string) $idToName[$tid]);
            if ($name === '') {
                continue;
            }
            $seen[$tid] = true;
            $chips[]    = [
                'text' => $name,
                'href' => '/type/' . $tid,
                'tid'  => $tid,
            ];
        }

        return $chips;
    }

    /**
     * 多选 type_id 配置：逗号分隔字符串；空串或非法项忽略。兼容误存的单个正整数。
     *
     * @return list<int>
     */
    private function parseTypeIdList(mixed $raw): array
    {
        if (is_int($raw) && $raw > 0) {
            return [$raw];
        }
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        $ids = [];
        foreach (explode(',', $raw) as $part) {
            $part = trim($part);
            if (preg_match('/^\d+$/', $part) !== 1) {
                continue;
            }
            $tid = (int) $part;
            if ($tid > 0) {
                $ids[] = $tid;
            }
        }

        return $ids;
    }


    /**
     * 前台导航 / catalog 排除测试分类与 CMS 占位名。
     * 规则：name / en / type_en / slug 匹配 /^e2e[_-]?pts/i 或含 e2epts；另排除 readgate* 占位。
     *
     * @param array<string, mixed> $node
     */
    public static function isExcludedNavType(array $node): bool
    {
        foreach (['name', 'en', 'type_en', 'slug'] as $key) {
            $raw = strtolower(trim((string) ($node[$key] ?? '')));
            if ($raw === '') {
                continue;
            }
            if (preg_match('/^e2e[_-]?pts/i', $raw) === 1 || str_contains($raw, 'e2epts')) {
                return true;
            }
            if (str_starts_with($raw, 'readgate') || str_contains($raw, 'readgate')) {
                return true;
            }
        }

        return false;
    }

    /**
     * 从 publicTree 结果生成顶栏/频道条项（真实 name + /type/{id}）。
     * $preferChildren=true：有子类则只列子类（漫画根「漫画」下沉）；false：只列顶层。
     *
     * @param array<int, array<string, mixed>> $categories
     * @param list<int>                        $mids
     *
     * @return list<array{name: string, href: string, id: int, mid: int}>
     */
    public static function navChannelsFromTree(array $categories, array $mids, bool $preferChildren = false): array
    {
        $midSet = [];
        foreach ($mids as $m) {
            $midSet[(int) $m] = true;
        }
        $out = [];
        foreach ($categories as $cat) {
            if (self::isExcludedNavType($cat)) {
                continue;
            }
            $mid = (int) ($cat['mid'] ?? 0);
            if (!isset($midSet[$mid])) {
                continue;
            }
            $kids = $cat['children'] ?? null;
            if ($preferChildren && is_array($kids) && $kids !== []) {
                foreach ($kids as $ch) {
                    if (!is_array($ch) || self::isExcludedNavType($ch)) {
                        continue;
                    }
                    $id   = (int) ($ch['id'] ?? 0);
                    $name = trim((string) ($ch['name'] ?? ''));
                    if ($id <= 0 || $name === '') {
                        continue;
                    }
                    $out[] = [
                        'name' => $name,
                        'href' => '/type/' . $id,
                        'id'   => $id,
                        'mid'  => (int) ($ch['mid'] ?? $mid),
                    ];
                }
                continue;
            }
            $id   = (int) ($cat['id'] ?? 0);
            $name = trim((string) ($cat['name'] ?? ''));
            if ($id <= 0 || $name === '') {
                continue;
            }
            $out[] = [
                'name' => $name,
                'href' => '/type/' . $id,
                'id'   => $id,
                'mid'  => $mid,
            ];
        }

        return $out;
    }

    /**
     * 过滤整棵 publicTree（去测试分类；子节点同步过滤）。
     *
     * @param array<int, array<string, mixed>> $categories
     *
     * @return array<int, array<string, mixed>>
     */
    public static function filterPublicTree(array $categories): array
    {
        $out = [];
        foreach ($categories as $cat) {
            if (self::isExcludedNavType($cat)) {
                continue;
            }
            $kids = [];
            foreach ($cat['children'] ?? [] as $ch) {
                if (is_array($ch) && !self::isExcludedNavType($ch)) {
                    $kids[] = $ch;
                }
            }
            $cat['children'] = $kids;
            $out[]           = $cat;
        }

        return $out;
    }

    /**
     * 两级分类树 → 扁平 id→name（已滤树；同 id 先写优先）。
     *
     * @param array<int, array<string, mixed>> $categories
     *
     * @return array<int, string>
     */
    public static function flattenTypeIds(array $categories): array
    {
        $map  = [];
        $walk = static function (array $nodes) use (&$walk, &$map): void {
            foreach ($nodes as $node) {
                if (!is_array($node)) {
                    continue;
                }
                $id   = (int) ($node['id'] ?? 0);
                $name = trim((string) ($node['name'] ?? ''));
                if ($id > 0 && $name !== '' && !isset($map[$id])) {
                    $map[$id] = $name;
                }
                $kids = $node['children'] ?? null;
                if (is_array($kids) && $kids !== []) {
                    $walk($kids);
                }
            }
        };
        $walk($categories);

        return $map;
    }

    /**
     * 两级分类树 → 扁平 name→id（后写不覆盖先写，根优先于同名叶时可先走根）。
     *
     * @param array<int, array<string, mixed>> $categories
     *
     * @return array<string, int>
     */
    public static function flattenTypeNames(array $categories): array
    {
        $map  = [];
        $walk = static function (array $nodes) use (&$walk, &$map): void {
            foreach ($nodes as $node) {
                if (!is_array($node)) {
                    continue;
                }
                $id   = (int) ($node['id'] ?? 0);
                $name = trim((string) ($node['name'] ?? ''));
                if ($id > 0 && $name !== '' && !isset($map[$name])) {
                    $map[$name] = $id;
                }
                $kids = $node['children'] ?? null;
                if (is_array($kids) && $kids !== []) {
                    $walk($kids);
                }
            }
        };
        $walk($categories);

        return $map;
    }

    /**
     * @param array<string, int> $nameToTid
     * @param list<string>       $names
     */
    /**
     * 剧集型分类 id 集合：专页 series_type_id、首页 sec_series_type_id，
     * 以及名称「连续剧 / 电视剧 / 剧集 / 短剧」的分类，均含已启用子类。
     * 不含「短视频」和电影类，避免把短视频流或单片播放页改到 /series/:id。
     *
     * @return list<int>
     */
    public function seriesPlayTypeIds(): array
    {
        $roots = [];
        foreach ([$this->seriesPageTypeId(), $this->sectionTypeId('series')] as $tid) {
            if ($tid > 0) {
                $roots[$tid] = true;
            }
        }

        $shortTid = $this->sectionTypeId('short');
        if ($shortTid > 0) {
            $shortName = trim((string) (Type::where('id', $shortTid)->value('name') ?? ''));
            if ($shortName !== '' && (str_contains($shortName, '短剧') || str_contains($shortName, '连续剧') || str_contains($shortName, '电视剧') || str_contains($shortName, '剧集'))) {
                $roots[$shortTid] = true;
            }
        }

        $named = Type::where('mid', 1)->where('status', 1)->whereIn('name', ['连续剧', '电视剧', '剧集', '短剧'])->column('id');
        foreach ($named as $tid) {
            $tid = (int) $tid;
            if ($tid > 0) {
                $roots[$tid] = true;
            }
        }

        if ($roots === []) {
            return [];
        }

        $children = [];
        /** @var list<array{id?: int|string, pid?: int|string}> $rows */
        $rows = Type::where('mid', 1)->where('status', 1)->field(['id', 'pid'])->select()->toArray();
        foreach ($rows as $row) {
            $id  = (int) ($row['id'] ?? 0);
            $pid = (int) ($row['pid'] ?? 0);
            if ($id > 0 && $pid > 0) {
                $children[$pid][] = $id;
            }
        }

        $set   = $roots;
        $queue = array_keys($roots);
        while ($queue !== []) {
            $cur = array_shift($queue);
            foreach ($children[$cur] ?? [] as $cid) {
                if (!isset($set[$cid])) {
                    $set[$cid] = true;
                    $queue[]   = $cid;
                }
            }
        }

        $ids = array_map('intval', array_keys($set));
        sort($ids);

        return $ids;
    }

    public function isSeriesPlayType(int $typeId): bool
    {
        return $typeId > 0 && in_array($typeId, $this->seriesPlayTypeIds(), true);
    }

    private function validatedTypeId(int $id): int
    {
        if ($id <= 0) {
            return 0;
        }
        $row = Type::where('id', $id)->where('mid', 1)->where('status', 1)->find();

        return $row === null ? 0 : $id;
    }
}
