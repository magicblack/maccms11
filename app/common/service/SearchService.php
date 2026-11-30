<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\buffer\BufferFlushService;
use app\common\buffer\CounterBuffer;
use app\common\cache\RawRedis;
use app\common\cache\SingleFlight;
use app\common\enum\ErrorCode;
use app\common\enum\SearchMatchProfile;
use app\common\exception\ApiException;
use app\common\service\captcha\VerifyChallengeService;
use app\common\service\plugin\kanjutheme\KanjuThemeConfig;
use app\common\service\search\MeiliSearchGateway;
use app\common\util\CacheKey;
use app\common\util\ChineseVariants;
use app\common\util\RequestXssSanitizer;
use app\common\validate\Pagination;
use RedisException;
use think\db\PDOConnection;
use think\facade\Cache;
use think\facade\Db;

/**
 * 前台跨模块搜索（阶段 5A「搜索服务与前台接口」计划；`vod_search` 结果
 * 缓存与过期清理由阶段 5B「搜索缓存」计划补上；`topic`/`actor`/`role`/
 * `website` 四类由阶段 19 任务包 P1-12「跨模块搜索与顶踩评分扩展」补齐）：
 * `GET /api/search`、`GET /api/search/suggest` 与 web 搜索页共用的查询
 * 编排。只读 `self::MODULES` 列出的 7 张表（`search_query_log.mid` 注释里
 * 的 1/2/3/8/9/11/12，同 `MeiliMid` 权威口径），只读可见内容（`status=1
 * 且 recycled_at IS NULL`，同 `VodPublicService`/`ArtPublicService`/
 * `MangaPublicService`/`ActorPublicService`/`RolePublicService`/
 * `TopicPublicService`/`WebsitePublicService` 的可见性口径）——不检查分类
 * 是否隐藏，与各模块详情一致（ 起 `actor`/`website` 详情也不再
 * 判分类，照 v10），也与 Meili 主路径 `MeiliDocumentMapper::isVisible()` 一致。
 *
 * **两层缓存的命中顺序**（5B 计划新增，取代 5A docblock 里「不读写
 * `vod_search`」的旧描述）：
 * 1. Valkey 层（`search()`/`suggest()` 里的 `Cache::store('redis')`）——
 *    key 含界面语言 + `wd`/`module`/`page`/`per_page` 规范化串，`search()` 的 TTL 取数据缓存时长、
 *    `suggest()` 的取 `search.suggest_cache_sec`，缓存的是**已格式化的响应体**。命中则直接返回，
 *    完全不touch `vod_search`。
 * 2. `vod_search` 表（`resolveOrderedIds()`）——只在 Valkey 未命中时才会
 *    走到。`search_key` = `md5($wd)`，**不含 `module`**（契约「search_key
 *    = 关键词 md5」原文如此）：一次缓存的是关键词在 `self::MODULES` **全部
 *    7 个模块**下的有序 `{mid,id}` 列表，`module=vod`/`art`/`manga`/
 *    `topic`/`actor`/`role`/`website` 等窄化请求在这份全量列表上按 `mid`
 *    过滤后再分页，不必另开缓存行。TTL 取
 *    `config.search.cache_minutes` 分钟，按 `updated_at` 现算，无独立 TTL
 *    列。命中且未过期只累加 `hit_count`/`last_hit_at`；未命中或已过期则
 *    现查 UNION 重建并 `INSERT ... ON DUPLICATE KEY UPDATE` 写回（
 *    `hit_count` 用 SQL 原地 `+1`，不读旧值再写，避免并发覆盖丢计数）。
 * 3. 两层 TTL 相互独立、不联动失效：Valkey 的 300 秒到期不代表
 *    `vod_search` 也同时过期（`cache_minutes` 可以配得比 300 秒更长或更
 *    短），每层只对自己的新鲜度负责——这是有意简化，不做跨层级联失效。
 *
 * **关键词日志与热搜**（阶段 5C「关键词日志与热搜」计划新增）：
 * `config.search.query_log=true` 时，`search()`（不含 `suggest()`，见
 * `logFromParam()` 说明）在校验通过后把这次搜索异步写入
 * `search_query_log`（经 `CounterBuffer`/`SearchQueryLogFlusher` 缓冲，
 * `php think buffer:flush search_query_log` 落库，`created_at` 是刷写
 * 时刻的近似值，不是真实搜索时刻）。`hotWords()` 按时间窗口聚合关键词
 * 出现次数；`userHistory()`/`clearUserHistory()` 是会员搜索历史的读取
 * 与清空（阶段 7「用户与账号」落地会员鉴权后，任务包 7F 接入真实
 * `user_id`）——`search()` 的可选 `$userId` 参数由调用方（`app\api\
 * controller\Search`）经 `UserAuthService::resolveRequestUser()` 解析：
 * 登录会员带真实 id，游客／token 无效或缺失均传 `0`；`user_id<=0` 时
 * `userHistory()` 恒返回空数组、`clearUserHistory()` 恒是 no-op（计划
 * 裁定：游客不提供搜索历史，未变）。
 *
 * **Meili 主路径与降级**（阶段 5D-2「查询接入与降级」计划新增）：
 * `resolveOrderedIds()`（MySQL/`vod_search` 二级缓存，见上文「两层缓存」）
 * 之前先尝试 `MeiliSearchGateway::search()`——成功则跳过 `vod_search`
 * 二级缓存与 UNION LIKE 查询，直接用 Meili 返回的 `{mid, id}` 有序列表；
 * `MeiliSearchGateway` 返回 `null`（未开启/熔断中/请求失败）则退回原有
 * MySQL 路径，两条路径共用同一个 `fetchRowsForPage()`——按 id 回 MySQL
 * 查完整数据，同时用它自带的 `status=1 AND recycled_at IS NULL` 过滤
 * 二次校验发布状态（v10 `MeilisearchListBridge.php:1199-1247` 的正确
 * 做法，v11 复用既有代码，不必另写一遍）。Meili 结果不写 `vod_search`
 * 缓存——那张表是 MySQL 路径自己的二级缓存，两条路径互不干扰。
 * 失败记账（日志、熔断计数）全部收在 `MeiliSearchGateway` 内部，本类
 * 不需要也不应该再包一层 try/catch。
 *
 * **`total` 的二次校验修正**（阶段 5D-3「后台管理与自检」计划，并入 5D-2
 * 遗留 P2）：`buildSearch()` 走 Meili 路径时，`estimatedTotalHits` 只反映
 * 索引里的文档数，不知道 `fetchRowsForPage()` 的二次校验发布状态会再挡掉
 * 多少行——索引滞后（内容已下架但索引未及更新）会出现 `total=1,
 * items=0` 这类不一致。已按「本页被挡掉的行数」修正 `total`（见
 * `buildSearch()` 内注释），单页场景可精确修正，多页场景是按当前页比例
 * 的近似。MySQL 路径的同类问题（`vod_search` 缓存滞后）是既有行为、非本
 * 批回归，未一并改动。
 *
 * `search_only_wd`（同名 v10 语义：仅纯关键词搜索才走 Meili）由
 * `isPureKeywordQuery()` 判定。**当前恒返回 `true`**——v11 的 `search()`/
 * `suggest()` 入参形状只有 `wd`/`module`/`page`/`per_page`/`lang`
 * （`assertNoUnknownKeys()` 已经保证不会有别的 key），没有 v10 那套
 * ThinkPHP where 数组 DSL 撑起来的结构化筛选参数，因此天然全部满足
 * 「纯关键词」。这不是遗漏——`isPureKeywordQuery()` 是特意留出来的判断点，
 * 供未来新增结构化筛选参数（如阶段 6+ 可能出现的 `tag_id`/`actor_id`）
 * 时在方法内部加判断，不必改调用方。**契约里 `search_only_wd` 的说明
 * 同样如实标注"当前不改变任何可观测行为"，不得描述成已生效的行为
 * 开关**，见 `docs/contracts/openapi.yaml` `MeiliConfig.search_only_wd`。
 *
 * **明确不做**（5D/阶段 7，见计划「明确不做」小节）：不接入
 * `ext_search_cache` 外部数据源。rate_max/rate_window 由旧 search 入口
 * 消费，web 第 1 页另用 timespan 冷却，原生 API 不受 web 冷却影响。
 *
 * **已知差异**（相对 v10 `application/api/controller/Search.php`）：
 * - `module` 非法值一律 422；非空关键词按 search.max_length 截断。
 * - MySQL 原生匹配由 match_vod/match_art/match_manga 配置驱动，默认
 *   视频与文章匹配 name/en/sub，漫画仅 name。actor/role/website 为
 *   name/en，topic 为 name/en/sub。标签、演员、导演默认不参与，只有
 *   配置选择后参与；演员限定 role=1，导演限定 role=2。
 * - 旧入口由 SearchMatchProfile 指定 v10 的固定匹配列，Meili 不改变。
 * - **`topic`/`actor`/`role`/`website` 四类接入统一跨模块搜索本身就是
 *   相对 v10 的有意扩展**（阶段 19 任务包 P1-12「跨模块搜索与顶踩评分
 *   扩展」，调研见该计划文档）：v10 里这四类各自有独立的
 *   `Index::search()`/`ajax_search()` 页面与独立分页，且 v10 唯一的跨
 *   模块聚合搜索 API（`application/api/controller/Search.php:162`）白
 *   名单硬编码只有 `['all','vod','art','manga']`，从未覆盖过这四类；
 *   v11 从 5A 起就已经把 vod/art/manga 的独立搜索合并成一个端点，本批次
 *   延续这个既有统一模型（而不是逐类照抄 v10 的独立页面 + 独立分页），
 *   是「如果现有三类是别的机制，照现有机制扩展」这条派单要求下的选择，
 *   写在此处存证。v10 这四类 `wd` 各自只匹配 `name`/`en`（`topic` 额外
 *   匹配 `sub`），去重环节没有额外发现——v11 沿用与 vod/art/manga 一致的
 *   基础可见性口径（`status=1 且 recycled_at IS NULL`），不复刻 v10
 *   digg/score 侧「完全不判可见性」的做法（该部分详见
 *   `ContentVoteService` 类文档）。
 * - 不做 i18n 回退：搜索只匹配、只返回默认语言原文（v10 同样没有 `lang`
 *   参数、不支持多语言搜索），`lang` 仅用于缓存 key 分段与响应头
 *   `Content-Language`。
 * - `module=all` 时返回单一合并列表（按 `updated_at DESC` 排序，
 *   `mid ASC, id DESC` 兜底——`mid`/`id` 组合在合并结果里唯一，避免
 *   `updated_at` 打平时跨表 `id` 撞号导致分页不稳定）与单一分页，不是
 *   v10 那种「每个模块各自一段 total+list」的形状。
 * - `vod_search.result_ids` 每个关键词最多缓存 `MAX_CACHED_IDS` 条（见
 *   `queryOrderedIds()`），超出上限的尾部本轮不进缓存；正常内容规模下不
 *   会触达，属已披露的简化，不是分页 bug。
 * - `vod_search.field` 固定写常量 `CACHE_FIELD`，不随请求变化（阶段 5D-2
 *   补上标签/演职员匹配后，实际参与匹配的列比这个常量记录的更多，阶段
 *   19 任务包 P1-12 新增的四类同理——`field` 从一开始就只是记录用途，
 *   不参与缓存查找，`search_key` 已经只由关键词决定，这里不必跟着改）。
 * - `search_query_log.created_at` 是刷写时刻的近似值，不是真实搜索时刻
 *   （见 `SearchQueryLogFlusher` 类注释「已知差异」）；`suggest()` 不写
 *   关键词日志，只有 `search()` 才计入（见 `logFromParam()` 说明）；
 *   `module=all` 只记 1 行、`mid=0`，不是按各模块各记 1 行（避免全模块
 *   搜索在热搜聚合里被计 7 倍权重）；`user_id` 取登录会员的真实 id，
 *   游客恒为 0，`user_id<=0` 时 `userHistory()`/`clearUserHistory()`
 *   恒返回空/no-op（阶段 7 任务包 7F）。
 */
final class SearchService
{
    private const MAX_KEYWORD_LENGTH = 50;

    /**
     * 阶段 19 任务包 P1-12「跨模块搜索与顶踩评分扩展」新增
     * `topic`/`actor`/`role`/`website` 四类，与 `MeiliMid`/
     * `ContentVoteService::MID` 共用同一份全站 mid 编号（`MeiliMid` 已经
     * 覆盖全部 7 个可入索引的内容类型，本次只是让 MySQL 降级路径与前台
     * 查询入口跟上）。`role`/`topic` 没有 `type_id` 列，`actor`/`role`/
     * `website` 没有 `pic_thumb` 列，见 `HAS_TYPE_ID`/`HAS_PIC_THUMB`。
     *
     * @var array<int, string>
     */
    private const MODULES = ['vod', 'art', 'manga', 'topic', 'actor', 'role', 'website'];

    /**
     * 与 `search_query_log.mid` 注释一致，同 `MeiliMid` 权威口径：
     * 1=vod 2=art 3=topic 8=actor 9=role 11=website 12=manga；`0` 是阶段
     * 5C 新增的扩展值，表示 `module=all`（见 `logFromParam()`）。
     */
    private const MID_MAP = [
        'vod' => 1, 'art' => 2, 'topic' => 3, 'actor' => 8, 'role' => 9, 'website' => 11, 'manga' => 12,
    ];

    /** `logFromParam()` 给 `module=all` 用的 `mid` 扩展值，见类顶部说明。 */
    private const MID_ALL = 0;

    /**
     * 有 `type_id` 列的模块（`role`/`topic` 没有，`buildUnion()`/
     * `fetchRowsForPage()` 对没有的模块补 `0 AS type_id`，与
     * `MeiliDocumentMapper::HAS_TYPE` 的取舍一致）。
     *
     * @var array<int, string>
     */
    private const HAS_TYPE_ID = ['vod', 'art', 'manga', 'actor', 'website'];

    /**
     * 有 `pic_thumb` 列的模块（`actor`/`role`/`website` 没有，补
     * `'' AS pic_thumb`）。
     *
     * @var array<int, string>
     */
    private const HAS_PIC_THUMB = ['vod', 'art', 'manga', 'topic'];

    /** @var array<int, string> */
    private const ALLOWED_LIST_KEYS = ['wd', 'module', 'page', 'per_page', 'lang'];

    /** @var array<int, string> */
    private const ALLOWED_SUGGEST_KEYS = ['wd', 'module', 'lang'];

    /**
     * `vod_search.result_ids` 单个关键词最多缓存的 id 数（见类顶部「已知
     * 差异」）：避免极端关键词（命中成千上万行）把 JSON 撑到不合理大小。
     */
    private const MAX_CACHED_IDS = 2000;

    /** `vod_search.field` 固定写这个常量，见类顶部「已知差异」。 */
    private const CACHE_FIELD = 'name|sub|en';

    /**
     * ：`hotWords()` 聚合缓存的下限（秒）。作者 2026-11-08 在 issue 评论里把原来的
     * 600 秒改成 3600 秒（覆盖正文与认领评论里的 600），`search.hot_cache_sec` 只能调得更长。
     */
    private const HOT_CACHE_MIN_SECONDS = 3600;

    /** ：热搜单飞锁的兜底 TTL，正常路径由 `finally` 主动释放。 */
    private const HOT_LOCK_TTL_SECONDS = 10;

    /**
     * ：热搜单飞锁 key 前缀（固定字符串，不经 `CacheKey` 的域版本号）。
     * 后接 `<limit>:<days>`，只有同一组参数才互斥。
     */
    private const HOT_LOCK_PREFIX = 'search_hot:lock:';

    /**
     * ：同一个规范化关键词 + 匹配轮廓的搜索单飞锁兜底 TTL（秒）。
     *
     * **必须长于这条七表 `UNION` 的最坏耗时**（作者口径：锁的存活时间要长过慢查询）。
     * 正常路径由 `finally` 主动释放，这个值只兜「持锁进程被信号杀死 / 致命错误」；
     * 不能设成等待窗口的 5 秒——慢查询还没结束锁就消失，后面进来的请求会再次回源。
     */
    private const SEARCH_FLIGHT_LOCK_TTL_SECONDS = 120;

    /** ：等待赢家写结果的窗口（秒）。到点仍无缓存按 429 拒绝，不再回源。 */
    private const SEARCH_FLIGHT_WAIT_SECONDS = 5.0;

    /**
     * ：赢家写进 Valkey 的 id 清单 TTL（秒）。只服务等待窗口，常规读取不读它
     * （常规路径仍先读 `vod_search` 行，保持 `hit_count` 既有口径）。
     */
    private const SEARCH_FLIGHT_RESULT_TTL_SECONDS = 300;

    /**
     * ：搜索单飞锁 key 前缀，后接 `$searchKey`（已含规范化关键词与匹配轮廓）。
     * 与 `hotWords()` 一样用固定字符串、不经 `CacheKey` 的域版本号——锁的生命周期是「一次计算」。
     */
    private const SEARCH_FLIGHT_LOCK_PREFIX = 'search:flight:';

    public function __construct(
        private readonly CacheKey $cacheKey,
        private readonly DataCache $dataCache,
        private readonly ConfigService $configService,
        private readonly CounterBuffer $counterBuffer,
        private readonly BufferFlushService $bufferFlushService,
        private readonly MeiliSearchGateway $meiliGateway,
        private readonly VerifyChallengeService $verifyChallengeService,
        private readonly KanjuThemeConfig $kanjuThemeConfig,
        private readonly TypeVisibilityService $typeVisibility,
        private readonly SingleFlight $singleFlight,
    ) {
    }

    /**
     * `GET /api/search`。
     *
     * @param array<string, mixed> $query
     * @param int $userId 登录会员的真实 id，游客／token 无效传 0（调用方
     *        `app\api\controller\Search::index()` 经 `UserAuthService::
     *        resolveRequestUser()` 解析，可选鉴权，不影响本方法的查询/
     *        缓存结果，只用于 `logFromParam()` 的关键词日志归属）
     * @param string|null $verifyToken 阶段 19C「图形验证码与找回密码」
     *        计划新增：`config.search.verify=true` 时校验的通行令牌
     *        （`X-Verify-Token` 请求头，`POST /api/verify/check` 签发），
     *        开关关闭时忽略本参数
     *
     * @param array<int, int> $excludeTypeIds ：web 搜索页按会员组隐藏的分类（v10 `popedom_filter`，
     *        `PopedomFilterService::hiddenTypeIds()`）；只作用于 vod/art/manga，进入缓存键，总数与分页同步
     *
     * @param bool $skipVerify ：v10 片段接口 `ajax_search` 调 `check_search($param, 1)`，只查开关与频率、不要求验证
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     *
     * @throws ApiException search_disabled / validation_failed /
     *                       search_verification_required
     */
    public function search(array $query, string $lang, int $userId = 0, ?string $verifyToken = null, array $excludeTypeIds = [], bool $skipVerify = false): array
    {
        $this->assertNoUnknownKeys($query, self::ALLOWED_LIST_KEYS);

        $wd = $this->assertKeyword($query);
        $this->assertEnabled();
        if (!$skipVerify) {
            $this->assertVerified($verifyToken);
        }

        $modules = $this->resolveModules($query);
        $page    = $this->queryInt($query, 'page', 1);
        $perPage = $this->queryInt($query, 'per_page', 20);
        // ：web `/search` 不经 SearchListValidate，超大页码在 buildSearch() 里 `($page-1)*$perPage` 溢出成 float
        Pagination::assertPageWithinMax($page);

        $this->logFromParam($wd, $modules, $lang, $userId);

        // ：搜索结果同样排除午夜剧场分类及其子分类（与公开 vod 列表一致，只按 type_id，同会员组隐藏口径）
        $excludeTypeIds = $this->normalizeExclude(array_merge(
            $excludeTypeIds,
            $this->kanjuThemeConfig->publicExcludedTypeIds(),
        ));
        // ：结果跨内容域，key 带上被搜各内容域的版本号——后台对任一内容的写入（既有 bumpDomain()）
        // 即令旧结果不再命中（v10 saveData/delData/fieldData 调 clearListCache() 作废带 wd 的列表缓存）。
        // 不带 type 域：结果里没有分类字段，分类启停已由 TypeService::invalidateStatusChange() bump 内容域与 search。
        // 联想（suggest）不带：v10 联想缓存不打标签、只按 suggest_cache_sec 过期。
        $versions = $this->cacheKey->versions($modules);
        $key      = $this->cacheKey->make('search', $lang, 'index:' . $this->cacheRest($wd, $modules, $page, $perPage, $excludeTypeIds, $versions));

        // ：搜索结果照 v10（`Vod::listCacheData()` 带 `wd`）受数据缓存开关与时长控制；联想（suggest）不在此列，见 #596。
        /** @var array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}|null $cached */
        $cached = $this->dataCache->get($key);
        if ($cached !== null) {
            return $cached;
        }

        $result = $this->buildSearch($wd, $modules, $page, $perPage, $this->isPureKeywordQuery($query), $excludeTypeIds);
        // ：采集入库不再 `bumpDomain('vod')`，含影片的结果最多晚 10 分钟；只搜文章/漫画等
        // （不含 `vod`）的仍按全站 `data_ttl_seconds`。
        $this->dataCache->put($key, $result, in_array('vod', $modules, true)
            ? min(DataCache::VOD_PUBLIC_MAX_TTL_SECONDS, $this->dataCache->ttl())
            : null);

        return $result;
    }

    /**
     * `GET /api/search/suggest`。
     *
     * （v10 `index/controller/Ajax.php::suggest()` `:124-171`）：关键词不足 `search.suggest_min_chars` 个字、或本访客在
     * `suggest_rate_window_sec` 秒内已用满 `suggest_rate_ip` 次，直接返回空列表（200，不报错，v10 同）；结果缓存
     * `max(30, suggest_cache_sec)` 秒；MySQL 路径按 `suggest_order` 排序（{@see self::orderSuggestIds()}）。
     *
     * @param array<string, mixed> $query
     * @param string               $ip        客户端 IP（限流用；空串时不限流，供内部调用）
     * @param string               $visitorId 访客标识（会员 id 或 UA 摘要，见 `app\api\controller\Search::suggest()`）
     *
     * @return array{items: array<int, array<string, mixed>>}
     */
    public function suggest(array $query, string $lang, string $ip = '', string $visitorId = ''): array
    {
        $this->assertNoUnknownKeys($query, self::ALLOWED_SUGGEST_KEYS);

        $wd = $this->assertKeyword($query);
        $this->assertEnabled();

        $config = $this->configService->get('search');
        if (mb_strlen($wd) < max(1, (int) ($config['suggest_min_chars'] ?? 2))) {
            return ['items' => []];
        }
        if ($ip !== '' && !$this->consumeSuggestRate($ip, $visitorId, (int) ($config['suggest_rate_ip'] ?? 90), (int) ($config['suggest_rate_window_sec'] ?? 60))) {
            return ['items' => []];
        }

        $modules = $this->resolveModules($query);
        $order   = ($config['suggest_order'] ?? 'popular') === 'id' ? 'id' : 'popular';

        $key = $this->cacheKey->make('search', $lang, 'suggest:' . $order . ':' . $this->cacheRest($wd, $modules, 0, 0));

        /** @var array{items: array<int, array<string, mixed>>}|null $cached */
        $cached = $this->cacheKey->get($key);
        if ($cached !== null) {
            return $cached;
        }

        $result = $this->buildSuggest($wd, $modules, $this->isPureKeywordQuery($query), $order);
        $this->cacheKey->put($key, $result, max(30, (int) ($config['suggest_cache_sec'] ?? 180)));

        return $result;
    }

    /**
     * ：v10 `index.php/ajax/suggest`（`Ajax.php:94-183`）的取数——单模块、按 `search.suggest_order` 排序的前 `$limit` 个 id
     * （Meili 可用时取 Meili 的序，同 {@see self::buildSuggest()}）。开关、最少字数、限流、缓存由调用方按 v10 顺序判定。
     *
     * ：单飞等待超时**不抛 429**（`$overloadAs429=false`）——这是 v10 兼容入口（`index.php/ajax/suggest`），
     * v10 没有这种失败，旧客户端不能被新错误打断，与 {@see self::suggest()}/{@see self::locate()} 同一口径。
     *
     * @return array<int, int>
     */
    public function suggestIds(string $module, string $wd, int $limit): array
    {
        $order    = ($this->configService->get('search')['suggest_order'] ?? 'popular') === 'id' ? 'id' : 'popular';
        $viaMeili = $this->meiliGateway->search($wd, $this->midsForModules([$module]), $limit, 0, true, $this->meiliExclude());
        $entries  = $viaMeili !== null
            ? $viaMeili['items']
            : $this->orderSuggestIds($this->filterIdsForModules($this->resolveOrderedIds($wd, SearchMatchProfile::Native, false), [$module]), $order, $limit);

        return array_values(array_map(static fn (array $entry): int => (int) $entry['id'], $entries));
    }

    /** ：旧入口联想的 `(IP, 访客)` 限流，参数取 `search.suggest_rate_*`，同 {@see self::suggest()}。 */
    public function consumeSuggestQuota(string $ip, string $visitorId): bool
    {
        $config = $this->configService->get('search');

        return $this->consumeSuggestRate($ip, $visitorId, (int) ($config['suggest_rate_ip'] ?? 90), (int) ($config['suggest_rate_window_sec'] ?? 60));
    }

    /**
     * v10 `SearchService::consumeSuggestRate()`（`util/SearchService.php:152-172`）：`(IP, 访客)` 固定窗口计数，
     * 达到上限返回 `false`；`$limit <= 0` 不限。计数存 Valkey（无状态）；Valkey 不可用时放行（v10 `Cache::get()` 失败时取默认 0，同样放行）。
     */
    private function consumeSuggestRate(string $ip, string $visitorId, int $limit, int $windowSec): bool
    {
        if ($limit <= 0) {
            return true;
        }
        $windowSec = max(1, $windowSec);
        $bucket    = intdiv(time(), $windowSec);
        $store     = Cache::store('redis');
        $key       = $store->getCacheKey('search-suggest-rate:' . md5($ip . '|' . ($visitorId === '' ? 'guest' : $visitorId) . '|' . $bucket));
        $lua       = 'local n = redis.call("INCR", KEYS[1]); if n == 1 then redis.call("EXPIRE", KEYS[1], ARGV[1]) end; return n';
        try {
            $count = (int) RawRedis::run($store, fn (\Redis $handler) => $handler->eval($lua, [$key, (string) ($windowSec + 1)], 1));
        } catch (RedisException) {
            return true;
        }

        return $count <= $limit;
    }

    /**
     * ：v10 `Base::check_search($param, $aj)` 的前台页面前置检查，给不走 `search()` 的前台搜索类页面
     * （剧情搜索 `/plot/search`；`$ajax=true` 给 `plot/ajax_search` 这类片段接口）。顺序照 v10：搜索开关 →
     * 第 1 页的提交频率（与 `/search` 共用 `assertWebCooldown()` 的同一个计时键，v10 同为一个 `last_searchtime`）→
     * 非 ajax 时的 `search.verify`（web 页没有通行令牌，开启时一律 `search_verification_required`，同 `/search`）。
     *
     * @throws ApiException search_disabled / too_many_requests / search_verification_required
     */
    public function assertWebSearchAllowed(string $identity, int $page, bool $ajax = false, ?string $verifyToken = null): void
    {
        $this->assertEnabled();
        if ($page === 1) {
            $this->assertWebCooldown($identity);
        }
        if (!$ajax) {
            $this->assertVerified($verifyToken);
        }
    }

    /**
     * ：搜索页不经 `search()` 取数时（空关键词、文章/网址的附加条件列表）同样要过的前置条件——开关与验证
     * （v10 `check_search()`：先判开关，非片段请求再判验证；频率由调用方单独 `assertWebCooldown()`）。
     *
     * @throws ApiException search_disabled / search_verification_required
     */
    public function assertWebListAllowed(bool $skipVerify, ?string $verifyToken = null): void
    {
        $this->assertEnabled();
        if (!$skipVerify) {
            $this->assertVerified($verifyToken);
        }
    }

    /**
     * ：v10 `SearchService::logFromParam($mid, $param)`（`application/common/util/SearchService.php:16-31`）
     * 的入口——`wd` 去空白后为空不记，否则按 `search_len` 截断后记一条（`$module` 取 `self::MID_MAP` 的键）。
     */
    public function logWebKeyword(string $wd, string $module, string $lang, int $userId = 0): void
    {
        $keyword = $this->normalizeKeyword($wd);
        if ($keyword === '' || !isset(self::MID_MAP[$module])) {
            return;
        }

        $this->logFromParam($keyword, [$module], $lang, $userId);
    }

    public function assertWebCooldown(string $identity): void
    {
        $seconds = (int) ($this->configService->get('search')['timespan'] ?? 3);
        if ($seconds <= 0) {
            return;
        }
        $store   = Cache::store('redis');
        $headers = ['Retry-After' => (string) $seconds];
        $key     = $store->getCacheKey('search-web-cooldown:' . hash('sha256', $identity));
        $lua     = 'local existed = redis.call("EXISTS", KEYS[1]); redis.call("SET", KEYS[1], "1", "EX", ARGV[1]); return existed';
        try {
            $existed = RawRedis::run($store, fn (\Redis $handler) => $handler->eval($lua, [$key, (string) $seconds], 1));
        } catch (RedisException $exception) {
            throw new ApiException(ErrorCode::TooManyRequests, null, $headers);
        }
        if ($existed !== 0) {
            throw new ApiException(ErrorCode::TooManyRequests, null, $headers);
        }
    }

    /**
     * 单模块命中定位（阶段 19L「v10 旧入口兼容」计划批次五新增，v10
     * `api.php/search/*` 与各内容控制器 `suggest` 动作的 v11 落点）：与
     * `search()` 同一条"Meili 主路径 → MySQL/`vod_search` 降级"查询管线、
     * 同一套可见性二次校验（`status=1 AND recycled_at IS NULL`），只返回
     * 本页命中的有序主键与总数，行数据由调用方按 v10 字段形状自行取。
     *
     * 与 `search()` 的区别仅在入口层：不校验 v11 查询串白名单、不写关键词
     * 日志、不要求 `search.verify` 通行令牌（v10 这几个 API 动作都没有这些
     * 前置条件），也不走 Valkey 响应缓存。开关（`search.enabled`）由调用方
     * 按 v10 各自的错误码处理。
     *
     * 返回值 `via` 标明本次结果来自哪条路径（`meili`/`mysql`，批次五验收
     * 返工新增）——v10 `ApiMeilisearchSuggest::suggestListDataRes()` 两条
     * 路径的 `total`/`pagecount` 口径不同，调用方据此照抄。
     * `$mysqlWhenMeiliEmpty=true` 时 Meili 可用但本页没有命中也改走 MySQL
     * 降级（同 v10 联想"Meili 无行即回退 LIKE"的写法）。
     *
     * @return array{ids: array<int, int>, total: int, via: 'meili'|'mysql'}
     */
    public function locate(string $wd, string $module, int $offset, int $limit, bool $mysqlWhenMeiliEmpty = false, SearchMatchProfile $profile = SearchMatchProfile::Native): array
    {
        $wd = $this->normalizeKeyword($wd);
        if (!in_array($module, self::MODULES, true)) {
            throw new \InvalidArgumentException('未知搜索模块：' . $module);
        }

        $modules  = [$module];
        $viaMeili = $this->meiliGateway->search($wd, $this->midsForModules($modules), $limit, $offset, true, $this->meiliExclude());

        if ($viaMeili !== null && $mysqlWhenMeiliEmpty) {
            $meiliRows = $this->fetchRowsForPage($viaMeili['items']);
            if ($meiliRows === []) {
                $viaMeili = null;
            }
        }

        if ($viaMeili !== null) {
            $pageIds = $viaMeili['items'];
            $total   = $viaMeili['total'];
        } else {
            $filtered = $this->filterIdsForModules($this->resolveOrderedIds($wd, $profile, false), $modules);
            $total    = count($filtered);
            $pageIds  = array_slice($filtered, $offset, $limit);
        }

        $rows = $this->fetchRowsForPage($pageIds);
        if ($viaMeili !== null) {
            $total = max(0, $total - (count($pageIds) - count($rows)));
        }

        return ['ids' => array_map(static fn (array $row): int => (int) $row['id'], $rows), 'total' => $total, 'via' => $viaMeili !== null ? 'meili' : 'mysql'];
    }

    // -----------------------------------------------------------------
    // 关键词日志与热搜（阶段 5C「关键词日志与热搜」计划）
    // -----------------------------------------------------------------

    public function isQueryLogEnabled(): bool
    {
        return (bool) $this->configService->get('search')['query_log'];
    }

    /**
     * `search()` 校验通过后调用（`suggest()` 不调用，避免联想阶段的高频、
     * 未完成输入把「热搜词」统计淹没——只有真正提交的搜索才计入日志）。
     * `query_log=false` 时直接返回，不产生任何 Valkey 写入。
     *
     * 写入是异步的：只把增量记进 `CounterBuffer`（缓冲名
     * `search_query_log`，见 `config/buffer.php`），真正落库由
     * `php think buffer:flush search_query_log` 完成（`SearchQueryLogFlusher`）。
     * `user_id` 取调用方传入的 `$userId`——登录会员是其真实 id，游客／
     * token 无效恒为 0（`app\api\controller\Search::index()` 经
     * `UserAuthService::resolveRequestUser()` 解析），写入的每一行据此
     * 归属到会员或游客，`userHistory()` 的说明与此呼应。
     *
     * @param array<int, string> $modules 已经过 `resolveModules()` 收窄，
     *        元素只会是 `self::MODULES` 的子集
     */
    public function logFromParam(string $wd, array $modules, string $lang, int $userId = 0): void
    {
        if (!$this->isQueryLogEnabled() || $lang === '') {
            return;
        }

        $mid = count($modules) === 1 ? self::MID_MAP[$modules[0]] : self::MID_ALL;

        // （v10 `util/SearchService.php:34-39`）：同一 (user_id, mid, wd) 在 `max(30, query_log_dedupe_sec)` 秒内只记一条。
        if (!$this->claimQueryLogSlot($userId, $mid, $wd)) {
            return;
        }

        // member 编码见 SearchQueryLogFlusher 类注释「member 编码」：
        // user_id/mid/lang 恒不含 `|`，keyword 放最后一段，解码端用
        // `explode('|', $member, 4)` 限制段数即可安全还原。
        $member = sprintf('%d|%d|%s|%s', $userId, $mid, $lang, $wd);

        $this->counterBuffer->incr('search_query_log', $member, 'count', 1);
    }

    /**
     * 去重占位：`SET NX EX`，抢到返回 `true`（本次记日志）。Valkey 不可用时返回 `true`（照记，v10 `Cache::get()` 失败时同样照记）。
     */
    private function claimQueryLogSlot(int $userId, int $mid, string $wd): bool
    {
        $seconds = max(30, (int) ($this->configService->get('search')['query_log_dedupe_sec'] ?? 120));
        $store   = Cache::store('redis');
        $key     = $store->getCacheKey('search-log-dedupe:' . $userId . ':' . $mid . ':' . md5($wd));
        try {
            $claimed = RawRedis::run($store, fn (\Redis $handler) => $handler->set($key, '1', ['nx', 'ex' => $seconds]));
        } catch (RedisException) {
            return true;
        }

        return $claimed !== false;
    }

    /**
     * 把 `search_query_log` 缓冲里的搜索词同步刷进库：`hotWords()`／`adminListLog()` 只读已落库的行，
     * 站长不必再 SSH 跑 `buffer:flush search_query_log`。调用方：`POST /admin/search-logs/refresh-hot` 与
     * `search:hot-refresh`（`ScheduleRegistry` 的 `search_hot_refresh`）。`locked=false` 表示另一个刷写者
     * （通常是 `buffer_flush`）正持有这个缓冲的锁，本次没有动手，缓冲词由它落库。
     *
     * @return array{locked: bool, batches: int, rows: int, aborted: bool}
     */
    public function refreshHotWords(): array
    {
        $result = $this->bufferFlushService->flush('search_query_log');
        // 站长手动刷新后要立刻看到新热词：作废 `hotWords()` 的缓存。
        try {
            $this->cacheKey->bumpDomain('search_hot');
        } catch (RedisException|\app\common\cache\RedisCommandException) {
        }

        return $result;
    }

    /**
     * 热搜词：按 `created_at` 落在最近 `$days` 天窗口内的日志行，按
     * `keyword` 聚合出现次数，取次数最多的前 `$limit` 个。次数相同时按
     * `keyword` 字典序兜底排序，保证结果确定、可复现（不依赖 MySQL 对
     * 相同 `COUNT(*)` 分组的物理顺序）。
     *
     * 不受 `query_log` 开关影响（只是如实读表——关掉之后表里自然不会有
     * 新数据，`hotWords()` 本身不需要因此额外报错或返回不同结构）；但
     * 仍然受 `config.search.enabled` 总开关约束，站长关闭搜索功能时热搜
     * 同样返回 403，与 `search()`/`suggest()` 口径一致。
     *
     * @return array<int, array{keyword: string, count: int}>
     */
    public function hotWords(int $limit = 15, int $days = 30): array
    {
        $this->assertEnabled();

        $limit = max(1, $limit);
        $days  = max(1, $days);

        // （v10 `util/SearchService.php:76-93`）：聚合结果缓存 `hot_cache_sec` 秒。
        // ：下限从 v10 的 60 秒抬到 3600 秒（作者 2026-11-08 在 issue 评论里把 600 改成
        // 3600；`hot_cache_sec` 仍可把时长调得更长），并把「缓存未命中 → 查库」收成单飞：
        // 线上同一秒能看到 2–4 条相同的 `GROUP BY keyword` 同时执行，长缓存接不住击穿。
        $key = $this->cacheKey->make('search_hot', '', $limit . ':' . $days);
        // 读法与等待都用 `getFresh()`（绕开 L0 请求内备忘）：热搜结果只在这里读一次，备忘没有收益；
        // 而单飞等待方必须看得见赢家刚写进 Valkey 的值，否则单飞退化成「每个请求各算一遍」
        // 。
        /** @var array<int, array{keyword: string, count: int}>|null $cached */
        $cached = $this->cacheKey->getFresh($key);
        if (is_array($cached)) {
            return $cached;
        }

        $lockKey = self::HOT_LOCK_PREFIX . $limit . ':' . $days;
        $token   = $this->singleFlight->acquire($lockKey, self::HOT_LOCK_TTL_SECONDS);
        if ($token === null) {
            // 别人正在算：等它写缓存（最长 5 秒），拿到即返回，避免 8 个并发各自扫一遍表。
            $waited = $this->singleFlight->await($lockKey, fn (): mixed => $this->cacheKey->getFresh($key));
            if (is_array($waited)) {
                /** @var array<int, array{keyword: string, count: int}> $waited */
                return $waited;
            }
            // 锁已释放但仍没有缓存（赢家抛异常等）或等待超时：自己查一次，不把请求卡在这里。
        }

        try {
            $since = date('Y-m-d H:i:s', time() - $days * 86400);

            // `fieldRaw()` 只在 `think\db\Query` 上声明（PHPStan 看不到 `Db::name()`
            // 声明返回类型 `think\db\BaseQuery` 上的这个方法），同
            // `MangaPublicService::聚合章节数` 的既有写法显式标注实际运行时类型。
            /** @var \think\db\Query $query */
            $query = Db::name('search_query_log');

            /** @var array<int, array{keyword: string, cnt: int|string}> $rows */
            $rows = $query
                ->where('created_at', '>=', $since)
                ->where('keyword', '<>', '')
                ->fieldRaw('keyword, COUNT(*) AS cnt')
                ->group('keyword')
                ->order('cnt', 'desc')
                ->order('keyword', 'asc')
                ->limit($limit)
                ->select()
                ->toArray();

            $list = array_map(
                static fn (array $row): array => ['keyword' => (string) $row['keyword'], 'count' => (int) $row['cnt']],
                $rows,
            );
            $this->cacheKey->put($key, $list, $this->hotCacheSeconds());

            return $list;
        } finally {
            // `false`（Valkey 不可用）没有持有锁，不需要释放。
            if (is_string($token)) {
                $this->singleFlight->release($lockKey, $token);
            }
        }
    }

    /** ：热搜聚合缓存秒数，下限 3600（作者 issue 评论），`search.hot_cache_sec` 只能调更长。 */
    private function hotCacheSeconds(): int
    {
        return max(self::HOT_CACHE_MIN_SECONDS, (int) ($this->configService->get('search')['hot_cache_sec'] ?? self::HOT_CACHE_MIN_SECONDS));
    }

    /**
     * 站长手工维护的热搜词（，v10 `Ajax::search_hot` 的 `config_hot`、
     * `application/common/controller/All.php:217` 的 `$maccms['search_hot']`）。
     *
     * 读 `legacy.search_hot`（出厂五个词，= v10 出厂 `app.search_hot`）。v10 逐项做：
     * 全角逗号换半角逗号、再按逗号拆开、`trim(mac_filter_xss($w))`、空串丢弃；
     * 顺序保留、不去重。**不受 `search.enabled` 约束**——v10 首页读配置，不会因为
     * 搜索关闭而报错或变空。
     *
     * @return array<int, string>
     */
    public function configHotWords(): array
    {
        $words = [];
        foreach ((array) $this->configService->get('legacy')['search_hot'] as $item) {
            foreach (explode(',', str_replace('，', ',', (string) $item)) as $word) {
                $word = trim(RequestXssSanitizer::cleanString($word));
                if ($word !== '') {
                    $words[] = $word;
                }
            }
        }

        return $words;
    }

    /**
     * 首页/频道页/分类页标签墙的词表：站长配置词在前（v10 的
     * `data-hot` 就是配置词，新站没有搜索日志时仍恒有词），其后追加日志热词（v11
     * 既有行为）并按字面去重；搜索总开关关闭时日志部分为空，只剩配置词。
     * 逗号分隔，同 v10 `data-hot`。
     */
    public function tagwallHotWords(): string
    {
        $words = $this->configHotWords();

        try {
            foreach ($this->hotWords() as $row) {
                if (!in_array($row['keyword'], $words, true)) {
                    $words[] = $row['keyword'];
                }
            }
        } catch (ApiException) {
            // 搜索总开关关闭：只保留配置词。
        }

        return implode(',', $words);
    }

    /**
     * 会员搜索历史（`$userId<=0` 一律视为游客，恒返回空数组——计划裁定
     * 「游客不提供用户搜索历史」，阶段 7 落地会员鉴权后仍然如此，只是
     * `$userId` 从恒 0 变成调用方解析出的真实登录会员 id）。
     *
     *  照 v10 `SearchService::userHistory()`（`util/SearchService.php:101-130`）：**按关键词去重**，每个关键词取
     * 最近一次，按最近一次降序取 `$limit` 条（钳到 1..50）。「最近」用自增 `id` 判定——同一批 `buffer:flush` 落库的行
     * `created_at` 完全相同（见类顶部「已知差异」），v10 的 `MAX(log_time)` 在这里换成 `MAX(id)`；`mid`/`lang`/`created_at`
     * 取该关键词最近那一行。原生 `GET /api/search/history` 与旧入口 `ajax/search_history` 共用本方法。
     *
     * @return array<int, array{keyword: string, mid: int, lang: string, created_at: string|null}>
     */
    public function userHistory(int $userId, int $limit = 20): array
    {
        $this->assertEnabled();

        if ($userId <= 0) {
            return [];
        }

        // 不能用 `column('last_id')`：think-orm 的 column() 会改写 SELECT 列表，`MAX(id) AS last_id` 被换成不存在的列。
        /** @var \think\db\Query $query */
        $query   = Db::name('search_query_log');
        $lastIds = array_column($query
            ->where('user_id', $userId)
            ->fieldRaw('keyword, MAX(id) AS last_id')
            ->group('keyword')
            ->orderRaw('last_id DESC')
            ->limit(max(1, min(50, $limit)))
            ->select()
            ->toArray(), 'last_id');
        if ($lastIds === []) {
            return [];
        }

        /** @var array<int, array<string, mixed>> $rows */
        $rows = Db::name('search_query_log')
            ->whereIn('id', array_map('intval', $lastIds))
            ->field(['keyword', 'mid', 'lang', 'created_at'])
            ->order('id', 'desc')
            ->select()
            ->toArray();

        return array_map(
            static fn (array $row): array => [
                'keyword'    => (string) $row['keyword'],
                'mid'        => (int) $row['mid'],
                'lang'       => (string) $row['lang'],
                'created_at' => $row['created_at'],
            ],
            $rows,
        );
    }

    /**
     * 清空会员搜索历史；`$userId<=0`（游客）是 no-op，理由同 `userHistory()`。
     */
    public function clearUserHistory(int $userId): void
    {
        $this->assertEnabled();

        if ($userId <= 0) {
            return;
        }

        Db::name('search_query_log')->where('user_id', $userId)->delete();
    }

    /**
     * `GET /admin/search-logs`（admin 端只读查询）：按可选的 `keyword`
     * 精确匹配、`mid` 精确匹配过滤，`id DESC` 分页。不做写操作——配置沿用
     * 既有 `GET/PUT /admin/config/search`，本阶段不新增 admin 写端点。
     *
     * @param array{keyword?: string, mid?: int} $filters
     *
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function adminListLog(array $filters, int $page, int $perPage): array
    {
        $query = Db::name('search_query_log');

        if (isset($filters['keyword']) && $filters['keyword'] !== '') {
            $query->where('keyword', $filters['keyword']);
        }
        if (isset($filters['mid'])) {
            $query->where('mid', $filters['mid']);
        }

        $total = (clone $query)->count();
        $rows  = $query->order('id', 'desc')->page($page, $perPage)->select()->toArray();

        $items = array_map(static fn (array $row): array => [
            'id'         => (int) $row['id'],
            'user_id'    => (int) $row['user_id'],
            'mid'        => (int) $row['mid'],
            'keyword'    => (string) $row['keyword'],
            'lang'       => (string) $row['lang'],
            'created_at' => $row['created_at'],
        ], $rows);

        return ['items' => $items, 'total' => $total];
    }

    private function assertEnabled(): void
    {
        $enabled = (bool) $this->configService->get('search')['enabled'];
        if (!$enabled) {
            throw new ApiException(ErrorCode::SearchDisabled);
        }
    }

    /**
     * 阶段 19C「图形验证码与找回密码」计划新增（v10 事实：
     * `app.search_verify`/`Base::check_search()`）。默认 `false`（保持
     * 现状）。
     *
     * @throws ApiException search_verification_required
     */
    private function assertVerified(?string $verifyToken): void
    {
        $verify = (bool) $this->configService->get('search')['verify'];
        if (!$verify) {
            return;
        }

        if (!$this->verifyChallengeService->check('search', $verifyToken)) {
            throw new ApiException(ErrorCode::SearchVerificationRequired);
        }
    }

    public function normalizeKeyword(string $keyword): string
    {
        $value      = trim($keyword);
        $configured = (int) ($this->configService->get('search')['search_len'] ?? self::MAX_KEYWORD_LENGTH);
        $limit      = $configured >= 1 ? $configured : self::MAX_KEYWORD_LENGTH;

        return mb_substr($value, 0, $limit);
    }

    /** @param array<string, mixed> $query */
    private function assertKeyword(array $query): string
    {
        $raw = array_key_exists('wd', $query) && is_string($query['wd']) ? $query['wd'] : '';
        $wd  = $this->normalizeKeyword($raw);

        if ($wd === '') {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $maxLength = (int) ($this->configService->get('search')['max_length'] ?? self::MAX_KEYWORD_LENGTH);
        $maxLength = $maxLength < 1 ? self::MAX_KEYWORD_LENGTH : $maxLength;
        return mb_substr($wd, 0, $maxLength);
    }

    /**
     * @param array<string, mixed> $query
     * @param array<int, string>   $allowed
     */
    private function assertNoUnknownKeys(array $query, array $allowed): void
    {
        foreach (array_keys($query) as $key) {
            if (!in_array($key, $allowed, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }
    }

    /**
     * `config.meili.search_only_wd` 语义判定：这次请求算不算「纯关键词
     * 搜索」。见类顶部docblock「Meili 主路径与降级」一节——**当前恒返回
     * `true`**：v11 现状的 `$query` 已经过 `assertNoUnknownKeys()` 校验，
     * 只可能含 `self::ALLOWED_LIST_KEYS`/`self::ALLOWED_SUGGEST_KEYS`
     * 范围内的 key，没有任何 v10 那种结构化筛选参数，天然不存在「不纯」
     * 的输入。这是本方法留出来的判断点，不是遗漏——未来（如阶段 6+）新增
     * 结构化筛选参数（如 `tag_id`/`actor_id`）时，在这里加
     * `if (array_key_exists('tag_id', $query)) { return false; }` 这类
     * 判断即可，调用方（`search()`/`suggest()`）不必跟着改。
     *
     * @param array<string, mixed> $query
     */
    private function isPureKeywordQuery(array $query): bool
    {
        return true;
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array<int, string>
     */
    private function resolveModules(array $query): array
    {
        $module = array_key_exists('module', $query) && is_string($query['module']) ? $query['module'] : 'all';

        return $module === 'all' ? self::MODULES : [$module];
    }

    /**
     * @param array<string, mixed> $query
     */
    private function queryInt(array $query, string $key, int $default): int
    {
        return array_key_exists($key, $query) ? (int) $query[$key] : $default;
    }

    /**
     * @param array<int, string> $modules
     * @param array<int, int>    $excludeTypeIds
     * @param array<string, int> $versions       ：内容域版本号（{@see CacheKey::versions()}），空 = 不参与 key
     */
    private function cacheRest(string $wd, array $modules, int $page, int $perPage, array $excludeTypeIds = [], array $versions = []): string
    {
        $payload = ['wd' => $wd, 'modules' => $modules, 'page' => $page, 'per_page' => $perPage, 'match' => $this->matchCacheIdentity()];
        if ($excludeTypeIds !== []) {
            $payload['hide'] = $excludeTypeIds;
        }
        if ($versions !== []) {
            $payload['versions'] = $versions;
        }
        ksort($payload);

        return hash('sha256', (string) json_encode($payload));
    }

    /**
     * @param array<int, string> $modules
     * @param array<int, int>    $excludeTypeIds
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     */
    private function buildSearch(string $wd, array $modules, int $page, int $perPage, bool $pureKeyword, array $excludeTypeIds = []): array
    {
        $offset = ($page - 1) * $perPage;

        $viaMeili = $this->meiliGateway->search($wd, $this->midsForModules($modules), $perPage, $offset, $pureKeyword, $this->meiliExclude($excludeTypeIds));

        if ($viaMeili !== null) {
            $pageIds = $viaMeili['items'];
            $total   = $viaMeili['total'];
        } else {
            $filtered = $this->filterIdsForModules($this->resolveOrderedIds($wd), $modules);
            $filtered = $this->dropHiddenTypes($filtered, $excludeTypeIds);
            $total    = count($filtered);
            $pageIds  = array_slice($filtered, $offset, $perPage);
        }

        $rows = $this->fetchRowsForPage($pageIds);

        // 阶段 5D-3「后台管理与自检」计划（并入 5D-2 遗留 P2）：Meili 路径的
        // `$total` 是 `estimatedTotalHits`，按索引里的文档数估算，不知道
        // `fetchRowsForPage()` 的二次校验发布状态会再挡掉多少行——索引滞后
        // （内容已下架/删除但索引未及更新）时会出现 `total=1, items=0` 这类
        // 不一致。用「本页被挡掉的行数」修正 `total`：这只是按当前页比例
        // 做的近似（多页结果只精确修正了看到的这一页），但至少保证「返回的
        // 这一页 `items` 数量与 `total` 不再自相矛盾」，且单页结果（常见的
        // 索引滞后场景）能被精确修正为 0。MySQL 路径的 `vod_search` 二级
        // 缓存滞后是既有行为、非本批回归，不在此处一并改动（见计划「已知
        // 差异」）。
        if ($viaMeili !== null) {
            $total = max(0, $total - (count($pageIds) - count($rows)));
        }

        $items = array_map(fn (array $row): array => $this->formatItem($row), $rows);

        return ['items' => $items, 'total' => $total, 'page' => $page, 'per_page' => $perPage];
    }

    /**
     * @param array<int, string> $modules
     *
     * @return array{items: array<int, array<string, mixed>>}
     */
    private function buildSuggest(string $wd, array $modules, bool $pureKeyword, string $order = 'popular'): array
    {
        $limit = max(1, (int) $this->configService->get('search')['suggest_limit']);

        $viaMeili = $this->meiliGateway->search($wd, $this->midsForModules($modules), $limit, 0, $pureKeyword, $this->meiliExclude());

        $topIds = $viaMeili !== null
            ? $viaMeili['items']
            : $this->orderSuggestIds($this->filterIdsForModules($this->resolveOrderedIds($wd, SearchMatchProfile::Native, false), $modules), $order, $limit);

        $items = array_map(fn (array $row): array => $this->formatSuggestItem($row), $this->fetchRowsForPage($topIds));

        return ['items' => $items];
    }

    /**
     * 联想的 MySQL 路径排序：`popular` =
     * `hits_month DESC, updated_at DESC, id DESC`，`id` = `id DESC`。候选是 `resolveOrderedIds()` 的命中列表（按更新时间、至多
     * `MAX_CACHED_IDS` 条）；每个模块各取前 `$limit` 条可见内容，再跨模块按同一序合并（v10 联想只有单模块，跨模块是 v11 扩展）。
     *
     * @param array<int, array{mid: int, id: int}> $candidates
     *
     * @return array<int, array{mid: int, id: int}>
     */
    private function orderSuggestIds(array $candidates, string $order, int $limit): array
    {
        $idsByMid = [];
        foreach ($candidates as $entry) {
            $idsByMid[$entry['mid']][] = $entry['id'];
        }

        $orderSql = $order === 'id' ? 'id DESC' : 'hits_month DESC, updated_at DESC, id DESC';
        $rows     = [];
        foreach ($idsByMid as $mid => $ids) {
            $module       = $this->moduleForMid($mid);
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            foreach ($this->query(
                "SELECT id, hits_month, updated_at FROM `{$module}` WHERE status = 1 AND recycled_at IS NULL{$this->typeVisibleSql($module)} AND id IN ({$placeholders}) ORDER BY {$orderSql} LIMIT " . $limit,
                array_map('strval', $ids),
            ) as $row) {
                $rows[] = ['mid' => $mid, 'id' => (int) $row['id'], 'hits_month' => (int) $row['hits_month'], 'updated_at' => (string) $row['updated_at']];
            }
        }

        usort($rows, static fn (array $a, array $b): int => $order === 'id'
            ? [$b['id'], $a['mid']]                                     <=> [$a['id'], $b['mid']]
            : [$b['hits_month'], $b['updated_at'], $b['id'], $a['mid']] <=> [$a['hits_month'], $a['updated_at'], $a['id'], $b['mid']]);

        return array_map(static fn (array $row): array => ['mid' => $row['mid'], 'id' => $row['id']], array_slice($rows, 0, $limit));
    }

    /**
     * 二级（`vod_search`）缓存核心：返回关键词在 `self::MODULES` **全部
     * 7 个模块**下的有序 `{mid, id}` 列表，不做 `module` 过滤、不分页——过滤
     * 与分页交给调用方（`filterIdsForModules()` + `array_slice()`）。命中
     * 顺序与 TTL 关系见类顶部docblock「两层缓存的命中顺序」。
     *
     * @return array<int, array{mid: int, id: int}>
     *
     * @param bool $overloadAs429 ：等待赢家超时后是否按 429 拒绝。`search()`（`/search`、
     *        `GET /api/search`）为 `true`；v10 兼容入口（`suggest()`、`locate()`）为 `false`——它们在
     *        v10 里没有这种失败，超时后自己查一次，保证旧客户端正常使用不被新错误打断。
     */
    private function resolveOrderedIds(string $wd, SearchMatchProfile $profile = SearchMatchProfile::Native, bool $overloadAs429 = true): array
    {
        $searchKey = $profile === SearchMatchProfile::Native
            ? md5($wd . $this->matchCacheIdentity())
            : md5($profile->value . ':' . $wd);
        $cacheMinutes = max(1, (int) $this->configService->get('search')['cache_minutes']);

        // （v10 `VodSearch::isFrontendEnabled()`，`model/Vod.php:450`）：`search.vod_search_optimise` 不含 `frontend` 时
        // 前台搜索不读不写 `vod_search` 结果缓存，每次现查（结果相同，只是没有缓存）。
        if (!in_array('frontend', (array) ($this->configService->get('search')['vod_search_optimise'] ?? ['frontend', 'collect']), true)) {
            return $this->queryOrderedIds($wd, $profile);
        }

        /** @var array<string, mixed>|null $row */
        $row = Db::name('vod_search')->where('search_key', $searchKey)->find();

        if ($row !== null && $this->isFresh((string) $row['updated_at'], $cacheMinutes)) {
            Db::name('vod_search')->where('search_key', $searchKey)->update([
                'hit_count'   => Db::raw('hit_count + 1'),
                'last_hit_at' => date('Y-m-d H:i:s'),
            ]);

            return $this->decodeIds($row['result_ids']);
        }

        // ：同一个词（含匹配轮廓）的这次 `UNION` 只让一个请求执行，其余请求等它的结果。
        // 锁对象是 `$searchKey`（= 规范化关键词 + 匹配轮廓），所以第 1 页和第 2 页共用一把锁，
        // 不同词、不同轮廓互不影响。
        $resultKey = $this->cacheKey->make('search', '', 'ids:' . $searchKey);
        $lockKey   = self::SEARCH_FLIGHT_LOCK_PREFIX . $searchKey;
        $token     = $this->singleFlight->acquire($lockKey, self::SEARCH_FLIGHT_LOCK_TTL_SECONDS);
        if ($token === null) {
            // 别人正在算：轮询它写进 Valkey 的 id 清单（最长 5 秒）。拿到即用同一份结果，自己不再查库。
            // 用 `getFresh()`（绕开 L0 请求内备忘）：等待方必须看得见赢家刚写进 Valkey 的结果，
            // 否则一直读到自己第一次备忘的 null，白等 5 秒后拿到 429。
            $waited = $this->singleFlight->await(
                $lockKey,
                fn (): mixed => $this->cacheKey->getFresh($resultKey),
                self::SEARCH_FLIGHT_WAIT_SECONDS,
            );
            if (is_array($waited)) {
                return $this->decodeFlightIds($waited);
            }
            // 锁已释放却仍无结果（赢家抛异常）或等待超时：按 issue 口径拒绝，不回源；
            // v10 兼容入口（`$overloadAs429 === false`）保持旧行为，自己查一次。
            if ($overloadAs429) {
                throw new ApiException(
                    ErrorCode::TooManyRequests,
                    (string) lang('error.search_in_progress'),
                    ['Retry-After' => (string) (int) self::SEARCH_FLIGHT_WAIT_SECONDS],
                );
            }
        }

        try {
            $orderedIds = $this->queryOrderedIds($wd, $profile);

            // `duplicate()` 一条 SQL 内原子完成插入或覆盖（同 `TypeI18n.php` 的既有
            // 用法）：不存在则按 INSERT 的值写入（`hit_count` 从 1 开始）；已存在
            // （命中但已过期）则按 `duplicate()` 里列出的字段覆盖，`hit_count` 用
            // `Db::raw('hit_count + 1')` 原地递增，不给并发窗口丢计数。
            // `Db::name()` 的声明返回类型是 `think\db\BaseQuery`（无 `duplicate()`），
            // 实际运行时是 `think\db\Query`；用 `@var` 显式标注给 PHPStan，不改变
            // 运行时行为（同 `TypeI18n::upsert()` 的既有写法）。
            /** @var \think\db\Query $upsertQuery */
            $upsertQuery = Db::name('vod_search');
            $upsertQuery->duplicate([
                'word', 'field', 'result_count', 'result_ids', 'last_hit_at', 'updated_at',
                'hit_count' => Db::raw('hit_count + 1'),
            ])->insert([
                'search_key'   => $searchKey,
                'word'         => $wd,
                'field'        => self::CACHE_FIELD,
                'hit_count'    => 1,
                'result_count' => count($orderedIds),
                'result_ids'   => json_encode($orderedIds, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'last_hit_at'  => date('Y-m-d H:i:s'),
                'updated_at'   => date('Y-m-d H:i:s'),
            ]);

            // 先写结果、`finally` 里再释放锁：等待方要能先看到缓存，否则「锁没了但结果还没写」
            // 的窗口会被判成「赢家异常」，白等 5 秒后拿到 429。
            if (is_string($token)) {
                $this->cacheKey->put($resultKey, $orderedIds, self::SEARCH_FLIGHT_RESULT_TTL_SECONDS);
            }

            return $orderedIds;
        } finally {
            // `false`（Valkey 不可用）与 `null`（没抢到锁）都没有持有锁，不需要释放。
            if (is_string($token)) {
                $this->singleFlight->release($lockKey, $token);
            }
        }
    }

    /**
     * ：等待方从 Valkey 拿到的 id 清单（赢家写的 `array<int, array{mid: int, id: int}>`）。
     * 形状不对的项直接丢弃，不把脏值带进分页。
     *
     * @param array<mixed> $raw
     *
     * @return array<int, array{mid: int, id: int}>
     */
    private function decodeFlightIds(array $raw): array
    {
        $ids = [];
        foreach ($raw as $entry) {
            if (is_array($entry) && isset($entry['mid'], $entry['id'])) {
                $ids[] = ['mid' => (int) $entry['mid'], 'id' => (int) $entry['id']];
            }
        }

        return $ids;
    }

    /** 采集新片时检查的热门结果缓存行数（v10 `VodSearch::$updateTopCount`）。 */
    private const COLLECT_TOP_ROWS = 50000;

    /** 热门结果缓存行清单在进程内复用的秒数（v10 同一清单缓存 1 小时）。 */
    private const COLLECT_TOP_ROWS_TTL = 3600;

    /** @var array{at: int, rows: array<int, array{search_key: string, word: string}>}|null */
    private ?array $collectTopRows = null;

    /**
     * 采集新增影片后把它追加进已缓存的搜索结果（，v10 `Collect.php:948` →
     * `VodSearch::checkAndUpdateTopResults($vod, true)`）：`search.vod_search_optimise` 含 `collect` 时，取命中数前 5 万的
     * `vod_search` 行，新片的匹配列（该行所属匹配轮廓的列：`name` 与配置的 `en`/`sub`，繁简变体都算，不区分大小写）含
     * 该行关键词的，把 `{mid:1, id}` 放到结果最前（v11 结果按更新时间倒序，新片最新；v10 按 id 追加在末尾），已在其中的不动。
     * 有改动时让 Valkey 层的搜索响应缓存失效。标签、演职员关联不在采集入库这一刻判断（v10 同样只看行上的字段）。
     *
     * @param array<string, mixed> $vod 新片的 `name`/`en`/`sub`
     */
    public function appendCollectedVod(int $vodId, array $vod): void
    {
        if ($vodId < 1 || !in_array('collect', (array) ($this->configService->get('search')['vod_search_optimise'] ?? ['frontend', 'collect']), true)) {
            return;
        }

        $now = time();
        if ($this->collectTopRows === null || $now - $this->collectTopRows['at'] >= self::COLLECT_TOP_ROWS_TTL) {
            /** @var array<int, array{search_key: string, word: string}> $rows */
            $rows                 = Db::name('vod_search')->field('search_key,word')->order('hit_count', 'desc')->order('last_hit_at', 'desc')->limit(self::COLLECT_TOP_ROWS)->select()->toArray();
            $this->collectTopRows = ['at' => $now, 'rows' => $rows];
        }

        $identity = $this->matchCacheIdentity();
        $changed  = false;
        foreach ($this->collectTopRows['rows'] as $row) {
            $word    = (string) $row['word'];
            $profile = match ((string) $row['search_key']) {
                md5($word . $identity)                                      => SearchMatchProfile::Native,
                md5(SearchMatchProfile::LegacyIndex->value . ':' . $word)   => SearchMatchProfile::LegacyIndex,
                md5(SearchMatchProfile::LegacySuggest->value . ':' . $word) => SearchMatchProfile::LegacySuggest,
                default                                                     => null,
            };
            if ($word === '' || $profile === null || !$this->vodMatchesWord($vod, $word, $profile)) {
                continue;
            }
            $changed = $this->prependCachedId((string) $row['search_key'], $vodId) || $changed;
        }

        if ($changed) {
            $this->cacheKey->bumpDomain('search');
        }
    }

    /**
     * @param array<string, mixed> $vod
     */
    private function vodMatchesWord(array $vod, string $word, SearchMatchProfile $profile): bool
    {
        foreach (ChineseVariants::variants($word) ?: [$word] as $variant) {
            foreach ($this->matchColumns('vod', $profile) as $column) {
                $value = $vod[$column] ?? '';
                if (is_string($value) && $value !== '' && mb_stripos($value, $variant) !== false) {
                    return true;
                }
            }
        }

        return false;
    }

    private function prependCachedId(string $searchKey, int $vodId): bool
    {
        /** @var array<string, mixed>|null $row */
        $row = Db::name('vod_search')->where('search_key', $searchKey)->field('result_ids')->find();
        if ($row === null) {
            return false;
        }
        $ids = $this->decodeIds($row['result_ids']);
        foreach ($ids as $entry) {
            if ($entry['mid'] === self::MID_MAP['vod'] && $entry['id'] === $vodId) {
                return false;
            }
        }
        $ids = array_slice([['mid' => self::MID_MAP['vod'], 'id' => $vodId], ...$ids], 0, self::MAX_CACHED_IDS);

        Db::name('vod_search')->where('search_key', $searchKey)->update([
            'result_ids'   => json_encode($ids, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'result_count' => count($ids),
        ]);

        return true;
    }

    private function isFresh(string $updatedAt, int $cacheMinutes): bool
    {
        $updatedTs = strtotime($updatedAt);

        return $updatedTs !== false && $updatedTs + $cacheMinutes * 60 > time();
    }

    /**
     * @return array<int, array{mid: int, id: int}>
     */
    private function decodeIds(mixed $raw): array
    {
        if (!is_string($raw) || $raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }

        $result = [];
        foreach ($decoded as $entry) {
            if (is_array($entry) && isset($entry['mid'], $entry['id'])) {
                $result[] = ['mid' => (int) $entry['mid'], 'id' => (int) $entry['id']];
            }
        }

        return $result;
    }

    /**
     * 现查七表 UNION（固定查 `self::MODULES` 全部 7 个模块，不受调用方
     * `module` 参数影响——`vod_search` 的 `search_key` 只由关键词决定，一次
     * 写入要覆盖该关键词后续所有 `module` 组合的请求），按既定排序取前
     * `MAX_CACHED_IDS` 条。
     *
     * @return array<int, array{mid: int, id: int}>
     */
    private function queryOrderedIds(string $wd, SearchMatchProfile $profile = SearchMatchProfile::Native): array
    {
        [$unionSql, $binds] = $this->buildUnion(self::MODULES, $wd, $profile);

        $rows = $this->query(
            "SELECT id, mid FROM ({$unionSql}) AS merged ORDER BY updated_at DESC, mid ASC, id DESC LIMIT " . self::MAX_CACHED_IDS,
            $binds,
        );

        return array_map(fn (array $row): array => ['mid' => (int) $row['mid'], 'id' => (int) $row['id']], $rows);
    }

    /**
     * @param array<int, int> $ids
     *
     * @return array<int, int>
     */
    private function normalizeExclude(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);

        return $ids;
    }

    /**
     * ：Meili 路径的分类排除 = 调用方给的隐藏分类 ∪ 生效禁用分类，进 Meili `filter`，
     * `total` 与分页随之正确（不靠 {@see self::fetchRowsForPage()} 事后裁行）。MySQL 路径由 {@see self::typeVisibleSql()} 把关。
     *
     * @param array<int, int> $excludeTypeIds
     *
     * @return array<int, int>
     */
    private function meiliExclude(array $excludeTypeIds = []): array
    {
        return $this->normalizeExclude(array_merge($excludeTypeIds, $this->typeVisibility->disabledTypeIds()));
    }

    /**
     * 去掉落在隐藏分类里的 vod/art/manga 命中（MySQL 路径；Meili 路径由 filter 完成）。
     * 其它模块没有同源的分类，原样保留。
     *
     * @param array<int, array{mid: int, id: int}> $entries
     * @param array<int, int>                      $excludeTypeIds
     *
     * @return array<int, array{mid: int, id: int}>
     */
    private function dropHiddenTypes(array $entries, array $excludeTypeIds): array
    {
        if ($excludeTypeIds === [] || $entries === []) {
            return $entries;
        }

        $idsByModule = [];
        foreach ($entries as $entry) {
            $module = $this->moduleForMid($entry['mid']);
            if (in_array($module, ['vod', 'art', 'manga'], true)) {
                $idsByModule[$module][] = $entry['id'];
            }
        }

        $hidden = [];
        foreach ($idsByModule as $module => $ids) {
            foreach (array_chunk($ids, 500) as $chunk) {
                foreach (Db::name($module)->whereIn('id', $chunk)->whereIn('type_id', $excludeTypeIds)->column('id') as $id) {
                    $hidden[$module . ':' . (int) $id] = true;
                }
            }
        }

        return array_values(array_filter(
            $entries,
            fn (array $entry): bool => !isset($hidden[$this->moduleForMid($entry['mid']) . ':' . $entry['id']]),
        ));
    }

    /**
     * @param array<int, array{mid: int, id: int}> $orderedIds
     * @param array<int, string>                   $modules
     *
     * @return array<int, array{mid: int, id: int}>
     */
    private function filterIdsForModules(array $orderedIds, array $modules): array
    {
        $wantedMids = $this->midsForModules($modules);

        return array_values(array_filter(
            $orderedIds,
            fn (array $entry): bool => in_array($entry['mid'], $wantedMids, true),
        ));
    }

    /**
     * `module` 名称 -> `mid` 数值，供 `MeiliSearchGateway` 拼 `filter`
     * 表达式用（单索引装 7 种内容，查询必须自带 `mid` 过滤，否则会搜到
     * 别的内容类型）。
     *
     * @param array<int, string> $modules
     *
     * @return array<int, int>
     */
    private function midsForModules(array $modules): array
    {
        return array_map(fn (string $module): int => self::MID_MAP[$module], $modules);
    }

    /**
     * ：vod/art/manga 的 SQL 可见性条件追加 `AND type_id NOT IN (生效禁用分类)`；其它模块没有分类状态口径，返回空串。
     * id 全部来自 `type` 表并强转 int，直接拼进 SQL 不需要占位符。
     */
    private function typeVisibleSql(string $module): string
    {
        if (!in_array($module, ['vod', 'art', 'manga'], true)) {
            return '';
        }
        $ids = $this->typeVisibility->disabledTypeIds();
        if ($ids === []) {
            return '';
        }

        return ' AND type_id NOT IN (' . implode(',', array_map('intval', $ids)) . ')';
    }

    /**
     * 按 `$pageIds` 给定的顺序批量取回展示所需列；仍然带 `status = 1 AND
     * recycled_at IS NULL` 过滤（防御性双保险——主可见性把关点在
     * `queryOrderedIds()`/`buildUnion()`，这里是防止 `cache_minutes` 窗口内
     * 内容被下架后仍然显示）。命中不足时静默跳过缺失项，不报错、不补位。
     *
     * @param array<int, array{mid: int, id: int}> $pageIds
     *
     * @return array<int, array<string, mixed>>
     */
    private function fetchRowsForPage(array $pageIds): array
    {
        if ($pageIds === []) {
            return [];
        }

        $idsByMid = [];
        foreach ($pageIds as $entry) {
            $idsByMid[$entry['mid']][] = $entry['id'];
        }

        $rowsByKey = [];
        foreach ($idsByMid as $mid => $ids) {
            $module       = $this->moduleForMid($mid);
            $placeholders = implode(',', array_fill(0, count($ids), '?'));

            $rows = $this->query(
                "SELECT id, {$this->envelopeSelectList($module, $mid)} "
                . "FROM `{$module}` WHERE status = 1 AND recycled_at IS NULL{$this->typeVisibleSql($module)} AND id IN ({$placeholders})",
                array_map('strval', $ids),
            );

            foreach ($rows as $row) {
                $rowsByKey[$mid . ':' . $row['id']] = $row;
            }
        }

        $ordered = [];
        foreach ($pageIds as $entry) {
            $key = $entry['mid'] . ':' . $entry['id'];
            if (isset($rowsByKey[$key])) {
                $ordered[] = $rowsByKey[$key];
            }
        }

        return $ordered;
    }

    /**
     * 公共信封列的 SELECT 片段（不含 `id`，调用方自己拼在前面）：
     * `{mid} AS mid, type_id, name, pic, pic_thumb, remarks, score, hits,
     * updated_at`。`type_id`/`pic_thumb` 按 `HAS_TYPE_ID`/`HAS_PIC_THUMB`
     * 对没有对应列的模块补字面量默认值（`0`/`''`），保证跨模块 UNION 与
     * 批量取行两处都能对齐成同一组列——`buildUnion()`/`fetchRowsForPage()`
     * 共用本方法，不重复写两遍列表。
     */
    private function envelopeSelectList(string $module, int $mid): string
    {
        $typeIdExpr   = in_array($module, self::HAS_TYPE_ID, true) ? 'type_id' : '0';
        $picThumbExpr = in_array($module, self::HAS_PIC_THUMB, true) ? 'pic_thumb' : "''";

        return "{$mid} AS mid, {$typeIdExpr} AS type_id, name, pic, {$picThumbExpr} AS pic_thumb, "
            . 'remarks, score, hits, updated_at';
    }

    /**
     * `php think search:cache-clear`（5B 计划「过期清理命令」）唯一调用方。
     * 过期判定与 `resolveOrderedIds()` 里 `isFresh()` 同一套边界（互补条件：
     * `isFresh()` 判"新鲜"用 `>`，这里删除用 `<=`，两者合起来覆盖全部情况
     * 不重不漏）：`updated_at <= now - cache_minutes 分钟` 即过期，只删过期
     * 行，未过期行不动。无状态——不读写节点本地磁盘，每次运行现查配置、
     * 现算截止时间。
     */
    public function clearExpiredCache(): int
    {
        $cacheMinutes = max(1, (int) $this->configService->get('search')['cache_minutes']);
        $cutoff       = date('Y-m-d H:i:s', time() - $cacheMinutes * 60);

        return (int) Db::name('vod_search')->where('updated_at', '<=', $cutoff)->delete();
    }

    /**
     * `think\facade\Db` 没有声明 `query()`（`@mixin DbManager` 只覆盖
     * `DbManager` 自身的方法，`query()` 是运行时经 `__call()` 转发给底层
     * `ConnectionInterface` 的动态方法，PHPStan 看不到）。`Db::connect()`
     * 静态声明返回 `ConnectionInterface`，同样没有 `query()`；这里显式标注
     * 成实际运行时的 `PDOConnection`（本仓库固定 mysql 驱动，同
     * `tests/Pest.php` `resetDbState()` 的既有写法）。
     *
     * @param array<int, string> $binds
     *
     * @return array<int, array<string, mixed>>
     */
    private function query(string $sql, array $binds): array
    {
        /** @var PDOConnection $connection */
        $connection = Db::connect();

        return $connection->query($sql, $binds);
    }

    /**
     * 拼出多模块 UNION ALL 子查询：每个模块一段 `SELECT`（信封列见
     * `envelopeSelectList()`），仅可见内容（`status=1 且 recycled_at IS
     * NULL`），参与字段由 matchColumns() 和 allowsMatch() 按匹配轮廓决定。
     * 标签仅在对应轮廓允许时关联 content_tag/tag；演职员仅对 vod 生效，
     * 演员限定 role=1，导演限定 role=2，不包含编剧与幕后。
     *
     * 表名来自 `self::MODULES`/`self::MID_MAP` 固定白名单（不是用户输入
     * `$modules` 原样拼接前先经过 `resolveModules()` 收窄到这个白名单内），
     * 不存在 SQL 注入风险；`mid` 字面量同理来自固定映射表。
     *
     * @param array<int, string> $modules
     *
     * @return array{0: string, 1: array<int, string>}
     */
    private function buildUnion(array $modules, string $wd, SearchMatchProfile $profile = SearchMatchProfile::Native): array
    {
        // （v10 `mac_search_wd_like`）：原词与繁简变体各匹配一遍；`variants()` 对非空 `$wd` 至少含原词。
        $likes = array_map(static fn (string $v): string => '%' . addcslashes($v, "%_\\") . '%', ChineseVariants::variants($wd) ?: [$wd]);

        $selects = [];
        $binds   = [];

        foreach ($modules as $module) {
            $mid = self::MID_MAP[$module];

            $columnConds = [];
            foreach ($likes as $like) {
                foreach ($this->matchColumns($module, $profile) as $column) {
                    $columnConds[] = "`{$module}`.`{$column}` LIKE ?";
                    $binds[]       = $like;
                }
            }

            $condition = '(' . implode(' OR ', $columnConds);
            if ($this->allowsMatch($module, 'tag', $profile)) {
                $condition .= " OR EXISTS (SELECT 1 FROM content_tag ct JOIN tag t ON t.id = ct.tag_id WHERE ct.mid = {$mid} AND ct.rid = `{$module}`.id AND (" . implode(' OR ', array_fill(0, count($likes), 't.name LIKE ?')) . '))';
                array_push($binds, ...$likes);
            }

            if ($module === 'vod' && ($this->allowsMatch('vod', 'actor', $profile) || $this->allowsMatch('vod', 'director', $profile))) {
                $roles = [];
                if ($this->allowsMatch('vod', 'actor', $profile)) {
                    $roles[] = '1';
                }
                if ($this->allowsMatch('vod', 'director', $profile)) {
                    $roles[] = '2';
                }
                $condition .= ' OR EXISTS (SELECT 1 FROM vod_person vp WHERE vp.vod_id = `vod`.id AND vp.role IN (' . implode(',', $roles) . ') AND (' . implode(' OR ', array_fill(0, count($likes), 'vp.name LIKE ?')) . '))';
                array_push($binds, ...$likes);
            }

            $condition .= ')';

            $selects[] = "SELECT id, {$this->envelopeSelectList($module, $mid)} "
                . "FROM `{$module}` WHERE status = 1 AND recycled_at IS NULL{$this->typeVisibleSql($module)} AND {$condition}";
        }

        return [implode(' UNION ALL ', $selects), $binds];
    }

    /** @return array<int, string> */
    private function matchColumns(string $module, SearchMatchProfile $profile): array
    {
        if ($profile === SearchMatchProfile::LegacyIndex) {
            return ['vod' => ['name', 'en'], 'art' => ['name', 'sub'], 'manga' => ['name', 'en']][$module] ?? ['name', 'en'];
        }
        if ($profile === SearchMatchProfile::LegacySuggest) {
            return ['vod' => ['name', 'en'], 'art' => ['name', 'en'], 'manga' => ['name', 'en', 'sub'], 'topic' => ['name', 'en', 'sub'], 'website' => ['name', 'en'], 'actor' => ['name', 'en'], 'role' => ['name', 'en']][$module] ?? ['name', 'en'];
        }
        if ($module === 'topic') {
            return ['name', 'en', 'sub'];
        }
        if (in_array($module, ['actor', 'role', 'website'], true)) {
            return ['name', 'en'];
        }
        $configured = ['name'];
        $defaults   = ['vod' => ['en', 'sub'], 'art' => ['en', 'sub'], 'manga' => []];
        foreach ((array) ($this->configService->get('search')['match_' . $module] ?? $defaults[$module] ?? []) as $column) {
            if (in_array($column, ['en', 'sub'], true)) {
                $configured[] = $column;
            }
        }
        return array_values(array_unique($configured));
    }

    private function allowsMatch(string $module, string $option, SearchMatchProfile $profile): bool
    {
        if ($profile === SearchMatchProfile::LegacyIndex) {
            if ($module === 'vod' && in_array($option, ['actor', 'director'], true)) {
                return true;
            }
            return in_array($module, ['vod', 'art', 'manga'], true) && $option === 'tag';
        }
        if ($profile === SearchMatchProfile::LegacySuggest) {
            return false;
        }
        return in_array($option, (array) ($this->configService->get('search')['match_' . $module] ?? []), true);
    }

    private function matchCacheIdentity(): string
    {
        $config   = $this->configService->get('search');
        $defaults = ['match_vod' => ['en', 'sub'], 'match_art' => ['en', 'sub'], 'match_manga' => []];
        $matching = [];
        foreach ($defaults as $key => $default) {
            $matching[$key] = $config[$key] ?? $default;
        }

        return $matching === $defaults ? '' : ':' . hash('sha256', (string) json_encode($matching));
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function formatItem(array $row): array
    {
        return [
            'id'         => (int) $row['id'],
            'module'     => $this->moduleForMid((int) $row['mid']),
            'type_id'    => (int) $row['type_id'],
            'name'       => (string) $row['name'],
            'pic'        => (string) $row['pic'],
            'pic_thumb'  => (string) $row['pic_thumb'],
            'remarks'    => (string) $row['remarks'],
            'score'      => (float) $row['score'],
            'hits'       => (int) $row['hits'],
            'updated_at' => $row['updated_at'],
        ];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function formatSuggestItem(array $row): array
    {
        return [
            'id'     => (int) $row['id'],
            'module' => $this->moduleForMid((int) $row['mid']),
            'name'   => (string) $row['name'],
            'pic'    => (string) $row['pic'],
        ];
    }

    private function moduleForMid(int $mid): string
    {
        $flipped = array_flip(self::MID_MAP);

        return (string) $flipped[$mid];
    }
}
