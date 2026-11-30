<?php

declare(strict_types=1);

namespace app\common\service\provide;

use app\common\service\collect\PlayListCodec;
use app\common\service\ConfigService;
use app\common\service\legacyapi\LegacyContentRows;
use app\common\service\legacyapi\LegacyLang;
use app\common\service\VodCounterService;
use app\common\util\CacheKey;
use app\common\util\ClientIp;
use app\common\util\Clock;
use app\common\util\ImageProtocol;
use app\common\util\InstallDir;
use app\common\util\LegacyDataFilterParser;
use app\common\util\LegacyDomainAuth;
use app\common\util\LegacyFilterTags;
use app\common\util\LegacyUploadUrl;
use app\Request;
use think\facade\Db;
use think\Response;

/**
 * `api.php/provide/{vod|art|actor|role|website|manga}` 旧入口协议兼容
 * （阶段 19L「v10 旧入口兼容」计划批次二，设计文档
 *  §2.2/§3.2/§3.2.1）。
 *
 * 与 `app\common\service\provide\ProvideService`（`/api/provide/*`，v11
 * 原生协议）是两个独立的实现，**不共享代码，只共享同一批底层数据表**：
 * 两者的信封形状（扁平 code/msg/list/class vs 统一 status/data/items/
 * pagination）、字段集合（整行原始列 vs 手选字段）、鉴权模型（v10 IP 白名单
 * vs v11 bearer token）、支持的过滤参数（isend/year/sort_direction/from 等
 * vs t/ids/h/wd）全部不同——这不是"重复业务逻辑"，是两套结构性不同的对外协议
 * 各自独立成立（设计 §2.2 已逐项核实差距是结构性的，不是字段改名能修完的）。
 * `ProvideService`/`ProvideXmlRenderer` 本身不做任何改动，`/api/provide/*`
 * 的既有行为不受影响（回归见 `tests/Feature/ApiProvideHttpTest.php`）。
 *
 * **字段集合**：rich 模式下输出该内容类型表的全部原始列（等价 v10 `field='*'`），列名按 v10 字段名规则映射
 * （多数是 `'<type>_' + v11 列名`，少数字段 v11 已改名，见各 `format*()`）。rich 判定照 v10：vod 是
 * `ac=videolist|detail`，其余五种只认 `ac=detail`（`videolist` 走列表字段 + `class`，）。
 * v11 拆进关联表的 `*_tag`/`*_class`/`*_rel_*`、漫画 `manga_chapter_from`/`manga_chapter_url` 整批经
 * {@see LegacyContentRows} 还原。
 *
 * **输出过滤**：整段输出经 {@see LegacyFilterTags}（v10 `mac_filter_tags()`），在写缓存之前。
 *
 * **状态**：不硬编码 `status=1`，由 `legacy.datafilter_<t>` 决定（出厂 `status=1`，同 v10 `<t>_status=1`）；
 * `class` 不过滤停用分类（v10 `type_list` 缓存不按状态过滤，）。
 *
 * **不支持的 v10 参数**：`isend`/`year`/`sort_direction`/`from`
 * 四个过滤/行为请求参数，v10 源码（`application/api/
 * controller/Provide.php`）逐个核对后确认**只有 `vod()` 方法实现**，
 * `art()`/`actor()`/`role()`/`website()`/`manga()` 五个方法均未读取这些
 * `$this->_param` 键——因此本类只在 `type=vod` 时支持它们，其余五种类型
 * 传入这些参数一律被忽略，这是照抄 v10 真实行为，不是遗漏。
 *
 * **与 v10 的偏离**：
 * 1. 分类白名单读 `legacy.typefilter_<t>`（不再读原生 `provide.type_ids_*`）。v10 `Provide.php`：
 *    vod `48-56`、manga `694-702` 先无条件 `type_id IN 白名单` 再处理 `t`；art `369-372`、
 *    actor `481-484`、website `874-877` **没有**无条件收窄，白名单只影响 `class` 分类列表和
 *    「`t` 是否生效」；role 无分类维度。`t` 是否命中白名单 v10 用 `strpos($typefilter, $t)`
 *    子串匹配（白名单 `10,21` 时 `t=1` 也命中），本类保留精确匹配（判据 4：只在传白名单之外的
 *    非正常 `t` 时才有差别；原设计文档 12.2 节把「谁用 `in_array`、谁用 `strpos`」写反了，以此处为准）。
 * 2. 每页条数读 `legacy.pagesize_<t>`；只有 vod、manga 允许请求参数 `pagesize`（`min(请求值, 100)`），
 *    art/actor/role/website 忽略请求参数（v10 `118-121,401,512,624,905,721-724`）。
 * 3. `h`（按更新时间过滤）：`updated_at > 下界 且 < 明天零点`，下界 vod/manga 是 `now - h 小时`，
 *    art/actor/role/website 是那一时刻所在日的零点（v10 `Provide.php:63,377,488,600,705,881`，）。
 * 4. `from`（按播放分组过滤）：持久配置 `legacy.from_vod`（镜像 v10
 *    `api.vod.from`）非空时恒定生效、请求参数被完全忽略；为空时请求参数
 *    （长度 ≥2）在本次请求内临时生效（不写回持久配置）——精确复刻 v10
 *    `application/api/controller/Provide.php:96-97` 的优先级语义（见
 *    `ConfigService` 里 `from_vod` 键的类文档，算法见 `resolveFromOverride()`）。
 *    `from` 生效时的整行排除（v10 `WHERE vod_play_from LIKE '%<flag>%'`）
 *    已在阶段 19L 批次三补上，见 `vodIdsMatchingFrom()`——批次二遗留的
 *    "只做该 vod 的播放分组字段收窄、不排除整行"差距已消除。
 * 5. `vod_plot_name`/`vod_plot_detail`：按 `vod_plot` 表 `nid` 升序取
 *    `name`/`detail` 列 `$$$` 拼接，对齐 v10 `mac_plot_list()`
 *    的逆运算（v10 `application/common.php:2712` 确认编码规则）。
 */
final class LegacyProvideService
{
    /** @var array<int, string> */
    private const TYPES = ['vod', 'art', 'actor', 'role', 'website', 'manga'];

    /** 分类树 mid（用于 type_name 反查与 class 字段），role 没有分类树。 */
    private const MID = ['vod' => 1, 'art' => 2, 'actor' => 8, 'website' => 11, 'manga' => 12];

    /** 请求参数 `pagesize` 的上限（v10 `min(请求值, 100)`，只对 vod、manga 生效）。 */
    private const MAX_REQUEST_PAGE_SIZE = 100;

    /** 无条件用分类白名单收窄列表的类型（v10 `Provide.php:48-56,694-702`）；art、actor、website 只在带 `t` 时参与。 */
    private const WHITELIST_NARROWS_LIST = ['vod', 'manga'];

    /** `h` 下界取精确时刻的类型（v10 `Provide.php:63,705`）；其余取那一天零点（`:377,488,600,881`）。 */
    private const H_EXACT_HOUR = ['vod', 'manga'];

    /**
     * rich 模式经 {@see LegacyContentRows} 从关联表还原的 v10 列；`manga_chapter_from` 列表模式也输出，单独处理。
     *
     * @var array<string, list<string>>
     */
    private const RELATION_COLUMNS = [
        'vod'     => ['vod_tag', 'vod_class', 'vod_rel_vod', 'vod_rel_art'],
        'art'     => ['art_tag', 'art_class', 'art_rel_art', 'art_rel_vod'],
        'actor'   => ['actor_tag', 'actor_class'],
        'website' => ['website_tag', 'website_class'],
        'manga'   => ['manga_tag', 'manga_class', 'manga_rel_manga', 'manga_rel_vod', 'manga_chapter_url'],
    ];

    public function __construct(
        private readonly ConfigService $configService,
        private readonly VodCounterService $vodCounterService,
        private readonly CacheKey $cacheKey,
        private readonly LegacyContentRows $contentRows,
        private readonly Clock $clock,
    ) {
    }

    public function handle(string $type, Request $request): Response
    {
        if (!in_array($type, self::TYPES, true)) {
            return $this->plainText('closed', 404);
        }

        $query = (array) $request->get();
        $cfg   = $this->configService->get('legacy');

        // 判断顺序照 v10：先看 status（总开关），再看 charge/auth（IP 白
        // 名单）。两者是不同的排障信息，颠倒顺序会把"功能没开"误报成
        // "你没权限"（设计 §3.2「开关与鉴权判断顺序」）。
        if (!(bool) $cfg['provide_status_' . $type]) {
            return $this->plainText('closed');
        }

        if ((bool) $cfg['provide_charge_' . $type]) {
            $ip = ClientIp::resolve($request);
            if (!self::isDomainAuthorized($ip, (string) $cfg['provide_auth_' . $type])) {
                return $this->plainText(LegacyLang::t('api/auth_err'));
            }
        }

        // ：v10 `Provide.php:40-43,138-141` 等：`api.<t>.cachetime` 秒 > 0 时按全部请求参数缓存整段输出，
        // 内容修改不失效；开关与授权在读缓存之前判断（同 v10 顺序）。
        $cacheTime = (int) $cfg['cachetime_' . $type];
        $cacheKey  = $cacheTime > 0 ? $this->cacheKey->make('legacy_provide', '_', $type . ':' . md5(http_build_query($query))) : null;
        $output    = $cacheKey !== null ? $this->cacheKey->get($cacheKey) : null;
        if (!is_array($output) || !isset($output[0], $output[1])) {
            $output = $this->render($type, $query, $cfg);
            if ($cacheKey !== null) {
                $this->cacheKey->put($cacheKey, $output, $cacheTime);
            }
        }

        // v10 `Provide.php:144-150`（在缓存块之外，缓存命中也计数）：配置 `api.vod.detail_inc_hits` 开启（出厂开）时，
        // `ac=detail` 且 `ids` 是单个纯数字 id 就给影片点击加 1，不看请求参数、不看影片是否存在或启用。
        if ($type === 'vod' && ($query['ac'] ?? '') === 'detail' && (bool) $cfg['detail_inc_hits'] && isset($query['ids']) && is_string($query['ids']) && ctype_digit($query['ids'])) {
            $this->vodCounterService->hitTotal((int) $query['ids']);
        }

        return $output[0] === 'xml' ? Response::create($output[1], 'xml') : Response::create($output[1], 'json');
    }

    /**
     * 查库并按 v10 格式输出（`xml` 时为 XML 字符串，否则为 JSON 数组）。
     *
     * @param array<string, mixed> $query
     * @param array<string, mixed> $cfg
     *
     * @return array{0: string, 1: mixed}
     */
    private function render(string $type, array $query, array $cfg): array
    {
        $ac      = (string) ($query['ac'] ?? '');
        $rich    = $type === 'vod' ? in_array($ac, ['videolist', 'detail'], true) : $ac === 'detail';
        $page    = max(1, (int) ($query['pg'] ?? 1));
        $perPage = $this->resolvePageSize($type, $cfg, $query['pagesize'] ?? null);

        $whitelist = $this->typeWhitelist($type);

        /** @var \think\db\Query $sqlQuery */
        $sqlQuery = Db::name($type);
        // `actor`/`role`/`website` 三张表没有 `recycled_at` 列（v11 schema
        // 迁移文件核实：只有 `vod`/`art`/`manga` 有回收站语义），无条件加
        // 这个 WHERE 条件会对前三种类型直接报"未知列"SQL 错误。
        if (in_array($type, ['vod', 'art', 'manga'], true)) {
            $sqlQuery->whereNull('recycled_at');
        }

        if ($whitelist !== [] && in_array($type, self::WHITELIST_NARROWS_LIST, true)) {
            $sqlQuery->whereIn('type_id', $whitelist);
        }

        if (!empty($query['ids']) && is_string($query['ids'])) {
            $ids = [];
            foreach (explode(',', $query['ids']) as $idText) {
                if (ctype_digit(trim($idText))) {
                    $ids[] = (int) trim($idText);
                }
            }
            if ($ids !== []) {
                $sqlQuery->whereIn('id', $ids);
            }
        }

        if ($type !== 'role' && !empty($query['t'])) {
            $t = (int) $query['t'];
            if ($whitelist === [] || in_array($t, $whitelist, true)) {
                $sqlQuery->where('type_id', $t);
            }
        }

        if (!empty($query['h']) && ctype_digit((string) $query['h'])) {
            $now   = (int) $this->clock->now();
            $since = $now - (int) $query['h'] * 3600;
            // 照 v10：`> 下界 且 < 明天零点`；下界 vod/manga 是精确时刻，其余四种是那一天零点。
            $lower = in_array($type, self::H_EXACT_HOUR, true) ? date('Y-m-d H:i:s', $since) : date('Y-m-d 00:00:00', $since);
            $sqlQuery->whereTime('updated_at', '>', $lower);
            $sqlQuery->whereTime('updated_at', '<', date('Y-m-d 00:00:00', (int) strtotime('+1 day', $now)));
        }

        if (!empty($query['wd']) && is_string($query['wd'])) {
            $sqlQuery->where('name', 'like', '%' . $query['wd'] . '%');
        }

        if ($type === 'vod') {
            $this->applyVodOnlyFilters($sqlQuery, $query);
        }

        // `from`（按播放分组过滤）持久默认值优先于请求参数，算法见下方
        // `resolveFromOverride()`。第 12.5 节记录过的剩余差距在本批次补齐：
        // v10 `from` 生效时还会用 `WHERE vod_play_from LIKE '%<flag>%'`
        // 整体收窄"哪些 vod 会出现在结果集里"——完全没有匹配来源的 vod
        // 整行排除，不只是"该 vod 的播放分组字段收窄为空"。v11 `vod_play_
        // from` 是运行时从 `vod_play_source` 关联表现算的（不是 vod 主表
        // 的物理列），因此这里改用"先从 `vod_play_source` 按 `flag` 模糊
        // 匹配找出命中的 `vod_id` 集合，再 `whereIn('id', ...)`"取代 v10
        // 直接对主表列 `LIKE` 的写法，效果等价（同一批命中的 vod），SQL
        // 形态不同是因为两边表结构本来就不同，不是行为偏离。
        $fromOverride = $type === 'vod' ? $this->resolveFromOverride($cfg, $query) : '';
        if ($type === 'vod') {
            $query['from'] = $fromOverride;
            if ($fromOverride !== '') {
                $matchingVodIds = $this->vodIdsMatchingFrom($fromOverride);
                if ($matchingVodIds === []) {
                    // 没有任何 vod 命中——用恒假条件排除全部结果，不用
                    // `whereIn('id', [])`（是否等价于"无结果"取决于查询
                    // 构造器对空数组的处理，这里不依赖那个隐式行为）。
                    $sqlQuery->whereRaw('1 = 0');
                } else {
                    $sqlQuery->whereIn('id', $matchingVodIds);
                }
            }
        }

        $datafilterExpr = trim((string) $cfg['datafilter_' . $type]);
        if ($datafilterExpr !== '') {
            /** @var \think\db\Query $columnQuery */
            $columnQuery = Db::name($type);
            $columns     = $columnQuery->getTableFields();
            $parser      = new LegacyDataFilterParser($columns);
            $parser->applyTo($sqlQuery, $parser->parse($datafilterExpr));
        }

        $direction = $type === 'vod' && isset($query['sort_direction']) && strtolower((string) $query['sort_direction']) === 'asc'
            ? 'asc'
            : 'desc';
        $sqlQuery->order('updated_at', $direction)->order('id', $direction);

        $total = (clone $sqlQuery)->count();
        $rows  = $sqlQuery->page($page, $perPage)->select()->toArray();

        $mid     = self::MID[$type] ?? null;
        $typeMap = $mid !== null ? self::typeNames($mid) : [];

        // `$fromOverride`/`$query['from']` 已在 WHERE 构造阶段算出并生效
        // （见上方"整行排除"注释），这里直接复用，不重复计算。

        $items = array_map(
            fn (array $row): array => $this->formatRow($type, $row, $rich, $typeMap, $query),
            $rows,
        );
        $items = $this->fillRelationColumns($type, $rich, $rows, $items);

        $classList = [];
        if (!$rich) {
            $classList = $mid !== null ? $this->classList($mid, $whitelist) : [];
            // role 没有分类树，`class` 恒为空数组（v10 role() 的 class 分支
            // 从未真正填充过 $class，`application/api/controller/Provide.php:
            // 650-655` 确认，属于 v10 自身既有行为，照抄）。
        }

        if (($query['at'] ?? '') === 'xml' && in_array($type, ['vod', 'manga'], true)) {
            return ['xml', LegacyFilterTags::apply(LegacyProvideXmlRenderer::render($type, $rich, $items, $page, $perPage, $total, $classList, $fromOverride))];
        }

        $payload = [
            'code'      => 1,
            'msg'       => '',
            'page'      => $page,
            'pagecount' => $perPage > 0 ? (int) ceil($total / $perPage) : 0,
            'limit'     => $perPage,
            'total'     => $total,
            'list'      => $items,
        ];

        if (!$rich) {
            $payload['class'] = $classList;
        }

        // 传原始数组、走框架的 Json 响应类型（默认 `JSON_UNESCAPED_UNICODE`，
        // 与 v10 `json_encode($res, JSON_UNESCAPED_UNICODE)` 的编码选项一致，
        // 不额外加 `JSON_UNESCAPED_SLASHES`——v10 没加，本类不擅自"改进"）。
        // 不能自己先 `json_encode()` 再传字符串给 `Response::create(...,
        // 'json')`：`think\response\Json::output()` 会对传入值再编码一次，
        // 字符串会被当成"需要编码的数据"整体加上引号，变成双重编码。
        return ['json', LegacyFilterTags::apply($payload)];
    }

    /**
     * 把 {@see RELATION_COLUMNS}（rich）与 `manga_chapter_from`（两种模式）整批从关联表还原后覆盖占位值。
     *
     * @param array<int, array<string, mixed>> $rows
     * @param array<int, array<string, mixed>> $items
     *
     * @return array<int, array<string, mixed>>
     */
    private function fillRelationColumns(string $type, bool $rich, array $rows, array $items): array
    {
        $columns = $rich ? (self::RELATION_COLUMNS[$type] ?? []) : [];
        if ($type === 'manga') {
            $columns[] = 'manga_chapter_from';
        }
        if ($columns === [] || $rows === []) {
            return $items;
        }

        $values = $this->contentRows->rows($type, $rows, $columns);
        foreach ($items as $index => $item) {
            foreach ($columns as $column) {
                $items[$index][$column] = (string) $values[$index][$column];
            }
        }

        return $items;
    }

    /**
     * `isend`/`year`/`sort_direction`/`from` 四个过滤参数，v10 源码确认
     * 只有 `vod()` 方法实现（类文档「不支持的 v10 参数」已说明）。
     *
     * @param array<string, mixed> $query
     */
    private function applyVodOnlyFilters(\think\db\Query $sqlQuery, array $query): void
    {
        if (isset($query['isend'])) {
            $sqlQuery->where('is_end', ((string) $query['isend']) === '1' ? 1 : 0);
        }

        if (!empty($query['year'])) {
            $raw = trim((string) $query['year']);
            if (strlen($raw) === 4 && ctype_digit($raw)) {
                $sqlQuery->where('year', (int) $raw);
            } elseif (strlen($raw) === 9 && $raw[4] === '-') {
                $start = (int) substr($raw, 0, 4);
                $end   = (int) substr($raw, 5, 4);
                if ($start > $end) {
                    [$start, $end] = [$end, $start];
                }
                $start = max($start, 1900);
                $end   = min($end, (int) date('Y') + 3);
                if ($start <= $end) {
                    $sqlQuery->whereBetween('year', [$start, $end]);
                }
            }
        }
        // `sort_direction` 影响的是排序方向，在 handle() 里统一处理（排序
        // 子句需要在全部 WHERE 条件确定之后、紧邻 select() 之前追加，放在
        // 这里会被 handle() 后续的 order() 调用覆盖）。
    }

    /**
     * 每页条数（v10 `Provide.php:118-121,401,512,624,905,721-724`）：默认取 `legacy.pagesize_<t>`；
     * 只有 vod、manga 允许请求参数 `pagesize`（正整数时取 `min(请求值, 100)`），其余四种类型忽略请求参数。
     *
     * @param array<string, mixed> $cfg `legacy` scope
     */
    private function resolvePageSize(string $type, array $cfg, mixed $raw): int
    {
        $configured = max(1, (int) ($cfg['pagesize_' . $type] ?? 20));

        if (!in_array($type, ['vod', 'manga'], true)) {
            return $configured;
        }

        $requested = is_string($raw) || is_int($raw) ? (int) $raw : 0;

        return $requested > 0 ? min($requested, self::MAX_REQUEST_PAGE_SIZE) : $configured;
    }

    /**
     * 分类白名单：读旧入口自己的 `legacy.typefilter_<t>`（镜像 v10 `api.<t>.typefilter`），不读原生
     * `provide.type_ids_*`。role 没有分类维度，恒空。
     *
     * @return array<int, int>
     */
    private function typeWhitelist(string $type): array
    {
        if ($type === 'role') {
            return [];
        }

        $cfg = $this->configService->get('legacy');
        $key = 'typefilter_' . $type;
        if (!array_key_exists($key, $cfg)) {
            return [];
        }

        /** @var array<int, string> $raw */
        $raw = (array) $cfg[$key];

        return array_values(array_map('intval', $raw));
    }

    /**
     * @return array<int, string>
     */
    private static function typeNames(int $mid): array
    {
        return Db::name('type')->where('mid', $mid)->column('name', 'id');
    }

    /**
     * @param array<int, int> $whitelist
     *
     * @return array<int, array{type_id: int, type_pid: int, type_name: string}>
     */
    private function classList(int $mid, array $whitelist): array
    {
        // v10 `type_list` 缓存不按状态过滤，停用分类同样列出。
        $rows = Db::name('type')->where('mid', $mid)->select()->toArray();
        $out  = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            if ($whitelist !== [] && !in_array($id, $whitelist, true)) {
                continue;
            }
            $out[] = ['type_id' => $id, 'type_pid' => (int) $row['pid'], 'type_name' => (string) $row['name']];
        }

        return $out;
    }

    /**
     * 阶段 19L 批次四：抽成 `app\common\util\LegacyDomainAuth`，供新的
     * `PublicApi` 网关（`LegacyUserService`/`LegacyUserPmService` 共用的
     * `api.publicapi.*` 开关）复用同一份判断，不重复实现（设计文档第 4.2
     * 节）。方法签名/行为不变，本类既有测试无需改动。
     */
    private static function isDomainAuthorized(string $ip, string $auth): bool
    {
        return LegacyDomainAuth::isAuthorized($ip, $auth);
    }

    /**
     * @param array<string, mixed> $row
     * @param array<int, string>   $typeMap
     * @param array<string, mixed> $query
     *
     * @return array<string, mixed>
     */
    private function formatRow(string $type, array $row, bool $rich, array $typeMap, array $query): array
    {
        return match ($type) {
            'vod'     => $this->formatVod($row, $rich, $typeMap, $query),
            'art'     => $this->formatArt($row, $rich, $typeMap),
            'actor'   => $this->formatActor($row, $rich, $typeMap),
            'role'    => $this->formatRole($row, $rich),
            'website' => $this->formatWebsite($row, $rich, $typeMap),
            'manga'   => $this->formatManga($row, $rich, $typeMap),
            default   => throw new \InvalidArgumentException('不支持的类型：' . $type),
        };
    }

    // --- vod ---

    /**
     * @param array<string, mixed> $row
     * @param array<int, string>   $typeMap
     * @param array<string, mixed> $query
     *
     * @return array<string, mixed>
     */
    private function formatVod(array $row, bool $rich, array $typeMap, array $query): array
    {
        $id                                  = (int) $row['id'];
        [$flags, $servers, $notes, $playUrl] = $this->buildSourceList('vod_play_source', 'vod_play_url', $id);

        $from = isset($query['from']) && is_string($query['from']) && trim($query['from']) !== '' ? trim($query['from']) : null;
        if ($from !== null) {
            [$flags, $servers, $notes, $playUrl] = $this->filterSourceListByFrom($flags, $servers, $notes, $playUrl, $from);
        }

        $item = [
            'vod_id'        => $id,
            'type_id'       => (int) $row['type_id'],
            'type_name'     => $typeMap[(int) $row['type_id']] ?? '',
            'vod_name'      => (string) $row['name'],
            'vod_en'        => (string) $row['en'],
            'vod_time'      => (string) $row['updated_at'],
            'vod_remarks'   => (string) $row['remarks'],
            'vod_play_from' => implode(',', $flags),
        ];

        if (!$rich) {
            return $item;
        }

        $item['type_id_1']          = (int) ($row['type_id_1'] ?? 0);
        $item['group_id']           = (int) ($row['group_id'] ?? 0);
        $item['vod_sub']            = (string) ($row['sub'] ?? '');
        $item['vod_status']         = (int) ($row['status'] ?? 0);
        $item['vod_audit_remark']   = (string) ($row['audit_remark'] ?? '');
        $item['vod_letter']         = (string) ($row['letter'] ?? '');
        $item['vod_color']          = (string) ($row['color'] ?? '');
        $item['vod_tag']            = ''; // fillRelationColumns()
        $item['vod_class']          = '';
        $item['vod_pic']            = $this->mainPic('vod', (string) ($row['pic'] ?? ''));
        $item['vod_pic_thumb']      = $this->absoluteUrl((string) ($row['pic_thumb'] ?? ''));
        $item['vod_pic_slide']      = $this->absoluteUrl((string) ($row['pic_slide'] ?? ''));
        $item['vod_pic_original']   = $this->absoluteUrl((string) ($row['pic_original'] ?? ''));
        $item['vod_pic_screenshot'] = self::screenshots($row['pic_screenshot'] ?? null);
        $item['vod_actor']          = implode(',', self::personNames($id, 1));
        $item['vod_director']       = implode(',', self::personNames($id, 2));
        $item['vod_writer']         = implode(',', self::personNames($id, 3));
        $item['vod_behind']         = implode(',', self::personNames($id, 4));
        $item['vod_blurb']          = (string) ($row['blurb'] ?? '');
        $item['vod_pubdate']        = (string) ($row['pubdate'] ?? '');
        $item['vod_publish_time']   = self::unixTs($row['published_at'] ?? null);
        $item['vod_total']          = (int) ($row['total'] ?? 0);
        $item['vod_serial']         = (string) ($row['serial'] ?? '');
        $item['vod_tv']             = (string) ($row['tv'] ?? '');
        $item['vod_weekday']        = (string) ($row['weekday'] ?? '');
        $item['vod_area']           = (string) ($row['area'] ?? '');
        $item['vod_lang']           = (string) ($row['lang'] ?? '');
        $item['vod_year']           = (int) ($row['year'] ?? 0);
        $item['vod_version']        = (string) ($row['version'] ?? '');
        $item['vod_state']          = (string) ($row['state'] ?? '');
        $item['vod_author']         = (string) ($row['author'] ?? '');
        $item['vod_jumpurl']        = (string) ($row['jump_url'] ?? '');
        $item['vod_tpl']            = (string) ($row['tpl'] ?? '');
        $item['vod_tpl_play']       = (string) ($row['tpl_play'] ?? '');
        $item['vod_tpl_down']       = (string) ($row['tpl_down'] ?? '');
        $item['vod_isend']          = (int) ($row['is_end'] ?? 0);
        $item['vod_lock']           = (int) ($row['is_locked'] ?? 0);
        $item['vod_level']          = (int) ($row['level'] ?? 0);
        $item['vod_copyright']      = (int) ($row['copyright'] ?? 0);
        $item['vod_points']         = (int) ($row['points'] ?? 0);
        $item['vod_points_play']    = (int) ($row['points_play'] ?? 0);
        $item['vod_points_down']    = (int) ($row['points_down'] ?? 0);
        $item['vod_hits']           = (int) ($row['hits'] ?? 0);
        $item['vod_hits_day']       = (int) ($row['hits_day'] ?? 0);
        $item['vod_hits_week']      = (int) ($row['hits_week'] ?? 0);
        $item['vod_hits_month']     = (int) ($row['hits_month'] ?? 0);
        $item['vod_duration']       = (string) ($row['duration'] ?? '');
        $item['vod_up']             = (int) ($row['up'] ?? 0);
        $item['vod_down']           = (int) ($row['down'] ?? 0);
        $item['vod_score']          = (string) ($row['score'] ?? '0.0');
        $item['vod_score_all']      = (int) ($row['score_all'] ?? 0);
        $item['vod_score_num']      = (int) ($row['score_num'] ?? 0);
        $item['vod_time_add']       = self::unixTs($row['created_at'] ?? null);
        $item['vod_time_hits']      = self::unixTs($row['hits_at'] ?? null);
        $item['vod_time_make']      = self::unixTs($row['made_at'] ?? null);
        $item['vod_recycle_time']   = self::unixTs($row['recycled_at'] ?? null);
        $item['vod_trysee']         = (int) ($row['try_see'] ?? 0);
        $item['vod_douban_id']      = (int) ($row['douban_id'] ?? 0);
        $item['vod_douban_score']   = (string) ($row['douban_score'] ?? '0.0');
        $item['vod_reurl']          = (string) ($row['reurl'] ?? '');
        $item['vod_rel_vod']        = ''; // fillRelationColumns()
        $item['vod_rel_art']        = '';
        $item['vod_pwd']            = (string) ($row['pwd'] ?? '');
        $item['vod_pwd_url']        = (string) ($row['pwd_url'] ?? '');
        $item['vod_pwd_play']       = (string) ($row['pwd_play'] ?? '');
        $item['vod_pwd_play_url']   = (string) ($row['pwd_play_url'] ?? '');
        $item['vod_pwd_down']       = (string) ($row['pwd_down'] ?? '');
        $item['vod_pwd_down_url']   = (string) ($row['pwd_down_url'] ?? '');
        $item['vod_content']        = (string) ($row['content'] ?? '');
        // v10 `field='*'` 原样输出 `$$$` 串；`from` 生效时 `vod_play_from` 用 `,` 拼、其余仍 `$$$`（`Provide.php:194-226`，）。
        $item['vod_play_from']   = $from !== null ? implode(',', $flags) : implode('$$$', $flags);
        $item['vod_play_server'] = implode('$$$', $servers);
        $item['vod_play_note']   = implode('$$$', $notes);
        $item['vod_play_url']    = $playUrl;

        [$dFlags, $dServers, $dNotes, $downUrl] = $this->buildSourceList('vod_down_source', 'vod_down_url', $id);
        $item['vod_down_from']                  = implode('$$$', $dFlags);
        $item['vod_down_server']                = implode('$$$', $dServers);
        $item['vod_down_note']                  = implode('$$$', $dNotes);
        $item['vod_down_url']                   = $downUrl;

        [$plotNames, $plotDetails] = $this->buildPlotLists($id);
        $item['vod_plot']          = (int) ($row['has_plot'] ?? 0);
        $item['vod_plot_name']     = implode('$$$', $plotNames);
        $item['vod_plot_detail']   = implode('$$$', $plotDetails);
        $item['vod_share_count']   = (int) ($row['share_count'] ?? 0);

        return $item;
    }

    /**
     * `from`（按播放分组过滤）持久默认值优先于请求参数，算法照抄 v10
     * `application/api/controller/Provide.php:96-97`：`$GLOBALS['config']
     * ['api']['vod']['from']` 只有在自身为空时才会被请求参数临时覆盖，
     * 一旦持久配置非空就恒定生效、请求参数被完全忽略。
     *
     * @param array<string, mixed> $cfg
     * @param array<string, mixed> $query
     */
    private function resolveFromOverride(array $cfg, array $query): string
    {
        $persistedFrom = trim((string) ($cfg['from_vod'] ?? ''));
        if ($persistedFrom !== '') {
            return $persistedFrom;
        }

        $requestFrom = is_string($query['from'] ?? null) ? (string) $query['from'] : '';

        return strlen($requestFrom) >= 2 ? trim($requestFrom) : '';
    }

    /**
     * 找出至少有一个播放分组 `flag` 命中 `$from`（逗号分隔的分组名列表）的
     * vod id 集合——对齐 v10 `WHERE vod_play_from LIKE '%<flag>%'` 的整行
     * 排除语义（第 12.5 节已记录的剩余差距，本批次补齐）。v10 是对 vod
     * 主表的物理列 `vod_play_from`（CSV 字符串）做 `LIKE`；v11 没有这个
     * 物理列，`vod_play_from` 是运行时从 `vod_play_source` 关联表现算的
     * （见 `buildSourceList()`），因此改为先在 `vod_play_source` 表按
     * `flag` 做同样的 `LIKE` 匹配、收集命中的 `vod_id`，再用
     * `whereIn('id', ...)` 收窄主查询——两者匹配的是同一批 vod，SQL 形态
     * 不同只是因为表结构不同。
     *
     * @return array<int, int>
     */
    private function vodIdsMatchingFrom(string $from): array
    {
        $wanted = array_values(array_filter(
            array_map('trim', explode(',', $from)),
            static fn (string $f): bool => $f !== '',
        ));

        if ($wanted === []) {
            return [];
        }

        /** @var \think\db\Query $matchQuery */
        $matchQuery = Db::name('vod_play_source');
        $matchQuery->where(static function (\think\db\Query $q) use ($wanted): void {
            foreach ($wanted as $flag) {
                $q->whereOr('flag', 'like', '%' . $flag . '%');
            }
        });

        $ids = $matchQuery->column('vod_id');

        return array_values(array_unique(array_map('intval', $ids)));
    }

    /**
     * @return array{0: array<int, string>, 1: array<int, string>, 2: array<int, string>, 3: string}
     */
    private function buildSourceList(string $sourceTable, string $urlTable, int $vodId): array
    {
        $sources = Db::name($sourceTable)->where('vod_id', $vodId)->order('sid', 'asc')->select()->toArray();
        if ($sources === []) {
            return [[], [], [], ''];
        }

        $sourceIds = array_map(static fn (array $s): int => (int) $s['id'], $sources);
        $urls      = Db::name($urlTable)->whereIn('source_id', $sourceIds)->order('sid', 'asc')->order('nid', 'asc')->select()->toArray();

        $urlsBySource = [];
        foreach ($urls as $url) {
            $urlsBySource[(int) $url['source_id']][] = ['name' => (string) $url['name'], 'url' => (string) $url['url']];
        }

        $flags   = [];
        $servers = [];
        $notes   = [];
        $groups  = [];
        foreach ($sources as $source) {
            $flags[]   = (string) $source['flag'];
            $servers[] = (string) ($source['server'] ?? '');
            $notes[]   = (string) ($source['note'] ?? '');
            $groups[]  = PlayListCodec::encodeEpisodes($urlsBySource[(int) $source['id']] ?? []);
        }

        return [$flags, $servers, $notes, PlayListCodec::joinGroups($groups)];
    }

    /**
     * @param array<int, string> $flags
     * @param array<int, string> $servers
     * @param array<int, string> $notes
     *
     * @return array{0: array<int, string>, 1: array<int, string>, 2: array<int, string>, 3: string}
     */
    private function filterSourceListByFrom(array $flags, array $servers, array $notes, string $playUrl, string $from): array
    {
        $wanted = array_values(array_filter(array_unique(explode(',', $from)), static fn (string $f): bool => trim($f) !== ''));
        $groups = PlayListCodec::splitGroups($playUrl);

        $outFlags   = [];
        $outServers = [];
        $outNotes   = [];
        $outGroups  = [];
        foreach ($wanted as $want) {
            $key = array_search(trim($want), $flags, true);
            if ($key === false) {
                continue;
            }
            $outFlags[]   = $flags[$key];
            $outServers[] = $servers[$key] ?? '';
            $outNotes[]   = $notes[$key]   ?? '';
            $outGroups[]  = $groups[$key]  ?? '';
        }

        return [$outFlags, $outServers, $outNotes, PlayListCodec::joinGroups($outGroups)];
    }

    /**
     * @return array{0: array<int, string>, 1: array<int, string>}
     */
    private function buildPlotLists(int $vodId): array
    {
        $rows = Db::name('vod_plot')->where('vod_id', $vodId)->order('nid', 'asc')->select()->toArray();

        $names   = [];
        $details = [];
        foreach ($rows as $row) {
            $names[]   = (string) $row['name'];
            $details[] = (string) ($row['detail'] ?? '');
        }

        return [$names, $details];
    }

    /**
     * @return array<int, string>
     */
    private static function personNames(int $vodId, int $role): array
    {
        return Db::name('vod_person')->where('vod_id', $vodId)->where('role', $role)->order('sort', 'asc')->column('name');
    }

    // --- art ---

    /**
     * @param array<string, mixed> $row
     * @param array<int, string>   $typeMap
     *
     * @return array<string, mixed>
     */
    private function formatArt(array $row, bool $rich, array $typeMap): array
    {
        $item = [
            'art_id'      => (int) $row['id'],
            'type_id'     => (int) $row['type_id'],
            'type_name'   => $typeMap[(int) $row['type_id']] ?? '',
            'art_name'    => (string) $row['name'],
            'art_en'      => (string) $row['en'],
            'art_time'    => (string) $row['updated_at'],
            'art_author'  => (string) $row['author'],
            'art_from'    => (string) ($row['source_name'] ?? ''),
            'art_remarks' => (string) $row['remarks'],
            'art_pic'     => $this->mainPic('art', (string) $row['pic']),
        ];

        if (!$rich) {
            return $item;
        }

        $item['type_id_1']          = (int) ($row['type_id_1'] ?? 0);
        $item['group_id']           = (int) ($row['group_id'] ?? 0);
        $item['art_sub']            = (string) ($row['sub'] ?? '');
        $item['art_status']         = (int) ($row['status'] ?? 0);
        $item['art_letter']         = (string) ($row['letter'] ?? '');
        $item['art_color']          = (string) ($row['color'] ?? '');
        $item['art_tag']            = ''; // fillRelationColumns()
        $item['art_class']          = '';
        $item['art_pic_thumb']      = $this->absoluteUrl((string) ($row['pic_thumb'] ?? ''));
        $item['art_pic_slide']      = $this->absoluteUrl((string) ($row['pic_slide'] ?? ''));
        $item['art_pic_screenshot'] = self::screenshots($row['pic_screenshot'] ?? null);
        $item['art_blurb']          = (string) ($row['blurb'] ?? '');
        $item['art_jumpurl']        = (string) ($row['jump_url'] ?? '');
        $item['art_tpl']            = (string) ($row['tpl'] ?? '');
        $item['art_level']          = (int) ($row['level'] ?? 0);
        $item['art_lock']           = (int) ($row['is_locked'] ?? 0);
        $item['art_points']         = (int) ($row['points'] ?? 0);
        $item['art_points_detail']  = (int) ($row['points_detail'] ?? 0);
        $item['art_up']             = (int) ($row['up'] ?? 0);
        $item['art_down']           = (int) ($row['down'] ?? 0);
        $item['art_hits']           = (int) ($row['hits'] ?? 0);
        $item['art_hits_day']       = (int) ($row['hits_day'] ?? 0);
        $item['art_hits_week']      = (int) ($row['hits_week'] ?? 0);
        $item['art_hits_month']     = (int) ($row['hits_month'] ?? 0);
        $item['art_time_add']       = self::unixTs($row['created_at'] ?? null);
        $item['art_time_hits']      = self::unixTs($row['hits_at'] ?? null);
        $item['art_time_make']      = self::unixTs($row['made_at'] ?? null);
        $item['art_recycle_time']   = self::unixTs($row['recycled_at'] ?? null);
        $item['art_score']          = (string) ($row['score'] ?? '0.0');
        $item['art_score_all']      = (int) ($row['score_all'] ?? 0);
        $item['art_score_num']      = (int) ($row['score_num'] ?? 0);
        $item['art_rel_art']        = ''; // fillRelationColumns()
        $item['art_rel_vod']        = '';
        $item['art_pwd']            = (string) ($row['pwd'] ?? '');
        $item['art_pwd_url']        = (string) ($row['pwd_url'] ?? '');
        $item['art_title']          = (string) ($row['title'] ?? '');
        $item['art_note']           = (string) ($row['note'] ?? '');
        $item['art_content']        = (string) ($row['content'] ?? '');

        return $item;
    }

    // --- actor ---

    /**
     * @param array<string, mixed> $row
     * @param array<int, string>   $typeMap
     *
     * @return array<string, mixed>
     */
    private function formatActor(array $row, bool $rich, array $typeMap): array
    {
        $item = [
            'actor_id'    => (int) $row['id'],
            'type_id'     => (int) $row['type_id'],
            'type_name'   => $typeMap[(int) $row['type_id']] ?? '',
            'actor_en'    => (string) $row[LegacyProvideFieldMap::FIELDS[8]['actor_en']],
            'actor_name'  => (string) $row[LegacyProvideFieldMap::FIELDS[8]['actor_name']],
            'actor_area'  => (string) ($row[LegacyProvideFieldMap::FIELDS[8]['actor_area']] ?? ''),
            'actor_time'  => (string) $row['updated_at'],
            'actor_alias' => (string) ($row[LegacyProvideFieldMap::FIELDS[8]['actor_alias']] ?? ''),
            'actor_sex'   => (string) ($row[LegacyProvideFieldMap::FIELDS[8]['actor_sex']] ?? ''),
            'actor_pic'   => $this->mainPic('actor', (string) $row[LegacyProvideFieldMap::FIELDS[8]['actor_pic']]),
        ];

        if (!$rich) {
            return $item;
        }

        $item['type_id_1']        = (int) ($row['type_id_1'] ?? 0);
        $item['actor_status']     = (int) ($row['status'] ?? 0);
        $item['actor_lock']       = (int) ($row[LegacyProvideFieldMap::FIELDS[8]['actor_lock']] ?? 0);
        $item['actor_letter']     = (string) ($row[LegacyProvideFieldMap::FIELDS[8]['actor_letter']] ?? '');
        $item['actor_color']      = (string) ($row[LegacyProvideFieldMap::FIELDS[8]['actor_color']] ?? '');
        $item['actor_blurb']      = (string) ($row[LegacyProvideFieldMap::FIELDS[8]['actor_blurb']] ?? '');
        $item['actor_remarks']    = (string) ($row[LegacyProvideFieldMap::FIELDS[8]['actor_remarks']] ?? '');
        $item['actor_height']     = (string) ($row[LegacyProvideFieldMap::FIELDS[8]['actor_height']] ?? '');
        $item['actor_weight']     = (string) ($row[LegacyProvideFieldMap::FIELDS[8]['actor_weight']] ?? '');
        $item['actor_birthday']   = (string) ($row[LegacyProvideFieldMap::FIELDS[8]['actor_birthday']] ?? '');
        $item['actor_birtharea']  = (string) ($row[LegacyProvideFieldMap::FIELDS[8]['actor_birtharea']] ?? '');
        $item['actor_blood']      = (string) ($row[LegacyProvideFieldMap::FIELDS[8]['actor_blood']] ?? '');
        $item['actor_starsign']   = (string) ($row[LegacyProvideFieldMap::FIELDS[8]['actor_starsign']] ?? '');
        $item['actor_school']     = (string) ($row[LegacyProvideFieldMap::FIELDS[8]['actor_school']] ?? '');
        $item['actor_works']      = (string) ($row[LegacyProvideFieldMap::FIELDS[8]['actor_works']] ?? '');
        $item['actor_tag']        = ''; // fillRelationColumns()
        $item['actor_class']      = '';
        $item['actor_level']      = (int) ($row[LegacyProvideFieldMap::FIELDS[8]['actor_level']] ?? 0);
        $item['actor_time_add']   = self::unixTs($row['created_at'] ?? null);
        $item['actor_time_hits']  = self::unixTs($row['hits_at'] ?? null);
        $item['actor_time_make']  = self::unixTs($row['made_at'] ?? null);
        $item['actor_hits']       = (int) ($row['hits'] ?? 0);
        $item['actor_hits_day']   = (int) ($row['hits_day'] ?? 0);
        $item['actor_hits_week']  = (int) ($row['hits_week'] ?? 0);
        $item['actor_hits_month'] = (int) ($row['hits_month'] ?? 0);
        $item['actor_score']      = (string) ($row['score'] ?? '0.0');
        $item['actor_score_all']  = (int) ($row['score_all'] ?? 0);
        $item['actor_score_num']  = (int) ($row['score_num'] ?? 0);
        $item['actor_up']         = (int) ($row['up'] ?? 0);
        $item['actor_down']       = (int) ($row['down'] ?? 0);
        $item['actor_tpl']        = (string) ($row[LegacyProvideFieldMap::FIELDS[8]['actor_tpl']] ?? '');
        $item['actor_jumpurl']    = (string) ($row[LegacyProvideFieldMap::FIELDS[8]['actor_jumpurl']] ?? '');
        $item['actor_content']    = (string) ($row[LegacyProvideFieldMap::FIELDS[8]['actor_content']] ?? '');

        return $item;
    }

    // --- role（无分类树，无 type_id/type_name） ---

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function formatRole(array $row, bool $rich): array
    {
        $vodId = (int) ($row['vod_id'] ?? 0);
        $vod   = $vodId > 0 ? Db::name('vod')->where('id', $vodId)->find() : null;

        $item = [
            'role_id'    => (int) $row['id'],
            'role_name'  => (string) $row[LegacyProvideFieldMap::FIELDS[9]['role_name']],
            'role_rid'   => $vodId,
            'role_en'    => (string) $row[LegacyProvideFieldMap::FIELDS[9]['role_en']],
            'role_actor' => (string) ($row[LegacyProvideFieldMap::FIELDS[9]['role_actor']] ?? ''),
            'role_time'  => (string) $row['updated_at'],
            'role_pic'   => $this->mainPic('role', (string) $row[LegacyProvideFieldMap::FIELDS[9]['role_pic']]),
            // v10 role() 对每一行都会 JOIN 一次所属影片取这三个字段（不区分
            // list/detail 模式，`application/api/controller/Provide.php:631-636`
            // 逐行核实），本类同样在 light/rich 两种模式下都补齐。
            'douban_id'    => $vod !== null ? (int) $vod['douban_id'] : 0,
            'vod_name'     => $vod !== null ? (string) $vod['name'] : '',
            'vod_director' => $vod !== null ? implode(',', self::personNames($vodId, 2)) : '',
        ];

        if (!$rich) {
            return $item;
        }

        $item['role_status']     = (int) ($row['status'] ?? 0);
        $item['role_lock']       = (int) ($row[LegacyProvideFieldMap::FIELDS[9]['role_lock']] ?? 0);
        $item['role_letter']     = (string) ($row[LegacyProvideFieldMap::FIELDS[9]['role_letter']] ?? '');
        $item['role_color']      = (string) ($row[LegacyProvideFieldMap::FIELDS[9]['role_color']] ?? '');
        $item['role_remarks']    = (string) ($row[LegacyProvideFieldMap::FIELDS[9]['role_remarks']] ?? '');
        $item['role_sort']       = (int) ($row[LegacyProvideFieldMap::FIELDS[9]['role_sort']] ?? 0);
        $item['role_level']      = (int) ($row[LegacyProvideFieldMap::FIELDS[9]['role_level']] ?? 0);
        $item['role_time_add']   = self::unixTs($row['created_at'] ?? null);
        $item['role_time_hits']  = self::unixTs($row['hits_at'] ?? null);
        $item['role_time_make']  = self::unixTs($row['made_at'] ?? null);
        $item['role_hits']       = (int) ($row['hits'] ?? 0);
        $item['role_hits_day']   = (int) ($row['hits_day'] ?? 0);
        $item['role_hits_week']  = (int) ($row['hits_week'] ?? 0);
        $item['role_hits_month'] = (int) ($row['hits_month'] ?? 0);
        $item['role_score']      = (string) ($row['score'] ?? '0.0');
        $item['role_score_all']  = (int) ($row['score_all'] ?? 0);
        $item['role_score_num']  = (int) ($row['score_num'] ?? 0);
        $item['role_up']         = (int) ($row['up'] ?? 0);
        $item['role_down']       = (int) ($row['down'] ?? 0);
        $item['role_tpl']        = (string) ($row[LegacyProvideFieldMap::FIELDS[9]['role_tpl']] ?? '');
        $item['role_jumpurl']    = (string) ($row[LegacyProvideFieldMap::FIELDS[9]['role_jumpurl']] ?? '');
        $item['role_content']    = (string) ($row[LegacyProvideFieldMap::FIELDS[9]['role_content']] ?? '');

        return $item;
    }

    // --- website ---

    /**
     * @param array<string, mixed> $row
     * @param array<int, string>   $typeMap
     *
     * @return array<string, mixed>
     */
    private function formatWebsite(array $row, bool $rich, array $typeMap): array
    {
        $item = [
            'website_id'   => (int) $row['id'],
            'type_id'      => (int) $row['type_id'],
            'type_name'    => $typeMap[(int) $row['type_id']] ?? '',
            'website_name' => (string) $row[LegacyProvideFieldMap::FIELDS[11]['website_name']],
            'website_en'   => (string) $row[LegacyProvideFieldMap::FIELDS[11]['website_en']],
            'website_time' => (string) $row['updated_at'],
            'website_area' => (string) ($row[LegacyProvideFieldMap::FIELDS[11]['website_area']] ?? ''),
            'website_lang' => (string) ($row[LegacyProvideFieldMap::FIELDS[11]['website_lang']] ?? ''),
            'website_pic'  => $this->mainPic('website', (string) $row[LegacyProvideFieldMap::FIELDS[11]['website_pic']]),
        ];

        if (!$rich) {
            return $item;
        }

        $item['type_id_1']              = (int) ($row['type_id_1'] ?? 0);
        $item['website_sub']            = (string) ($row[LegacyProvideFieldMap::FIELDS[11]['website_sub']] ?? '');
        $item['website_status']         = (int) ($row['status'] ?? 0);
        $item['website_letter']         = (string) ($row[LegacyProvideFieldMap::FIELDS[11]['website_letter']] ?? '');
        $item['website_color']          = (string) ($row[LegacyProvideFieldMap::FIELDS[11]['website_color']] ?? '');
        $item['website_lock']           = (int) ($row[LegacyProvideFieldMap::FIELDS[11]['website_lock']] ?? 0);
        $item['website_sort']           = (int) ($row[LegacyProvideFieldMap::FIELDS[11]['website_sort']] ?? 0);
        $item['website_jumpurl']        = (string) ($row[LegacyProvideFieldMap::FIELDS[11]['website_jumpurl']] ?? '');
        $item['website_pic_screenshot'] = self::screenshots($row['pic_screenshot'] ?? null);
        $item['website_logo']           = (string) ($row[LegacyProvideFieldMap::FIELDS[11]['website_logo']] ?? '');
        $item['website_level']          = (int) ($row[LegacyProvideFieldMap::FIELDS[11]['website_level']] ?? 0);
        $item['website_hits']           = (int) ($row['hits'] ?? 0);
        $item['website_hits_day']       = (int) ($row['hits_day'] ?? 0);
        $item['website_hits_week']      = (int) ($row['hits_week'] ?? 0);
        $item['website_hits_month']     = (int) ($row['hits_month'] ?? 0);
        $item['website_time_add']       = self::unixTs($row['created_at'] ?? null);
        $item['website_time_hits']      = self::unixTs($row['hits_at'] ?? null);
        $item['website_time_make']      = self::unixTs($row['made_at'] ?? null);
        $item['website_time_referer']   = self::unixTs($row['referer_at'] ?? null);
        $item['website_score']          = (string) ($row['score'] ?? '0.0');
        $item['website_score_all']      = (int) ($row['score_all'] ?? 0);
        $item['website_score_num']      = (int) ($row['score_num'] ?? 0);
        $item['website_up']             = (int) ($row['up'] ?? 0);
        $item['website_down']           = (int) ($row['down'] ?? 0);
        $item['website_referer']        = (int) ($row['referer'] ?? 0);
        $item['website_referer_day']    = (int) ($row['referer_day'] ?? 0);
        $item['website_referer_week']   = (int) ($row['referer_week'] ?? 0);
        $item['website_referer_month']  = (int) ($row['referer_month'] ?? 0);
        $item['website_tag']            = ''; // fillRelationColumns()
        $item['website_class']          = '';
        $item['website_remarks']        = (string) ($row[LegacyProvideFieldMap::FIELDS[11]['website_remarks']] ?? '');
        $item['website_tpl']            = (string) ($row[LegacyProvideFieldMap::FIELDS[11]['website_tpl']] ?? '');
        $item['website_blurb']          = (string) ($row[LegacyProvideFieldMap::FIELDS[11]['website_blurb']] ?? '');
        $item['website_content']        = (string) ($row[LegacyProvideFieldMap::FIELDS[11]['website_content']] ?? '');

        return $item;
    }

    // --- manga ---

    /**
     * @param array<string, mixed> $row
     * @param array<int, string>   $typeMap
     *
     * @return array<string, mixed>
     */
    private function formatManga(array $row, bool $rich, array $typeMap): array
    {
        $id = (int) $row['id'];

        $item = [
            'manga_id'           => $id,
            'type_id'            => (int) $row['type_id'],
            'type_name'          => $typeMap[(int) $row['type_id']] ?? '',
            'manga_name'         => (string) $row['name'],
            'manga_en'           => (string) $row['en'],
            'manga_time'         => (string) $row['updated_at'],
            'manga_remarks'      => (string) $row['remarks'],
            'manga_chapter_from' => '', // fillRelationColumns()：v10 原串 `a$$$b`
        ];

        if (!$rich) {
            return $item;
        }

        $item['type_id_1']              = (int) ($row['type_id_1'] ?? 0);
        $item['group_id']               = (int) ($row['group_id'] ?? 0);
        $item['manga_sub']              = (string) ($row['sub'] ?? '');
        $item['manga_status']           = (int) ($row['status'] ?? 0);
        $item['manga_letter']           = (string) ($row['letter'] ?? '');
        $item['manga_color']            = (string) ($row['color'] ?? '');
        $item['manga_from']             = (string) ($row['source_name'] ?? '');
        $item['manga_author']           = (string) ($row['author'] ?? '');
        $item['manga_tag']              = ''; // fillRelationColumns()
        $item['manga_class']            = '';
        $item['manga_pic']              = $this->mainPic('manga', (string) ($row['pic'] ?? ''));
        $item['manga_pic_thumb']        = $this->absoluteUrl((string) ($row['pic_thumb'] ?? ''));
        $item['manga_pic_slide']        = $this->absoluteUrl((string) ($row['pic_slide'] ?? ''));
        $item['manga_pic_screenshot']   = self::screenshots($row['pic_screenshot'] ?? null);
        $item['manga_blurb']            = (string) ($row['blurb'] ?? '');
        $item['manga_jumpurl']          = (string) ($row['jump_url'] ?? '');
        $item['manga_tpl']              = (string) ($row['tpl'] ?? '');
        $item['manga_level']            = (int) ($row['level'] ?? 0);
        $item['manga_lock']             = (int) ($row['is_locked'] ?? 0);
        $item['manga_points']           = (int) ($row['points'] ?? 0);
        $item['manga_points_detail']    = (int) ($row['points_detail'] ?? 0);
        $item['manga_up']               = (int) ($row['up'] ?? 0);
        $item['manga_down']             = (int) ($row['down'] ?? 0);
        $item['manga_hits']             = (int) ($row['hits'] ?? 0);
        $item['manga_hits_day']         = (int) ($row['hits_day'] ?? 0);
        $item['manga_hits_week']        = (int) ($row['hits_week'] ?? 0);
        $item['manga_hits_month']       = (int) ($row['hits_month'] ?? 0);
        $item['manga_time_add']         = self::unixTs($row['created_at'] ?? null);
        $item['manga_time_hits']        = self::unixTs($row['hits_at'] ?? null);
        $item['manga_time_make']        = self::unixTs($row['made_at'] ?? null);
        $item['manga_score']            = (string) ($row['score'] ?? '0.0');
        $item['manga_score_all']        = (int) ($row['score_all'] ?? 0);
        $item['manga_score_num']        = (int) ($row['score_num'] ?? 0);
        $item['manga_rel_manga']        = ''; // fillRelationColumns()
        $item['manga_rel_vod']          = '';
        $item['manga_pwd']              = (string) ($row['pwd'] ?? '');
        $item['manga_pwd_url']          = (string) ($row['pwd_url'] ?? '');
        $item['manga_content']          = (string) ($row['content'] ?? '');
        $item['manga_serial']           = (string) ($row['serial'] ?? '');
        $item['manga_total']            = (int) ($row['total'] ?? 0);
        $item['manga_chapter_url']      = ''; // fillRelationColumns()
        $item['manga_last_update_time'] = self::unixTs($row['last_chapter_at'] ?? null);
        $item['manga_age_rating']       = (int) ($row['age_rating'] ?? 0);
        $item['manga_orientation']      = (int) ($row['orientation'] ?? 0);
        $item['manga_is_vip']           = (int) ($row['is_vip'] ?? 0);
        $item['manga_copyright_info']   = (string) ($row['copyright_info'] ?? '');
        $item['manga_recycle_time']     = self::unixTs($row['recycled_at'] ?? null);

        return $item;
    }

    private static function unixTs(mixed $value): int
    {
        if ($value === null || $value === '') {
            return 0;
        }

        $ts = strtotime((string) $value);

        return $ts === false ? 0 : $ts;
    }

    private static function screenshots(mixed $value): string
    {
        // ：带名称的项还原为 v10 的 `名称$地址`。
        return PlayListCodec::encodeScreenshots(PlayListCodec::screenshotItems($value));
    }

    /**
     * `<t>_pic` 主图：`mac:` 开头换成 {@see imgUrlProtocol()}；
     * 非空、不以 `http`、`//` 开头时拼 `legacy.imgurl_<t>`（`/` 开头也拼，同 v10）。`imgurl_<t>` 为空时 v10 原样输出相对路径，
     * 这里沿用 {@see absoluteUrl()}（偏离：`upload/` 文件已在对象存储，相对路径对接方拼不出可用地址，计划第三节第 1 条）。
     */
    private function mainPic(string $type, string $pic): string
    {
        if (str_starts_with($pic, 'mac:')) {
            return ImageProtocol::apply($pic, $this->imgUrlProtocol($type));
        }
        if ($pic !== '' && !str_starts_with($pic, 'http') && !str_starts_with($pic, '//')) {
            $imgurl = (string) $this->configService->get('legacy')['imgurl_' . $type];

            return $imgurl !== '' ? $imgurl . $pic : $this->absoluteUrl($pic);
        }

        return $pic;
    }

    /** v10 `getImgUrlProtocol()`（`Provide.php:986-997`）：`imgurl_<t>` 以 `https` 开头时 `https`，否则 `upload.protocol`。 */
    private function imgUrlProtocol(string $type): string
    {
        $imgurl = (string) $this->configService->get('legacy')['imgurl_' . $type];

        return str_starts_with($imgurl, 'https') ? 'https' : ImageProtocol::fromConfig($this->configService);
    }

    private function absoluteUrl(string $pic): string
    {
        // ：`mac:` 不是相对路径，换成 `upload.protocol` 后原样输出（改前会被拼成「站点/mac://…」）。
        if (str_starts_with($pic, 'mac:')) {
            return ImageProtocol::apply($pic, ImageProtocol::fromConfig($this->configService));
        }
        if ($pic === '' || preg_match('#^https?://#i', $pic) === 1 || str_starts_with($pic, '//')) {
            return $pic;
        }

        // ：v10 `upload/` 相对路径输出对象存储公开地址。
        $legacy = LegacyUploadUrl::resolve($pic) ?? LegacyUploadUrl::resolveRooted($pic, InstallDir::current());
        if ($legacy !== null) {
            return $legacy;
        }

        $siteUrl = (string) $this->configService->get('site')['url'];
        if ($siteUrl === '') {
            return $pic;
        }

        return rtrim($siteUrl, '/') . '/' . ltrim($pic, '/');
    }

    private function plainText(string $content, int $code = 200): Response
    {
        return Response::create($content, 'html')->code($code)->header(['Content-Type' => 'text/plain; charset=utf-8']);
    }
}
