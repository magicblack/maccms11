<?php

declare(strict_types=1);

namespace app\common\service\collect;

use app\common\service\ArtService;
use app\common\service\AutoTagService;
use app\common\service\ConfigService;
use app\common\service\content\ContentI18nSnapshot;
use app\common\service\contentcheck\ContentCheckAdminService;
use app\common\service\MangaService;
use app\common\service\SearchService;
use app\common\service\VodService;
use app\common\util\HtmlSanitizer;
use think\facade\Db;

/**
 * 采集入库管线（阶段 8「采集与数据交换」计划 8B，v10 事实 3、v11 取舍 3/7；
 *  起字母表与去重/更新引擎照 v10 `Collect.php`）：
 * 名称过滤词（全局配置） → 年份白名单 → 去重（`inrule`）→ 未命中则新增／
 * 命中则按 `uprule` 字段级更新 → 播放源（播放器白名单 + `filter`/
 * `filter_from` 分组过滤 + `urlrole`）。写入一律经 `VodService`/
 * `ArtService`/`MangaService` 的 `create()`/`update()`，不直接操作主表
 * （复用既有的严格入参校验、拆分表落库、缓存失效、Meili 同步）。
 *
 * **名称过滤词**（独立审核第二轮返工 P1-A：改为站点级全局配置，不再是
 * `collect` 表的每站点一份）：`ConfigService::get('collect')` 按内容类型分
 * `filter_vod`/`filter_art`/`filter_manga` 三项词表，本管线按 `mid` 读取
 * 对应一项，条目名称命中任意一个词（子串、大小写不敏感）即整条跳过、
 * 不入库；默认空数组＝不过滤。
 *
 * **`filter`/`filter_from`**（独立审核第二轮返工 P1-A：按 v10
 * `application/common/model/Collect.php` 还原播放源分组过滤语义，不再是
 * 名称过滤）：`filter` 是否限定/何时限定播放源分组的取值范围——
 * `0`＝不限定；`1`＝新增和更新都限定；`2`＝仅新增限定；`3`＝仅更新限定。
 * 限定生效时，只保留 `flag` 出现在 `filter_from` 名单里的分组，名单为空
 * 则本次抓到的分组全部被丢弃（这是 v10 的原始行为，本管线原样保留）。
 * 限定步骤在播放器白名单步骤**之后**执行（先白名单剔除未注册播放器的
 * 分组，再对幸存分组按 `filter_from` 收窄）。
 *
 * **`opt`**（照 v10 `Collect.php:929,964`）：`0`＝新增与更新都做；`1`＝只新增
 * （命中已有内容时不更新）；`2`＝只更新（未命中时不新增）。
 *
 * **`inrule`/`uprule` 字母含义按内容类型各一套**，合法字母集合见
 * `CollectRuleLetters`，逐字母含义见 `docs/contracts/admin-collect.md`
 * 「inrule / uprule 字母语义」。要点：
 *
 * - 去重（`findExisting()`，v10 `Collect.php:771-821`）：条件值为空则该条件不加；
 *   vod 全部条件都没形成时回退按名称；art/manga 恒按名称，`b` 追加分类；
 *   vod `f`+`g` 同选为「导演相同 OR 演员命中」。
 * - 更新（`planVodUpdate()` 等，v10 `:956-1210`）：`uprule` 为空整条跳过；
 *   不更新名称与分类；每个字母只管自己的字段，「新值非空且与旧值不同」才改；
 *   没有任何字段变化时不调用 `update()`、返回 skipped（不刷新更新时间）。
 *   没被 `uprule` 命中的数组字段（播放/下载源、人物、剧情、标签、分类扩展）
 *   一律从现有详情带回——`VodService::update()` 对未提交的数组键是整体清空
 *   语义，不带回会把它们清掉（v10 只改 `uprule` 命中的字段）。
 *
 * 播放源（仅 vod）：`play_from`（`$$$` 或逗号分隔）/`play_url`（`$$$` 分隔）配对拆成分组，
 * `flag` 不在播放器字典（`player` 表登记）内的分组整组丢弃——只看是否登记、不看启用状态
 * （v10 `Collect.php:623-624`，）：停用播放器的线路照常入库，前台不显示，启用后即显示；
 * 更新时**逐组**处理（v10 `:991-1044`）：本站没有的 `flag` 追加；同 `flag` 的地址
 * `urlrole=0` 替换、`urlrole=1` 取并集（按「名称+地址」去重，现有在前）；
 * 本次响应里没出现的旧分组原样保留。下载源（`down_from`/`down_url`）对称，
 * 白名单用 `downloader` 字典、门控字母为 `b`。manga 的 `a` 只追加本站没有的
 * 章节来源、已有来源原样保留；art 没有播放/章节源概念。
 *
 * 条目（item）里除 `CollectSourceClient` 既有的键外，下列键均为可选（缺省空串）：
 * `serial sub class writer version state blurb tv weekday total isend tag
 * plot_name plot_detail down_from down_url douban_id author from`。
 */
final class CollectIngestService
{
    public const MID_VOD   = 1;
    public const MID_ART   = 2;
    public const MID_MANGA = 12;
    /** 亦用于规则字母表、`MasterIngestService` 与扩展内容采集管线。 */
    public const MID_ACTOR   = 8;
    public const MID_ROLE    = 9;
    public const MID_WEBSITE = 11;

    public const OUTCOME_INSERTED = 'inserted';
    public const OUTCOME_UPDATED  = 'updated';
    public const OUTCOME_SKIPPED  = 'skipped';
    public const OUTCOME_FAILED   = 'failed';

    /** 跳过原因。 */
    public const SKIP_NAME         = 'name_err';
    public const SKIP_TYPE         = 'type_err';
    public const SKIP_FILTER       = 'name_in_filter_err';
    public const SKIP_YEAR         = 'filter_year';
    public const SKIP_NO_ADD       = 'not_check_add';
    public const SKIP_NO_UPDATE    = 'not_check_update';
    public const SKIP_UPRULE_EMPTY = 'uprule_empty';
    public const SKIP_LOCKED       = 'data_lock';
    public const SKIP_NOT_NEEDED   = 'not_need_update';

    /**
     * 各模块入库条目可带的字段。
     * `LegacyReceiveService` 按它从请求取 `<t>_*`；自定义采集的发布方案按它限定可映射的目标。
     *
     * @var array<string, list<string>>
     */
    public const ITEM_FIELDS = [
        'vod' => [
            'name', 'sub', 'en', 'letter', 'color', 'pic', 'pic_thumb', 'pic_slide', 'year', 'area', 'lang', 'remarks', 'actor', 'director', 'writer',
            'behind', 'content', 'blurb', 'tag', 'class', 'serial', 'total', 'isend', 'version', 'state', 'tv', 'weekday', 'pubdate', 'duration',
            'author', 'jumpurl', 'reurl', 'douban_id', 'douban_score', 'level', 'lock', 'copyright', 'points', 'points_play', 'points_down', 'trysee',
            'play_from', 'play_server', 'play_note', 'play_url', 'down_from', 'down_server', 'down_note', 'down_url', 'plot_name', 'plot_detail',
        ],
        'art' => [
            'name', 'sub', 'en', 'letter', 'color', 'pic', 'pic_thumb', 'pic_slide', 'remarks', 'title', 'note', 'content', 'author', 'from', 'blurb',
            'tag', 'class', 'jumpurl', 'level', 'lock', 'points', 'points_detail',
        ],
        'manga' => [
            'name', 'sub', 'en', 'letter', 'color', 'pic', 'pic_thumb', 'pic_slide', 'remarks', 'content', 'author', 'from', 'blurb', 'tag', 'class',
            'serial', 'total', 'jumpurl', 'level', 'lock', 'points', 'points_detail', 'age_rating', 'play_from', 'play_url',
        ],
    ];

    public function __construct(
        private readonly VodService $vodService,
        private readonly ArtService $artService,
        private readonly MangaService $mangaService,
        private readonly ConfigService $configService,
        private readonly CollectRandomizer $randomizer,
        private readonly ExtendedContentIngestService $extendedContentIngestService,
        private readonly AutoTagService $autoTagService,
        private readonly SearchService $searchService,
        private readonly ContentCheckAdminService $contentCheckAdminService,
    ) {
    }

    /**
     * @param array<string, mixed>  $collectRow `collect` 表原始行（json 列仍是字符串）
     * @param array<string, string> $item       `CollectSourceClient` 标准化后的条目
     *
     * @return array{outcome: string, id: ?int, mid: ?int, pic_url: ?string, message: ?string, reason?: string}
     */
    public function ingestItem(array $collectRow, array $item): array
    {
        $collect = $this->decodeCollect($collectRow);

        try {
            if (in_array($collect['mid'], [self::MID_ACTOR, self::MID_ROLE, self::MID_WEBSITE], true)) {
                return $this->extendedContentIngestService->ingest($collect, $item);
            }

            return $this->doIngest($collect, $item);
        } catch (\Throwable $e) {
            return ['outcome' => self::OUTCOME_FAILED, 'id' => null, 'mid' => null, 'pic_url' => null, 'message' => $e->getMessage()];
        }
    }

    /**
     * @param array<string, mixed>  $collect
     * @param array<string, string> $item
     *
     * @return array{outcome: string, id: ?int, mid: ?int, pic_url: ?string, message: ?string, reason?: string}
     */
    private function doIngest(array $collect, array $item): array
    {
        $mid  = $collect['mid'];
        $name = trim($item['name']);
        if ($name === '') {
            return $this->skip(self::SKIP_NAME);
        }

        $localTypeId = $collect['binding'][$item['remote_type_id']] ?? null;
        if ($localTypeId === null) {
            return $this->skip(self::SKIP_TYPE);
        }

        $filterWords = $this->configService->get('collect')['filter_' . $this->tableFor($mid)];
        if ($filterWords !== [] && $this->matchesFilterWord($name, $filterWords)) {
            return $this->skip(self::SKIP_FILTER);
        }

        $year = ctype_digit($item['year']) ? (int) $item['year'] : null;
        if ($collect['filter_year'] !== [] && $year !== null && !in_array($year, $collect['filter_year'], true)) {
            return $this->skip(self::SKIP_YEAR);
        }

        // ：入库内容加工（v10 `Collect.php:728-765`，在去重查询之前），后续去重 / 更新 / 新增都用加工后的条目。
        $processing = $this->configService->get('collect');
        $item       = $this->applyContentProcessing($mid, $item, $processing);
        $name       = trim($item['name']);

        $existing = $this->findExisting($mid, $collect['inrule'], $localTypeId, $item, $name, $year);

        if ($existing !== null) {
            // v10 `Collect.php:958-966`：`uprule` 为空、数据锁定、`opt=1`（只新增）都整条跳过。
            if ($collect['uprule'] === []) {
                return $this->skip(self::SKIP_UPRULE_EMPTY);
            }
            if ((int) $existing['is_locked'] === 1) {
                return $this->skip(self::SKIP_LOCKED);
            }
            if ($collect['opt'] === 1) {
                return $this->skip(self::SKIP_NO_UPDATE);
            }

            return $this->updateExisting($mid, (int) $existing['id'], $collect, $this->withAutoTags($mid, $item, (int) $existing['id']), $year);
        }

        // v10 `Collect.php:929`：`opt=2`（只更新）时未命中不新增。
        if ($collect['opt'] === 2) {
            return $this->skip(self::SKIP_NO_ADD);
        }

        return $this->insertNew($mid, $collect, $this->withAutoTags($mid, $item, null), $localTypeId, $year, $processing);
    }

    /**
     * （v10 `Collect.php:924`）：影片开关打开、条目没带标签、库里也没有标签时，用云服务关键词补 `item['tag']`。
     * （v10 `Collect.php:1522-1524`）：文章开关打开即无条件用名称与正文重新生成，覆盖来源标签。只有影片、文章。
     *
     * @param array<string, string> $item
     *
     * @return array<string, string>
     */
    private function withAutoTags(int $mid, array $item, ?int $existingId): array
    {
        $type = match ($mid) {
            self::MID_VOD => 'vod',
            self::MID_ART => 'art',
            default       => null,
        };
        if ($type === null || ($type === 'vod' && $this->splitList($item['tag'] ?? '') !== [])) {
            return $item;
        }

        $tags = $this->autoTagService->fetchForCollect($type, (string) $item['name'], (string) ($item['content'] ?? ''), $existingId);
        if ($tags !== null) {
            $item['tag'] = implode(',', $tags);
        }

        return $item;
    }

    /**
     * `reason` 是 v10 `Collect.php` 对应的跳过文案键（`model/collect/<reason>`），供 `api.php/receive` 照 v10 回文案。
     *
     * @return array{outcome: string, id: ?int, mid: ?int, pic_url: ?string, message: ?string, reason: string}
     */
    private function skip(string $reason): array
    {
        return ['outcome' => self::OUTCOME_SKIPPED, 'id' => null, 'mid' => null, 'pic_url' => null, 'message' => null, 'reason' => $reason];
    }

    /**
     * @param array<int, string> $words
     */
    private function matchesFilterWord(string $name, array $words): bool
    {
        foreach ($words as $word) {
            if ($word !== '' && mb_stripos($name, $word) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * 去重（v10 `Collect.php:771-821`、`:1526-1531`、`:3052-3056`）。
     *
     * @param array<int, string>    $inrule
     * @param array<string, string> $item
     *
     * @return array<string, mixed>|null
     */
    private function findExisting(int $mid, array $inrule, int $localTypeId, array $item, string $name, ?int $year): ?array
    {
        $letters = array_values(array_intersect($inrule, CollectRuleLetters::inrule($mid)));
        $query   = Db::name($this->tableFor($mid))->whereNull('recycled_at');

        // art/manga：恒按名称去重，`inrule` 里只有 `b`（分类）有效（`a` 只是界面勾选项）。
        if ($mid !== self::MID_VOD) {
            $query->where('name', $name);
            if (in_array('b', $letters, true)) {
                $query->where('type_id', $localTypeId);
            }

            return $query->order('id', 'asc')->find();
        }

        $any = false;

        if (in_array('a', $letters, true)) {
            $query->where('name', $name);
            $any = true;
        }
        if (in_array('b', $letters, true)) {
            $query->where('type_id', $localTypeId);
            $any = true;
        }
        if (in_array('c', $letters, true) && $year !== null && $year > 0) {
            $query->where('year', $year);
            $any = true;
        }
        if (in_array('d', $letters, true) && $this->filled($item['area'])) {
            $query->where('area', $item['area']);
            $any = true;
        }
        if (in_array('e', $letters, true) && $this->filled($item['lang'])) {
            $query->where('lang', $item['lang']);
            $any = true;
        }

        $actors    = in_array('f', $letters, true) ? $this->splitList($item['actor']) : [];
        $directors = in_array('g', $letters, true) ? $this->splitList($item['director']) : [];
        if ($actors !== [] && $directors !== []) {
            // v10 `:807-818`：`f`+`g` 同选时是「导演相同 OR 演员命中」（v10 的 LIKE/整串比较
            // 换成 `vod_person` 按人名命中，类别 1：数据模型不同）。
            $ids = array_values(array_unique(array_merge($this->directorMatchedIds($directors), $this->actorMatchedIds($actors))));
            $query->whereIn('id', $ids === [] ? [0] : $ids);
            $any = true;
        } elseif ($actors !== []) {
            $ids = $this->actorMatchedIds($actors);
            $query->whereIn('id', $ids === [] ? [0] : $ids);
            $any = true;
        } elseif ($directors !== []) {
            $ids = $this->directorMatchedIds($directors);
            $query->whereIn('id', $ids === [] ? [0] : $ids);
            $any = true;
        }

        $doubanId = (int) ($item['douban_id'] ?? 0);
        if (in_array('h', $letters, true) && $doubanId > 0) {
            $query->where('douban_id', $doubanId);
            $any = true;
        }

        // v10 `:802-805`：所有条件都没形成时回退按名称，绝不无条件新增。
        if (!$any) {
            $query->where('name', $name);
        }

        return $query->order('id', 'asc')->find();
    }

    /**
     * @param array<int, string> $names
     *
     * @return array<int, int>
     */
    private function actorMatchedIds(array $names): array
    {
        $vodIds = Db::name('vod_person')->where('role', 1)->whereIn('name', $names)->column('vod_id');

        return array_values(array_unique(array_map('intval', $vodIds)));
    }

    /**
     * 导演集合与条目完全相同（v10 `vod_director = '整串'`，不看顺序）的影片 id。
     *
     * @param array<int, string> $names
     *
     * @return array<int, int>
     */
    private function directorMatchedIds(array $names): array
    {
        $candidates = array_values(array_unique(array_map('intval', Db::name('vod_person')->where('role', 2)->whereIn('name', $names)->column('vod_id'))));
        if ($candidates === []) {
            return [];
        }

        $want = $names;
        sort($want);

        $byVod = [];
        foreach (Db::name('vod_person')->where('role', 2)->whereIn('vod_id', $candidates)->field('vod_id,name')->select()->toArray() as $row) {
            $byVod[(int) $row['vod_id']][] = (string) $row['name'];
        }

        $ids = [];
        foreach ($byVod as $vodId => $have) {
            sort($have);
            if ($have === $want) {
                $ids[] = $vodId;
            }
        }

        return $ids;
    }

    /**
     * v10 `mac_format_text()` 的分隔符（`/ ， | 、 ,`），去空、去重、保序。
     *
     * @return array<int, string>
     */
    private function splitList(string $raw): array
    {
        $names = [];
        foreach (preg_split('/[\/，|、,]/u', $raw) ?: [] as $name) {
            $name = trim($name);
            if ($name !== '' && !in_array($name, $names, true)) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /** PHP `empty()` 在字符串上的语义：空串与 `'0'` 都算空（v10 的 `!empty(...)` 守卫）。 */
    private function filled(string $value): bool
    {
        $value = trim($value);

        return $value !== '' && $value !== '0';
    }

    /**
     * @param array<string, mixed>  $collect
     * @param array<string, string> $item
     * @param array<string, mixed>  $processing
     *
     * @return array{outcome: string, id: ?int, mid: ?int, pic_url: ?string, message: ?string}
     */
    private function insertNew(int $mid, array $collect, array $item, int $localTypeId, ?int $year, array $processing): array
    {
        $payload = match ($mid) {
            self::MID_VOD   => $this->buildVodCreatePayload($collect, $item, $localTypeId, $year),
            self::MID_ART   => $this->buildArtCreatePayload($item, $localTypeId),
            self::MID_MANGA => $this->buildMangaCreatePayload($item, $localTypeId),
            default         => throw new \RuntimeException('不支持的 mid: ' . $mid),
        };

        // 新增的入库状态（v10 `Collect.php:684`、`:1473`、`:3050`，只作用于新增）；vod 的 `status=1` 仍要过 `VodAuditService` 审核规则。
        $payload['status'] = (int) ($processing['status_' . $this->tableFor($mid)] ?? 0);

        // ：采集入库显式传 `$skipPublicCacheInvalidation = true`——写入、Meili 同步、钩子照旧，
        // 但不再 `bumpDomain('vod')` / 清页面缓存标签，影片公开数据最多晚 10 分钟（后台保存仍立即生效）。
        $detail = match ($mid) {
            self::MID_VOD   => $this->vodService->create($payload, true),
            self::MID_ART   => $this->artService->create($payload),
            self::MID_MANGA => $this->mangaService->create($payload),
        };

        $this->applyInitialCounters($mid, (int) $detail['id'], $processing);

        // ：v10 `Collect.php:948`，新片追加进已缓存的热门搜索结果（`search.vod_search_optimise` 含 `collect`）。
        if ($mid === self::MID_VOD) {
            $this->searchService->appendCollectedVod((int) $detail['id'], $detail);
        }

        return [
            'outcome' => self::OUTCOME_INSERTED,
            'id'      => (int) $detail['id'],
            'mid'     => $mid,
            'pic_url' => $item['pic'] !== '' ? $item['pic'] : null,
            'message' => null,
        ];
    }

    /**
     * @param array<string, mixed>  $collect
     * @param array<string, string> $item
     *
     * @return array{outcome: string, id: ?int, mid: ?int, pic_url: ?string, message: ?string, reason?: string}
     */
    private function updateExisting(int $mid, int $id, array $collect, array $item, ?int $year): array
    {
        $letters = array_values(array_intersect($collect['uprule'], CollectRuleLetters::uprule($mid)));

        $detail = match ($mid) {
            self::MID_VOD   => $this->vodService->detail($id),
            self::MID_ART   => $this->artService->detail($id),
            self::MID_MANGA => $this->mangaService->detail($id),
            default         => throw new \RuntimeException('不支持的 mid: ' . $mid),
        };

        $plan = match ($mid) {
            self::MID_VOD   => $this->planVodUpdate($collect, $item, $detail, $year, $letters),
            self::MID_ART   => $this->planArtUpdate($item, $detail, $letters),
            self::MID_MANGA => $this->planMangaUpdate($item, $detail, $letters),
        };

        // v10 `:1198-1211`：没有任何字段需要更新时不改库、不刷新更新时间。
        if (!$plan['changed']) {
            return $this->skip(self::SKIP_NOT_NEEDED);
        }

        // 译文（`*_i18n`）不属于采集字段； 起 `update()` 已不会清空未提交的
        // 译文，但把读出来的译文带回去仍会把机翻未校对的行改写成人工已校对——所以
        // 更新前后原样快照/还原。
        $snapshot = $detail['i18n'] === [] ? [] : ContentI18nSnapshot::take($this->tableFor($mid), $id);

        // ：同上，采集更新也不作废影片缓存域（写入与 Meili 同步不受影响）。
        $updated = match ($mid) {
            self::MID_VOD   => $this->vodService->update($id, $plan['payload'], true),
            self::MID_ART   => $this->artService->update($id, $plan['payload']),
            self::MID_MANGA => $this->mangaService->update($id, $plan['payload']),
        };

        if ($snapshot !== []) {
            ContentI18nSnapshot::restore($this->tableFor($mid), $id, $snapshot);
        }

        // v10 `Collect.php:1356-1366,3322-3332`：播放 / 章节地址有更新时，检测失败或已自动停用的内容重置检测并恢复。
        if ($plan['urls_changed']) {
            $this->contentCheckAdminService->recollectReset($mid === self::MID_VOD ? 'vod' : 'manga', $id);
        }

        return [
            'outcome' => self::OUTCOME_UPDATED,
            'id'      => (int) $updated['id'],
            'mid'     => $mid,
            // 只有本次真的改了封面才投递异步下载，否则会绕过 `uprule` 的 `j` 门控。
            'pic_url' => $plan['pic_changed'] && $item['pic'] !== '' ? $item['pic'] : null,
            'message' => null,
        ];
    }

    /**
     * vod 更新计划（v10 `Collect.php:956-1210`）。`$payload` 里只有两类键：被 `uprule` 命中且
     * 确实变化的标量键，以及整套带回的数组键（见类文档）。
     *
     * @param array<string, mixed>  $collect
     * @param array<string, string> $item
     * @param array<string, mixed>  $detail  `VodService::detail()`
     * @param array<int, string>    $letters 本类型合法的 `uprule` 字母
     *
     * @return array{payload: array<string, mixed>, changed: bool, pic_changed: bool, urls_changed: bool}
     */
    private function planVodUpdate(array $collect, array $item, array $detail, ?int $year, array $letters): array
    {
        $payload = [
            'play_sources' => $detail['play_sources'],
            'down_sources' => $detail['down_sources'],
            'persons'      => $detail['persons'],
            'plots'        => array_map(static fn (array $p): array => ['name' => $p['name'], 'detail' => $p['detail']], $detail['plots']),
            'tags'         => $detail['tags'],
            'classes'      => $detail['classes'],
        ];
        $changed     = false;
        $picChanged  = false;
        $urlsChanged = false;
        $has         = static fn (string $letter): bool => in_array($letter, $letters, true);

        $newString = function (string $letter, string $key, string $itemKey) use (&$payload, &$changed, $has, $item, $detail): void {
            $value = trim($item[$itemKey] ?? '');
            if ($has($letter) && $this->filled($value) && $value !== (string) $detail[$key]) {
                $payload[$key] = $value;
                $changed       = true;
            }
        };

        if ($has('a')) {
            $merged = $this->mergeSources($detail['play_sources'], $this->incomingGroups($item, 'play', $collect, false), $collect['urlrole']);
            if ($merged !== null) {
                $payload['play_sources'] = $merged;
                $changed                 = true;
                $urlsChanged             = true;
            }
        }
        if ($has('b')) {
            $merged = $this->mergeSources($detail['down_sources'], $this->incomingGroups($item, 'down', $collect, false), $collect['urlrole']);
            if ($merged !== null) {
                $payload['down_sources'] = $merged;
                $changed                 = true;
            }
        }

        if ($has('c')) {
            // v10 `:698-699,1122-1129`：连载数先 `intval`；新旧都是整数时取较大值。
            $new = (int) ($item['serial'] ?? '');
            $old = (string) $detail['serial'];
            if ($new > 0) {
                $value = ctype_digit($old) ? max($new, (int) $old) : $new;
                if ((string) $value !== $old) {
                    $payload['serial'] = (string) $value;
                    $changed           = true;
                }
            }
        }

        // v10 `:1130-1135`：备注。v10 还会在接口没给备注时按集数最多的播放组的 `play_note` 推导，
        // 本管线的源条目不携带 `play_note`，只有「接口给了不同的备注」这一支。
        $newString('d', 'remarks', 'remarks');

        foreach (['e' => 'director', 'f' => 'actor', 'o' => 'writer'] as $letter => $role) {
            $names = $this->splitList($item[$role] ?? '');
            if ($has($letter) && $names !== [] && $names !== $detail['persons'][$role]) {
                $payload['persons'][$role] = $names;
                $changed                   = true;
            }
        }

        if ($has('g') && $year !== null && $year > 0 && $year !== (int) $detail['year']) {
            $payload['year'] = $year;
            $changed         = true;
        }
        $newString('h', 'area', 'area');
        $newString('i', 'lang', 'lang');

        if ($has('j') && $this->picReplaceable($item['pic'], (string) $detail['pic'])) {
            $payload['pic'] = $item['pic'];
            $changed        = true;
            $picChanged     = true;
        }

        if ($has('k') && $this->filled($item['content'])) {
            $content = HtmlSanitizer::purify($item['content']);
            if ($content !== (string) $detail['content']) {
                $payload['content'] = $item['content'];
                $changed            = true;
            }
        }

        if ($has('l')) {
            $tags = $this->splitList($item['tag'] ?? '');
            if ($tags !== [] && $tags !== $detail['tags']) {
                $payload['tags'] = $tags;
                $changed         = true;
            }
        }

        $newString('m', 'sub', 'sub');

        if ($has('n')) {
            // v10 `:1165-1167`：分类扩展与旧值合并（`mac_txt_merge`），不是覆盖。
            $classes = $this->splitList($item['class'] ?? '');
            $merged  = array_values(array_unique(array_merge($detail['classes'], $classes)));
            if ($classes !== [] && $merged !== $detail['classes']) {
                $payload['classes'] = $merged;
                $changed            = true;
            }
        }

        $newString('p', 'version', 'version');
        $newString('q', 'state', 'state');

        if ($has('r')) {
            $blurb = trim($item['blurb'] ?? '');
            if ($blurb === '') {
                // v10 `:765-767`：源端没给简介摘要时取简介正文前 100 字。
                $blurb = mb_substr(trim(strip_tags($item['content'])), 0, 100);
            }
            if ($this->filled($blurb) && $blurb !== (string) $detail['blurb']) {
                $payload['blurb'] = $blurb;
                $changed          = true;
            }
        }

        $newString('s', 'tv', 'tv');
        $newString('t', 'weekday', 'weekday');

        if ($has('u')) {
            $total = (int) ($item['total'] ?? '');
            if ($total > 0 && $total !== (int) $detail['total']) {
                $payload['total'] = min($total, 16777215);
                $changed          = true;
            }
        }

        if ($has('v')) {
            // v10 的守卫 `isset(..) && !== ''` 因前面的 `intval` 恒为真、源端缺字段会把完结标记
            // 重置为 0（v10 明显 bug，类别 3）；这里取守卫的本意：源端没给就跳过。
            $raw = trim($item['isend'] ?? '');
            if ($raw !== '') {
                $isEnd = (int) $raw !== 0 ? 1 : 0;
                if ($isEnd !== (int) $detail['is_end']) {
                    $payload['is_end'] = $isEnd;
                    $changed           = true;
                }
            }
        }

        if ($has('w')) {
            $plots = $this->parsePlots($item['plot_name'] ?? '', $item['plot_detail'] ?? '');
            $names = array_map(static fn (array $p): string => $p['name'], $plots);
            $old   = array_map(static fn (array $p): string => (string) $p['name'], $detail['plots']);
            if ($plots !== [] && $names !== $old) {
                $payload['plots'] = $plots;
                $changed          = true;
            }
        }

        return ['payload' => $payload, 'changed' => $changed, 'pic_changed' => $picChanged, 'urls_changed' => $urlsChanged];
    }

    /**
     * art 更新计划（v10 `Collect.php:1588-1606`）：`a` 内容、`b` 作者、`c` 来源、`d` 封面、`e` TAG、`f` 摘要。
     * art 的正文是分页结构（`pages`），`a` 用远端内容重建单页正文（标题/备注沿用现有首页）。
     *
     * @param array<string, string> $item
     * @param array<string, mixed>  $detail  `ArtService::detail()`
     * @param array<int, string>    $letters
     *
     * @return array{payload: array<string, mixed>, changed: bool, pic_changed: bool, urls_changed: bool}
     */
    private function planArtUpdate(array $item, array $detail, array $letters): array
    {
        $payload    = ['pages' => $detail['pages'], 'tags' => $detail['tags'], 'classes' => $detail['classes']];
        $changed    = false;
        $picChanged = false;
        $has        = static fn (string $letter): bool => in_array($letter, $letters, true);

        if ($has('a')) {
            $content = str_replace('$$$', '', $item['content']);
            $old     = implode('', array_map(static fn (array $page): string => (string) $page['content'], $detail['pages']));
            if ($this->filled($content) && HtmlSanitizer::purify($content) !== $old) {
                $first            = $detail['pages'][0] ?? ['title' => trim($item['name']), 'note' => $item['remarks']];
                $payload['pages'] = [['title' => (string) $first['title'], 'note' => (string) $first['note'], 'content' => $content]];
                $changed          = true;
            }
        }

        foreach (['b' => ['author', 'author'], 'c' => ['from', 'source_name']] as $letter => [$itemKey, $key]) {
            $value = trim($item[$itemKey] ?? '');
            if ($has($letter) && $this->filled($value) && $value !== (string) $detail[$key]) {
                $payload[$key] = $value;
                $changed       = true;
            }
        }

        if ($has('d') && $this->picReplaceable($item['pic'], (string) $detail['pic'])) {
            $payload['pic'] = $item['pic'];
            $changed        = true;
            $picChanged     = true;
        }

        if ($has('e')) {
            $tags = $this->splitList($item['tag'] ?? '');
            if ($tags !== [] && $tags !== $detail['tags']) {
                $payload['tags'] = $tags;
                $changed         = true;
            }
        }

        if ($has('f')) {
            $blurb = trim($item['blurb'] ?? '');
            if ($blurb === '') {
                $blurb = mb_substr(trim(strip_tags(str_replace('$$$', '', $item['content']))), 0, 100);
            }
            if ($this->filled($blurb) && $blurb !== (string) $detail['blurb']) {
                $payload['blurb'] = $blurb;
                $changed          = true;
            }
        }

        return ['payload' => $payload, 'changed' => $changed, 'pic_changed' => $picChanged, 'urls_changed' => false];
    }

    /**
     * manga 更新计划（v10 `Collect.php:3085-3112`）：只有 `a`——章节只追加本站没有的来源、
     * 已有来源原样保留；名称/分类/简介/封面都不更新。
     *
     * @param array<string, string> $item
     * @param array<string, mixed>  $detail  `MangaService::detail()`
     * @param array<int, string>    $letters
     *
     * @return array{payload: array<string, mixed>, changed: bool, pic_changed: bool, urls_changed: bool}
     */
    private function planMangaUpdate(array $item, array $detail, array $letters): array
    {
        $payload = ['chapter_sources' => $detail['chapter_sources'], 'tags' => $detail['tags'], 'classes' => $detail['classes']];
        $changed = false;

        if (in_array('a', $letters, true)) {
            $merged = $this->mergeMangaSources($detail['chapter_sources'], $item);
            if ($merged !== null) {
                $payload['chapter_sources'] = $merged;
                $changed                    = true;
            }
        }

        return ['payload' => $payload, 'changed' => $changed, 'pic_changed' => false, 'urls_changed' => $changed];
    }

    /**
     * 封面更新条件（v10 `:1151-1156`）：旧封面为空或以 `http` 开头（还没被本地化），且新值不同
     * 或旧值带 `#err` 失败标记。新值为空时不更新（v10 会把封面清空，类别 3：明显 bug）。
     */
    private function picReplaceable(string $new, string $old): bool
    {
        if ($new === '') {
            return false;
        }
        if ($old !== '' && !str_starts_with($old, 'http')) {
            return false;
        }

        return $new !== $old || str_contains($old, '#err');
    }

    /**
     * 本次抓到的播放/下载分组：`flag` => ['flag', 'urls'[]]。顺序：解析 → 播放器/下载器白名单 →
     * `filter`/`filter_from` 限定（`$isCreate` 决定 `filter` 的 1/2/3 哪些生效）。
     *
     * @param array<string, string> $item
     * @param array<string, mixed>  $collect
     *
     * @return array<string, array{flag: string, urls: array<int, array{name: string, url: string}>}>
     */
    private function incomingGroups(array $item, string $kind, array $collect, bool $isCreate): array
    {
        // v10 `empty($players[$vv])` 只看是否登记，不看启用状态。
        $registered = Db::name($kind === 'play' ? 'player' : 'downloader')->column('code');

        // v10 接口的 `vod_play_from` 用 `$$$` 分隔分组（`Collect.php:828`）；XML 路径标准化后用逗号。
        $rawFrom = (string) ($item[$kind . '_from'] ?? '');
        $flags   = array_map('trim', $rawFrom === '' ? [] : explode(str_contains($rawFrom, '$$$') ? '$$$' : ',', $rawFrom));
        $groups  = PlayListCodec::splitGroups((string) ($item[$kind . '_url'] ?? ''));

        $result = [];
        foreach ($flags as $index => $flag) {
            if ($flag === '' || !in_array($flag, $registered, true)) {
                continue;
            }
            $urlOne = $groups[$index] ?? '';
            if ($urlOne === '') {
                continue;
            }

            $episodes = PlayListCodec::parseEpisodes($urlOne)['episodes'];
            $urls     = array_map(static fn (array $e): array => ['name' => $e['name'], 'url' => $e['url']], $episodes);
            if ($urls === []) {
                continue;
            }

            $result[$flag] = ['flag' => $flag, 'urls' => $urls] + $this->groupExtras($item, $kind, $index);
        }

        // v10 还原（独立审核第二轮返工 P1-A）：`filter` 决定本次操作（新增/更新）是否限定分组取值
        // 范围，`1`=都限定 `2`=仅新增 `3`=仅更新；限定生效时只保留 `flag` 在 `filter_from`
        // 白名单内的分组——白名单为空则本次抓到的分组全部被丢弃（v10 原始行为，原样保留）。
        $filter = $collect['filter'];
        if ($isCreate ? in_array($filter, [1, 2], true) : in_array($filter, [1, 3], true)) {
            $result = array_intersect_key($result, array_flip($collect['filter_from']));
        }

        return $result;
    }

    /**
     * 第 `$index` 组的 `server`/`note`（`$$$` 分组，与 `_from` 逐组对应）。只有条目带了这两个键才输出——
     * 资源站采集不带，`api.php/receive` 照 v10 原样传入。
     *
     * @param array<string, string> $item
     *
     * @return array<string, string>
     */
    private function groupExtras(array $item, string $kind, int $index): array
    {
        $extras = [];
        foreach (['server', 'note'] as $part) {
            if (isset($item[$kind . '_' . $part])) {
                $extras[$part] = trim(explode('$$$', $item[$kind . '_' . $part])[$index] ?? '');
            }
        }

        return $extras;
    }

    /**
     * 逐组并入现有播放/下载源（v10 `:991-1044`、`:1061-1111`）：本站没有的 `flag` 追加；同 `flag`
     * 地址不同时 `urlrole=0` 替换、`urlrole=1` 取并集（按「名称+地址」去重，现有在前）；本次没出现的
     * 旧分组原样保留。返回 `null` 表示没有任何变化。
     *
     * @param array<int, array<string, mixed>>                                                             $existing 详情里的 `play_sources`/`down_sources`
     * @param array<string, array{flag: string, urls: array<int, array{name: string, url: string}>}>       $incoming
     *
     * @return array<int, array<string, mixed>>|null
     */
    private function mergeSources(array $existing, array $incoming, int $urlrole): ?array
    {
        $changed = false;
        $result  = $existing;

        foreach ($incoming as $flag => $group) {
            $position = null;
            foreach ($result as $index => $source) {
                if ($source['flag'] === $flag) {
                    $position = $index;

                    break;
                }
            }

            if ($position === null) {
                $result[] = ['flag' => $flag, 'urls' => $group['urls']];
                $changed  = true;

                continue;
            }

            $old = array_map(static fn (array $u): array => ['name' => $u['name'], 'url' => $u['url']], $result[$position]['urls']);
            $new = $group['urls'];
            if ($urlrole === 1) {
                $seen = [];
                $new  = [];
                foreach (array_merge($old, $group['urls']) as $url) {
                    $key = $url['name'] . "\0" . $url['url'];
                    if (isset($seen[$key])) {
                        continue;
                    }
                    $seen[$key] = true;
                    $new[]      = $url;
                }
            }

            if ($new !== $old) {
                $result[$position]['urls'] = $new;
                $changed                   = true;
            }
        }

        return $changed ? $result : null;
    }

    /**
     * v10 `:718-724`：`$$$` 分隔的剧情名与剧情内容，按位置配对。
     *
     * @return array<int, array{name: string, detail: string}>
     */
    private function parsePlots(string $rawNames, string $rawDetails): array
    {
        $rawNames = trim($rawNames, '$');
        if ($rawNames === '') {
            return [];
        }

        $details = explode('$$$', trim($rawDetails, '$'));
        $plots   = [];
        foreach (explode('$$$', $rawNames) as $index => $name) {
            $plots[] = ['name' => trim($name), 'detail' => $details[$index] ?? ''];
        }

        return $plots;
    }

    /**
     * @param array<string, mixed>  $collect
     * @param array<string, string> $item
     *
     * @return array<string, mixed>
     */
    private function buildVodCreatePayload(array $collect, array $item, int $localTypeId, ?int $year): array
    {
        $payload = [
            'type_id' => $localTypeId,
            'name'    => trim($item['name']),
            'year'    => $year ?? 0,
            'area'    => $item['area'],
            'lang'    => $item['lang'],
            'content' => $item['content'],
            'pic'     => $item['pic'],
            'remarks' => $item['remarks'],
        ];

        $payload['persons'] = [
            'actor'    => $this->splitList($item['actor']),
            'director' => $this->splitList($item['director']),
            'writer'   => $this->splitList($item['writer'] ?? ''),
            'behind'   => $this->splitList($item['behind'] ?? ''),
        ];

        $payload['play_sources'] = array_values($this->incomingGroups($item, 'play', $collect, true));
        $down                    = array_values($this->incomingGroups($item, 'down', $collect, true));
        if ($down !== []) {
            $payload['down_sources'] = $down;
        }

        foreach (['sub', 'version', 'state', 'blurb', 'tv', 'weekday'] as $key) {
            $value = trim($item[$key] ?? '');
            if ($this->filled($value)) {
                $payload[$key] = $value;
            }
        }

        // v10 `:698-700`：连载数/总集数/是否完结在入库前都先 `intval`。
        $serial = (int) ($item['serial'] ?? '');
        if ($serial > 0) {
            $payload['serial'] = (string) $serial;
        }
        $total = (int) ($item['total'] ?? '');
        if ($total > 0) {
            $payload['total'] = min($total, 16777215);
        }
        if (trim($item['isend'] ?? '') !== '') {
            $payload['is_end'] = (int) $item['isend'] !== 0 ? 1 : 0;
        }
        $doubanId = (int) ($item['douban_id'] ?? 0);
        if ($doubanId > 0) {
            $payload['douban_id'] = min($doubanId, 4294967295);
        }

        $tags = $this->splitList($item['tag'] ?? '');
        if ($tags !== []) {
            $payload['tags'] = $tags;
        }
        $classes = $this->splitList($item['class'] ?? '');
        if ($classes !== []) {
            $payload['classes'] = $classes;
        }
        $plots = $this->parsePlots($item['plot_name'] ?? '', $item['plot_detail'] ?? '');
        if ($plots !== []) {
            $payload['plots'] = $plots;
        }

        return $this->withExtendedFields($payload, $item, self::EXTENDED_STRING['vod'], self::EXTENDED_INT['vod']);
    }

    /**
     * 条目里带了才写的建档字段（：v10 `api.php/receive` 把请求里的全部 `<t>_*` 写进新行；资源站采集的
     * `CollectSourceClient::normalizeJsonItem()` 不产出这些键，对采集无影响）。条目键 => 写入键。
     *
     * @var array<string, array<string, string>>
     */
    private const EXTENDED_STRING = [
        'vod' => [
            'en'    => 'en', 'letter' => 'letter', 'color' => 'color', 'jumpurl' => 'jump_url', 'pubdate' => 'pubdate', 'duration' => 'duration',
            'reurl' => 'reurl', 'author' => 'author', 'pic_thumb' => 'pic_thumb', 'pic_slide' => 'pic_slide', 'douban_score' => 'douban_score',
        ],
        'art'   => ['en' => 'en', 'letter' => 'letter', 'color' => 'color', 'jumpurl' => 'jump_url', 'sub' => 'sub', 'pic_thumb' => 'pic_thumb', 'pic_slide' => 'pic_slide'],
        'manga' => [
            'en'     => 'en', 'letter' => 'letter', 'color' => 'color', 'jumpurl' => 'jump_url', 'sub' => 'sub', 'author' => 'author', 'blurb' => 'blurb',
            'serial' => 'serial', 'from' => 'source_name', 'pic_thumb' => 'pic_thumb', 'pic_slide' => 'pic_slide',
        ],
    ];

    /**
     * 同上，整数字段（v10 入库前 `intval`）。
     *
     * @var array<string, array<string, string>>
     */
    private const EXTENDED_INT = [
        'vod' => [
            'level'       => 'level', 'lock' => 'is_locked', 'copyright' => 'copyright', 'points' => 'points', 'points_play' => 'points_play',
            'points_down' => 'points_down', 'trysee' => 'try_see',
        ],
        'art'   => ['level' => 'level', 'lock' => 'is_locked', 'points' => 'points', 'points_detail' => 'points_detail'],
        'manga' => [
            'level' => 'level', 'lock' => 'is_locked', 'points' => 'points', 'points_detail' => 'points_detail', 'total' => 'total', 'age_rating' => 'age_rating',
        ],
    ];

    /**
     * @param array<string, mixed>  $payload
     * @param array<string, string> $item
     * @param array<string, string> $strings
     * @param array<string, string> $ints
     *
     * @return array<string, mixed>
     */
    private function withExtendedFields(array $payload, array $item, array $strings, array $ints): array
    {
        foreach ($strings as $itemKey => $key) {
            $value = trim($item[$itemKey] ?? '');
            if ($value !== '') {
                $payload[$key] = $value;
            }
        }
        foreach ($ints as $itemKey => $key) {
            if (trim($item[$itemKey] ?? '') !== '') {
                $payload[$key] = max(0, (int) $item[$itemKey]);
            }
        }

        return $payload;
    }

    /**
     * @param array<string, string> $item
     *
     * @return array<string, mixed>
     */
    private function buildArtCreatePayload(array $item, int $localTypeId): array
    {
        $payload = [
            'type_id' => $localTypeId,
            'name'    => trim($item['name']),
            'remarks' => $item['remarks'],
            'pic'     => $item['pic'],
            'pages'   => $this->artPages($item),
        ];

        foreach (['author' => 'author', 'from' => 'source_name', 'blurb' => 'blurb'] as $itemKey => $key) {
            $value = trim($item[$itemKey] ?? '');
            if ($this->filled($value)) {
                $payload[$key] = $value;
            }
        }
        $tags = $this->splitList($item['tag'] ?? '');
        if ($tags !== []) {
            $payload['tags'] = $tags;
        }
        $classes = $this->splitList($item['class'] ?? '');
        if ($classes !== []) {
            $payload['classes'] = $classes;
        }

        return $this->withExtendedFields($payload, $item, self::EXTENDED_STRING['art'], self::EXTENDED_INT['art']);
    }

    /**
     * 文章分页（v10 `art_title`/`art_note`/`art_content` 是 `$$$` 分隔的逐页串，原样入库即多页，）：按正文 `$$$` 切页，
     * 标题与备注逐页对应；没带 `title` 时第 1 页标题用文章名（v11 页标题必填），其余页空。
     *
     * @param array<string, string> $item
     *
     * @return array<int, array{title: string, note: string, content: string}>
     */
    private function artPages(array $item): array
    {
        $contents = explode('$$$', $item['content']);
        $titles   = isset($item['title']) && trim($item['title']) !== '' ? explode('$$$', $item['title']) : [trim($item['name'])];
        $notes    = isset($item['note'])  && trim($item['note'])  !== '' ? explode('$$$', $item['note']) : [$item['remarks']];

        $pages = [];
        foreach ($contents as $index => $content) {
            $pages[] = ['title' => trim($titles[$index] ?? ''), 'note' => trim($notes[$index] ?? ''), 'content' => $content];
        }

        return $pages;
    }

    /**
     * @param array<string, string> $item
     *
     * @return array<string, mixed>
     */
    private function buildMangaCreatePayload(array $item, int $localTypeId): array
    {
        $payload = [
            'type_id'         => $localTypeId,
            'name'            => trim($item['name']),
            'remarks'         => $item['remarks'],
            'chapter_sources' => $this->parseMangaSources($item),
            'content'         => $item['content'],
            'pic'             => $item['pic'],
        ];
        $tags = $this->splitList($item['tag'] ?? '');
        if ($tags !== []) {
            $payload['tags'] = $tags;
        }
        $classes = $this->splitList($item['class'] ?? '');
        if ($classes !== []) {
            $payload['classes'] = $classes;
        }

        return $this->withExtendedFields($payload, $item, self::EXTENDED_STRING['manga'], self::EXTENDED_INT['manga']);
    }

    /**
     * @param array<string, string> $item
     *
     * @return array<int, array{sid: int, name: string, chapters: array<int, array{nid: int, name: string, url: string, pages: array<int, string>}>}>
     */
    private function parseMangaSources(array $item): array
    {
        $from = trim((string) ($item['play_from'] ?? ''));
        if (PlayListCodec::phpEmpty($from)) {
            return [];
        }

        $names  = str_contains($from, '$$$') ? explode('$$$', $from) : explode(',', $from);
        $groups = PlayListCodec::splitGroups((string) ($item['play_url'] ?? ''));
        $result = [];
        $seen   = [];
        foreach ($names as $index => $name) {
            $name = trim($name);
            if ($name === '' || isset($seen[$name])) {
                continue;
            }
            $episodes = PlayListCodec::parseEpisodes($groups[$index] ?? '')['episodes'];
            $result[] = [
                'sid'      => count($result) + 1,
                'name'     => $name,
                'chapters' => array_map(static function (array $episode): array {
                    $pages = self::splitChapterPages($episode['url']);

                    return [
                        'nid' => $episode['nid'], 'name' => $episode['name'], 'url' => $pages === [] ? $episode['url'] : '', 'pages' => $pages,
                    ];
                }, $episodes),
            ];
            $seen[$name] = true;
        }

        return $result;
    }

    /**
     * ：资源站的「一话多图」把一话的全部图片地址用逗号拼在 `名称$地址` 的地址位置。v11 把 v10 的长文本拆成
     * `manga_chapter.url`（章节地址，≤1024）与 `pages`（图片清单），所以多图要进 `pages`、`url` 留空，否则整串超 1024 被
     * 校验拒绝、整站 `validation_failed`。
     *
     * 只有「逗号分隔出 ≥2 段，且每段都像地址（带协议，或以 `/` 开头）」才拆；单个地址（含 URL 里恰好有逗号的查询串，
     * 如 `http://x/a?b=1,2`，第二段 `2` 不像地址）原样留在 `url`，保持既有行为。
     *
     * @return array<int, string> 拆出的图片地址；不满足条件返回空数组（调用方按单地址处理）
     */
    private static function splitChapterPages(string $url): array
    {
        $parts = array_values(array_filter(array_map('trim', explode(',', $url)), static fn (string $part): bool => $part !== ''));
        if (count($parts) < 2) {
            return [];
        }
        foreach ($parts as $part) {
            if (preg_match('~^(?:[A-Za-z][A-Za-z0-9+.\-]*:|/)~', $part) !== 1) {
                return [];
            }
        }

        return $parts;
    }

    /**
     * v10 `:3095-3103`：只追加本站没有的来源，已有来源原样保留。`null` = 没有新来源。
     *
     * @param array<int, array<string, mixed>> $existingSources
     * @param array<string, string>            $item
     *
     * @return array<int, array<string, mixed>>|null
     */
    private function mergeMangaSources(array $existingSources, array $item): ?array
    {
        $incoming = $this->parseMangaSources($item);
        $names    = [];
        $maxSid   = 0;
        foreach ($existingSources as $source) {
            $names[(string) $source['name']] = true;
            $maxSid                          = max($maxSid, (int) $source['sid']);
        }

        $changed = false;
        foreach ($incoming as $source) {
            if (isset($names[$source['name']])) {
                continue;
            }
            $source['sid']          = ++$maxSid;
            $existingSources[]      = $source;
            $names[$source['name']] = true;
            $changed                = true;
        }

        return $changed ? $existingSources : null;
    }

    private function tableFor(int $mid): string
    {
        return match ($mid) {
            self::MID_VOD   => 'vod',
            self::MID_ART   => 'art',
            self::MID_MANGA => 'manga',
            default         => throw new \RuntimeException('不支持的 mid: ' . $mid),
        };
    }

    /**
     * @param array<string, mixed> $row `collect` 表原始行
     *
     * @return array<string, mixed>
     */
    private function decodeCollect(array $row): array
    {
        return [
            'id'          => (int) $row['id'],
            'mid'         => (int) $row['mid'],
            'filter'      => (int) $row['filter'],
            'filter_from' => array_values((array) json_decode((string) $row['filter_from'], true)),
            'filter_year' => array_map('intval', (array) json_decode((string) $row['filter_year'], true)),
            'opt'         => (int) $row['opt'],
            'binding'     => (array) json_decode((string) $row['binding'], true),
            'inrule'      => array_values((array) json_decode((string) ($row['inrule'] ?? '[]'), true)),
            'uprule'      => array_values((array) json_decode((string) ($row['uprule'] ?? '[]'), true)),
            'urlrole'     => (int) ($row['urlrole'] ?? 0),
        ];
    }

    /**
     * ：伪原创（名称 / 正文 / 播放器标识 / 地区 / 语言）与分类词合并，对应 v10 `Collect.php:746-765`。开关与词表来自 `collect` scope 的
     * `*_vod` / `*_art` 键；漫画 v10 不做加工。条目里的键缺失时按空串处理。
     *
     * @param array<string, string> $item
     * @param array<string, mixed>  $config `ConfigService::get('collect')`
     *
     * @return array<string, string>
     */
    private function applyContentProcessing(int $mid, array $item, array $config): array
    {
        if ($mid === self::MID_MANGA) {
            return $item;
        }

        $suffix = $mid === self::MID_VOD ? 'vod' : 'art';

        if ($mid === self::MID_VOD) {
            $item['class'] = PseudoOriginalFilter::mergeClass((string) ($item['class'] ?? ''), (string) ($item['remote_type_name'] ?? ''), (bool) $config['class_filter_vod']);

            if ($config['psename_vod']) {
                $item['name'] = PseudoOriginalFilter::replace(PseudoOriginalFilter::explainPairs((string) $config['namewords_vod']), $item['name']);
            }
        }

        if ($config['psernd_' . $suffix]) {
            $item['content'] = PseudoOriginalFilter::insertRandom(
                PseudoOriginalFilter::explainWords((string) $config['words_' . $suffix]),
                (string) $item['content'],
                fn (int $min, int $max): int => $this->randomizer->between($min, $max),
            );
        }
        if ($config['psesyn_' . $suffix]) {
            $item['content'] = PseudoOriginalFilter::replace(PseudoOriginalFilter::explainPairs((string) $config['thesaurus_' . $suffix]), (string) $item['content']);
        }

        if ($mid === self::MID_VOD) {
            foreach (['pseplayer' => ['playerwords', 'play_from'], 'psearea' => ['areawords', 'area'], 'pselang' => ['langwords', 'lang']] as $switch => [$words, $key]) {
                if ($config[$switch . '_vod']) {
                    $item[$key] = PseudoOriginalFilter::replace(PseudoOriginalFilter::explainPairs((string) $config[$words . '_vod']), (string) ($item[$key] ?? ''));
                }
            }
        }

        return $item;
    }

    /**
     * ：新增成功后给计数列写随机初始值（v10 `Collect.php:728-744`、`:1493-1509`）。只作用于本次刚插入的行，直接 `update` 计数列
     * （内容 Service 的创建入参白名单不含计数列）。`hits_*` 四个值各自独立取值；`up` / `down` 各自独立；`score` 三列按 v10 公式
     * （`score_num` ∈ [1,1000]，`score_all = score_num × [1,10]`，`score = round(score_all / score_num, 1)`）。起止任一为 0 时不写。
     *
     * @param array<string, mixed> $config `ConfigService::get('collect')`
     */
    private function applyInitialCounters(int $mid, int $id, array $config): void
    {
        if ($mid === self::MID_MANGA) {
            return;
        }

        $suffix  = $mid === self::MID_VOD ? 'vod' : 'art';
        $columns = [];

        $hitsStart = (int) $config['hits_start_' . $suffix];
        $hitsEnd   = (int) $config['hits_end_' . $suffix];
        if ($hitsStart > 0 && $hitsEnd > 0) {
            foreach (['hits', 'hits_day', 'hits_week', 'hits_month'] as $column) {
                $columns[$column] = $this->randomizer->between($hitsStart, $hitsEnd);
            }
        }

        $updownStart = (int) $config['updown_start_' . $suffix];
        $updownEnd   = (int) $config['updown_end_' . $suffix];
        if ($updownStart > 0 && $updownEnd > 0) {
            $columns['up']   = $this->randomizer->between($updownStart, $updownEnd);
            $columns['down'] = $this->randomizer->between($updownStart, $updownEnd);
        }

        if ($config['score_' . $suffix]) {
            $num                  = $this->randomizer->between(1, 1000);
            $all                  = $num * $this->randomizer->between(1, 10);
            $columns['score_num'] = $num;
            $columns['score_all'] = $all;
            $columns['score']     = round($all / $num, 1);
        }

        Db::name($this->tableFor($mid))->where('id', $id)->update($columns);
    }
}
