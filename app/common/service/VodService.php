<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\AnnexMid;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\plugin\HookDispatcher;
use app\common\plugin\PluginRegistry;
use app\common\service\collect\PlayListCodec;
use app\common\service\content\ContentI18nRepository;
use app\common\service\content\ContentTaxonomyReader;
use app\common\service\content\DiskImageCleaner;
use app\common\service\content\DuplicateNameCleaner;
use app\common\service\content\RecycleBinService;
use app\common\service\content\SeoAiStatusReader;
use app\common\service\content\SequenceNumberAllocator;
use app\common\service\contentbatch\FilterBatchable;
use app\common\service\search\MeiliMid;
use app\common\service\search\MeiliSyncService;
use app\common\util\CacheKey;
use app\common\util\ChineseVariants;
use app\common\util\ContentProtocol;
use app\common\util\ContentUptime;
use app\common\util\DeadlockRetry;
use app\common\util\DeferredPage;
use app\common\util\FormatCharGuard;
use app\common\util\HtmlSanitizer;
use app\common\util\ImageProtocol;
use app\common\util\Pinyin;
use app\common\util\RequestKeyName;
use app\common\util\UrlSchemeGuard;
use app\common\validate\ConcernsStrictIntegers;
use DateTimeImmutable;
use Exception;
use think\db\BaseQuery;
use think\facade\Db;

/**
 * 影片核心（阶段 2B「影片核心」计划）：保存（含拆分表、审核、定时发布）、
 * 详情、列表、回收站、物理删除。
 *
 * Controller 只做「校验形状 → 调本 Service → ApiResponse」；本类负责全部
 * 业务规则：严格入参校验（未知键/`null`/类型混入/上限一律 422）、派生字段
 * （`en`/`letter`/`blurb`/`type_id_1`/`has_plot`）、审核与定时发布顺序
 * （委托 `VodAuditService` 纯函数）、单事务内主表与全部拆分表落库（先删后
 * 插）、回收站限制、物理删除时清理本站图片。
 */
final class VodService implements FilterBatchable
{
    use ConcernsStrictIntegers;

    /** `vod_i18n` 的可译字段（ 补 v10 `mac_content_lang_fields('vod')` 的 tag/class/area/lang/version/state；v10 `vod_lang` 的键是 `language`，`lang` 已是语言代码列）。 */
    private const I18N_FIELDS = ['name', 'sub', 'blurb', 'remarks', 'content', 'tag', 'class', 'area', 'language', 'version', 'state'];

    /** `PUT`/`POST` 顶层允许的键——评分字段（score/score_all/score_num）与服务端
     * 派生字段（`type_id_1`/`has_plot`/`recycled_at`/`created_at`/`updated_at`）
     * 不在其中，出现即 422（未知键）；人气字段（hits/up/down，）在此开放，
     * 但只在请求带了该键时写入，见 `COUNTER_FIELDS`。 */
    private const ALLOWED_TOP_LEVEL_KEYS = [
        'type_id', 'group_id', 'name', 'sub', 'en', 'letter', 'color',
        'pic', 'pic_thumb', 'pic_slide', 'pic_original', 'pic_screenshot',
        'blurb', 'remarks', 'pubdate', 'published_at',
        'total', 'serial', 'tv', 'weekday', 'area', 'lang', 'year', 'version', 'state', 'author',
        'jump_url', 'tpl', 'tpl_play', 'tpl_down',
        'is_end', 'is_locked', 'level', 'copyright',
        'points', 'points_play', 'points_down', 'duration', 'try_see',
        'douban_id', 'douban_score', 'reurl',
        'pwd', 'pwd_url', 'pwd_play', 'pwd_play_url', 'pwd_down', 'pwd_down_url',
        'content', 'status', 'audit_remark',
        'play_sources', 'down_sources', 'persons', 'plots', 'tags', 'classes', 'i18n',
        // ：关联内容（v10 `*_rel_*`），见 ContentRelationService。
        'relations',
        // ：v10 后台影片表单可手改的人气字段（点击/顶/踩）。
        'hits', 'hits_day', 'hits_week', 'hits_month', 'up', 'down',
    ];

    /**
     * 钩子点"内容保存前"（`PluginRegistry::HOOK_VOD_BEFORE_SAVE`）允许
     * 插件修改的字段白名单——只开放描述性字段，插件返回其它键（比如
     * `status`/`points`/`mid`）会被丢弃，不参与合并（取舍 6）。
     *
     * @var array<int, string>
     */
    private const HOOK_BEFORE_SAVE_MUTABLE_FIELDS = ['blurb', 'remarks', 'content', 'tags'];

    /** 单行文本字段：键 => 列宽。全部经 trim + `FormatCharGuard`。 */
    private const STRING_FIELDS = [
        'sub'          => 255, 'color' => 6, 'pic' => 1024, 'pic_thumb' => 1024, 'pic_slide' => 1024,
        'pic_original' => 1024, 'remarks' => 100, 'pubdate' => 100, 'serial' => 20, 'tv' => 30,
        'weekday'      => 30, 'area' => 20, 'lang' => 20, 'version' => 30, 'state' => 30, 'author' => 60,
        'tpl'          => 30, 'tpl_play' => 30, 'tpl_down' => 30, 'duration' => 10, 'reurl' => 255,
        'pwd'          => 10, 'pwd_url' => 255, 'pwd_play' => 10, 'pwd_play_url' => 255,
        'pwd_down'     => 10, 'pwd_down_url' => 255,
    ];

    /** 非负整数字段：键 => 上限（下限恒为 0）。 */
    private const UINT_FIELDS = [
        'group_id' => 65535, 'total' => 16777215, 'year' => 65535,
        'is_end'   => 1, 'is_locked' => 1, 'level' => 255, 'copyright' => 1,
        'points'   => 65535, 'points_play' => 65535, 'points_down' => 65535,
        'try_see'  => 65535, 'douban_id' => 4294967295,
    ];

    /**
     * 人气字段：键 => 列宽上限。只在请求带了该键时写入——
     * 不带时不回写读到的旧值，免得覆盖编辑期间采集/前台并发累加的点击数。
     * `hits*` 是 int unsigned，`up`/`down` 是 mediumint unsigned。
     */
    private const COUNTER_FIELDS = [
        'hits' => 4294967295, 'hits_day' => 4294967295, 'hits_week' => 4294967295, 'hits_month' => 4294967295,
        'up'   => 16777215, 'down' => 16777215,
    ];

    private const URL_OR_EMPTY = '/^($|https?:\/\/\S+$|\/(?!\/|\\\\)\S*$)/D';

    /**
     * 独立审核 QA 修复第二轮 P2：`reurl`/`pwd_url`/`pwd_play_url`/
     * `pwd_down_url` 这几个裸 url 字段此前完全没有协议校验，
     * `javascript:` 明文就能入库——非空时复用 `UrlSchemeGuard`，只允许
     * `http`/`https` 或不带协议头的相对/协议相对地址。
     *
     * @var array<int, string>
     */
    private const GENERIC_URL_KEYS = ['reurl', 'pwd_url', 'pwd_play_url', 'pwd_down_url'];

    private const MAX_PLAY_SOURCES     = 255;
    private const MAX_URLS_PER_SOURCE  = 5000;
    private const MAX_TOTAL_URLS       = 20000;
    private const MAX_PERSONS_PER_ROLE = 200;
    private const MAX_TAGS             = 50;
    private const MAX_CLASSES          = 50;
    private const MAX_PLOTS            = 5000;
    private const MAX_SCREENSHOTS      = 50;

    /** `sid`/`nid` 的取值上限（阶段 2F 计划），对应 `vod_play_source.sid`/
     * `vod_down_source.sid`（tinyint unsigned）与 `vod_play_url.nid`/
     * `vod_down_url.nid`（smallint unsigned）的列宽。 */
    private const MAX_SID = 255;
    private const MAX_NID = 65535;

    private const ROLE_MAP = ['actor' => 1, 'director' => 2, 'writer' => 3, 'behind' => 4];

    /** 阶段 2C「影片后台列表筛选与批量操作」计划新增：批量端点常量。 */
    private const ALLOWED_BATCH_KEYS = [
        'ids', 'filter', 'set', 'remove_play_flag', 'remove_down_flag', 'rename_play_flag', 'replace',
        'recycle', 'restore', 'delete',
    ];

    private const ALLOWED_SET_KEYS = [
        'level', 'is_locked', 'copyright', 'points_play', 'points_down', 'type_id',
        'status', 'audit_remark', 'published_at', 'hits_random', 'tags',
    ];

    private const BATCH_CHUNK_SIZE = 1000;
    private const BATCH_MAX_DELETE = 1000;

    /** `replace` 操作允许的字段白名单（主表列 + `play_url`/`down_url` 两个虚拟字段）。 */
    private const REPLACE_FIELDS = [
        'name', 'sub', 'en', 'remarks', 'blurb', 'content', 'pic', 'pic_thumb', 'pic_slide',
        'area', 'lang', 'state', 'version', 'tv', 'pubdate', 'author', 'play_url', 'down_url',
        'actor', 'director',
    ];

    /** `replace` 操作的主表列字段 => 列宽（`play_url`/`down_url` 不是主表列，单独处理）。 */
    private const REPLACE_FIELD_MAX_LENGTH = [
        'name'  => 255, 'sub' => 255, 'en' => 255, 'remarks' => 100, 'blurb' => 255, 'content' => 16777215,
        'pic'   => 1024, 'pic_thumb' => 1024, 'pic_slide' => 1024, 'area' => 20, 'lang' => 20,
        'state' => 30, 'version' => 30, 'tv' => 30, 'pubdate' => 100, 'author' => 60,
    ];

    public function __construct(
        private readonly TagService $tagService,
        private readonly AutoTagService $autoTagService,
        private readonly KlassService $klassService,
        private readonly VodAuditRuleService $auditRuleService,
        private readonly CacheKey $cacheKey,
        private readonly ContentI18nRepository $i18nRepository,
        private readonly ContentTaxonomyReader $taxonomyReader,
        private readonly ContentRelationService $contentRelationService,
        private readonly RecycleBinService $recycleBinService,
        private readonly DiskImageCleaner $diskImageCleaner,
        private readonly MeiliSyncService $meiliSyncService,
        private readonly PageCacheInvalidator $pageCacheInvalidator,
        private readonly VodAuditRuleHitService $auditRuleHitService,
        private readonly HookDispatcher $hookDispatcher,
        private readonly ConfigService $configService,
    ) {
    }

    /**
     * ：`$skipPublicCacheInvalidation` 只给采集入库用。作者 2026-11-09 的取舍：
     * 采集是一条一条写的，每写一条就 `bumpDomain('vod')` 会让影片公开缓存几乎没有存活时间；
     * 于是采集这次保存不推动影片缓存作废，公开数据最多晚 10 分钟（`DataCache::VOD_PUBLIC_MAX_TTL_SECONDS`）。
     * 后台手工保存、批量、回收站、导入一律不传这个开关，行为不变。
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function create(array $data, bool $skipPublicCacheInvalidation = false): array
    {
        return $this->save(null, $data, $skipPublicCacheInvalidation);
    }

    /**
     * 同上：`$skipPublicCacheInvalidation` 只有采集入库传 `true`。
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function update(int $id, array $data, bool $skipPublicCacheInvalidation = false): array
    {
        return $this->save($id, $data, $skipPublicCacheInvalidation);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function save(?int $id, array $data, bool $skipPublicCacheInvalidation = false): array
    {
        // ：`uptag` 用云服务关键词覆盖标签（v10「更新标签」勾选），先于未知键校验处理并去掉该键。
        $data = $this->autoTagService->applyUptag(1, $id, $data);
        // ：v10「更新时间」勾选，取出后再做未知键校验。
        $uptime = ContentUptime::pull($data);
        $this->assertNoUnknownKeys($data, self::ALLOWED_TOP_LEVEL_KEYS);

        // 钩子点"内容保存前"（阶段 18「插件体系」计划任务包 18A，取舍 6：
        // 插件不得直接写内容表，只能通过修改这里的 $data 让本方法继续走
        // 正常的校验/写入路径）。放在事务外、字段合并前——可改字段限定
        // 为一个白名单，只允许描述性字段，防止插件覆盖 id/mid/status 等
        // 结构字段；插件返回其它键会被静默丢弃，不参与合并。
        $beforeSaveResult = $this->hookDispatcher->filter(PluginRegistry::HOOK_VOD_BEFORE_SAVE, ['id' => $id, 'data' => $data]);
        if (is_array($beforeSaveResult) && is_array($beforeSaveResult['data'] ?? null)) {
            $mutable = array_intersect_key($beforeSaveResult['data'], array_flip(self::HOOK_BEFORE_SAVE_MUTABLE_FIELDS));
            $data    = array_merge($data, $mutable);
        }

        $tagNames   = array_key_exists('tags', $data) ? $this->normalizeNameList($data['tags'], self::MAX_TAGS) : [];
        $classNames = array_key_exists('classes', $data) ? $this->normalizeNameList($data['classes'], self::MAX_CLASSES) : [];

        // 计划做法第 2 条第 1 点：find-or-create 在事务外先做（自动提交），
        // 不在下面整个写事务的死锁重试范围内。
        $tagIds   = $this->tagService->resolveIds($tagNames);
        $classIds = $this->klassService->resolveIds(1, $classNames);

        // ：缺省＝不动库里的关联；提交＝全量替换（存在性校验在事务外，同 tags/classes）。
        $relations = array_key_exists('relations', $data) ? $this->contentRelationService->normalize($data['relations'], [1, 2]) : null;
        unset($data['relations']);

        /** @var array{vod_id: int, hit: array{rule_id: int, rule_name: string, action: int, vod_name: string, remark: string}|null} $persisted */
        $persisted = DeadlockRetry::run(function () use ($id, $data, $tagIds, $classIds, $uptime, $relations): array {
            return Db::transaction(function () use ($id, $data, $tagIds, $classIds, $uptime, $relations): array {
                $persisted = $this->persist($id, $data, $tagIds, $classIds, $uptime);
                if ($relations !== null) {
                    $this->contentRelationService->write(1, $persisted['vod_id'], $relations);
                }

                return $persisted;
            });
        });
        $vodId = $persisted['vod_id'];

        // ：采集入库跳过影片域作废（公开数据最多晚 10 分钟）；其余调用方不传开关，照旧立即失效。
        if (!$skipPublicCacheInvalidation) {
            $this->cacheKey->bumpDomain('vod');
        }
        $this->meiliSyncService->syncOne(MeiliMid::VOD, $vodId);

        // 阶段 17 任务包 17F「审核规则命中可观测性」：命中记录走异步缓冲，
        // 不在事务内写（同上面 cacheKey/meiliSync 两处既有非事务性动作的
        // 既定顺序——事务重试时 persist() 会被重跑，只有事务真正提交成功、
        // DeadlockRetry::run() 返回之后才是这次保存唯一确定发生过的一次，
        // 这里落的 $persisted['hit'] 才对应最终真正落库的那一次）。
        if ($persisted['hit'] !== null) {
            $hit = $persisted['hit'];
            $this->auditRuleHitService->record(
                $hit['rule_id'],
                $hit['rule_name'],
                $hit['action'],
                $vodId,
                $hit['vod_name'],
                $hit['remark'],
            );
        }

        $detail = $this->detail($vodId);
        // ：同上——采集入库不清该片、所属分类、首页的页面缓存标签（页面缓存可能旧到该页自己的 TTL，
        // 详见 issue 的「已知限制」）；后台保存仍然立即清。
        if (!$skipPublicCacheInvalidation) {
            $this->pageCacheInvalidator->invalidateContent('vod', $vodId, (int) $detail['type_id']);
        }

        // 钩子点"内容保存后"（阶段 18「插件体系」计划任务包 18A）：纯
        // 通知式，插件返回值被忽略。放在 DeadlockRetry::run() 返回之后，
        // 不在事务内——事务重试时 persist() 会被重跑，只有这里才是这次
        // 保存唯一确定发生过的一次（同上面 cacheKey/meiliSync/审核命中
        // 三处既有非事务性动作的既定顺序）。
        $this->hookDispatcher->notify(PluginRegistry::HOOK_VOD_AFTER_SAVE, ['id' => $vodId, 'detail' => $detail]);

        return $detail;
    }

    /**
     * 单事务内完成：锁主表行 → 合并/校验全部字段 → 审核与定时发布顺序 →
     * 写主表 → 按 vod_id 先删后插全部拆分表 → 写 `content_tag`/`content_class` →
     * upsert/删除 `vod_i18n`。
     *
     * @param array<string, mixed> $data
     * @param array<int, int>      $tagIds
     * @param array<int, int>      $classIds
     *
     * @return array{vod_id: int, hit: array{rule_id: int, rule_name: string, action: int, vod_name: string, remark: string}|null}
     */
    private function persist(?int $id, array $data, array $tagIds, array $classIds, bool $uptime = true): array
    {
        $isNew = $id === null;
        $now   = date('Y-m-d H:i:s');

        $existing = null;
        if (!$isNew) {
            $existing = Db::name('vod')->where('id', $id)->lock(true)->find();
            if ($existing === null || $existing['recycled_at'] !== null) {
                throw new ApiException(ErrorCode::NotFound);
            }
        }

        // ---- 分类：type_id 必须存在且 mid=1，否则 422 vod_type_invalid ----
        [$typeId, $typeId1] = $this->resolveType($data, $existing, $isNew);

        // ---- 单行文本/数值字段：合并（未提交的键沿用现有行，新增沿用默认值）----
        $attributes = ['type_id' => $typeId, 'type_id_1' => $typeId1];

        foreach (self::STRING_FIELDS as $key => $maxLength) {
            $value = $this->mergeGuardedString($data, $existing, $key, $maxLength);

            // 独立审核 QA 修复第二轮 P2：reurl/pwd_url/pwd_play_url/
            // pwd_down_url 非空时也要过协议白名单，只允许 http/https 或
            // 不带协议头的相对/协议相对地址——上面只做了长度/字符校验，
            // 未做协议判定。
            //
            // 独立审核 QA 修复针对性复核 P1-b：只在本次请求显式提交了这个
            // 键时才做协议判定，未提交时 $value 是沿用库里的旧值（同
            // `mergeGuardedString()` 的合并语义），旧值哪怕是历史遗留的
            // `ftp://...` 也不该在只改其它字段的 PUT 请求里被连带拒绝。
            if (array_key_exists($key, $data) && in_array($key, self::GENERIC_URL_KEYS, true) && $value !== '' && !UrlSchemeGuard::isAllowedScheme($value, UrlSchemeGuard::GENERIC_URL_SCHEMES)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }

            $attributes[$key] = $value;
        }

        foreach (self::UINT_FIELDS as $key => $max) {
            $attributes[$key] = $this->mergeUint($data, $existing, $key, $max);
        }

        foreach (self::COUNTER_FIELDS as $key => $max) {
            if (array_key_exists($key, $data)) {
                $attributes[$key] = $this->mergeUint($data, $existing, $key, $max);
            }
        }

        $attributes['jump_url']       = $this->mergeUrl($data, $existing, 'jump_url', 150);
        $attributes['douban_score']   = $this->mergeScore($data, $existing);
        $attributes['pic_screenshot'] = $this->mergeScreenshots($data, $existing);

        $name = $this->mergeGuardedString($data, $existing, 'name', 255);
        if (trim($name) === '') {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $attributes['name'] = $name;

        $content               = $this->mergeContent($data, $existing);
        $attributes['content'] = $content;

        $attributes['en']     = $this->resolveEn($data, $existing, $name);
        $attributes['letter'] = $this->resolveLetter($data, $existing, $attributes['en']);
        $attributes['blurb']  = $this->resolveBlurb($data, $existing, $content);

        // ---- 拆分数据：数组缺省视为清空（全量替换语义，与 PUT 合并语义不同的原因）----
        $playSources = array_key_exists('play_sources', $data)
            ? $this->normalizeSourceList($data['play_sources'], UrlSchemeGuard::PLAY_URL_SCHEMES)
            : [];
        $downSources = array_key_exists('down_sources', $data)
            ? $this->normalizeSourceList($data['down_sources'], UrlSchemeGuard::DOWN_URL_SCHEMES)
            : [];

        $totalUrls = array_sum(array_map(static fn (array $s): int => count($s['urls']), $playSources))
            + array_sum(array_map(static fn (array $s): int => count($s['urls']), $downSources));
        if ($totalUrls > self::MAX_TOTAL_URLS) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $persons = array_key_exists('persons', $data) ? $this->normalizePersons($data['persons']) : [];
        $plots   = array_key_exists('plots', $data) ? $this->normalizePlots($data['plots']) : [];
        $i18n    = array_key_exists('i18n', $data) ? $this->normalizeI18n($data['i18n']) : [];

        $attributes['has_plot'] = $plots === [] ? 0 : 1;

        // ---- 审核 + 定时发布（严格按计划顺序：驳回/定时前置校验 → normalizePublish → applyAudit）----
        [$rawStatus, $auditRemark, $publishedAtInput] = $this->resolveAuditInputs($data, $existing, $isNew);

        // 独立审核第一轮 P2-1：三条前置校验、以及 normalizePublish() 对
        // status/published_at 的互相校正，只在本次请求显式提交了 status 或
        // published_at 其中之一时才生效。否则会出现——一条 status=4、
        // published_at 已经到期但 vod:publish-due 还没来得及跑的影片，只改
        // 无关字段（如 name）也会：(a) 命中 vod_publish_time_future 前置校验
        // 被拒绝为 422，或即便放过检查 (b) normalizePublish() 把它悄悄降级成
        // status=3 草稿、清空 published_at，导致这条本该被 publish-due 捡走
        // 上架的影片再也上不了架。两个字段都未提交时，status/published_at
        // 原样透传（等价于 normalizePublish() 的恒等函数），不经过任何前置
        // 校验与互相校正；一旦提交了其中之一，走原有的严格校验+校正逻辑。
        $statusOrPublishTouched = array_key_exists('status', $data) || array_key_exists('published_at', $data);

        if ($statusOrPublishTouched) {
            if ($rawStatus === 2 && trim($auditRemark) === '') {
                throw new ApiException(ErrorCode::VodRejectRemarkRequired);
            }
            if ($rawStatus === 4) {
                if ($publishedAtInput === null) {
                    throw new ApiException(ErrorCode::VodPublishTimeRequired);
                }
                if ($publishedAtInput <= $now) {
                    throw new ApiException(ErrorCode::VodPublishTimeFuture);
                }
            }

            $normalized = VodAuditService::normalizePublish($rawStatus, $publishedAtInput, $now);
        } else {
            $normalized = ['status' => $rawStatus, 'published_at' => $publishedAtInput];
        }

        $rules  = $this->auditRuleService->enabledRules();
        $result = VodAuditService::applyAudit(
            $normalized['status'],
            $auditRemark,
            $isNew,
            $rules,
            $name,
            (string) ($attributes['sub'] ?? ''),
            (string) ($attributes['pic'] ?? ''),
            (string) ($attributes['pic_thumb'] ?? ''),
        );

        // 阶段 17 任务包 17F：命中了哪条规则（`applyAudit()` 只知道 id），
        // 从同一份已经在内存里的 `$rules`（`enabledRules()` 已带 name/action）
        // 按 id 查回规则名与规则自身的 action，不再多打一次库——命中记录要
        // 写的正是"这条规则当时配的 action"，不是本次请求最终落库的
        // `$result['status']`（二者在 action=0 时不相等）。
        $hit = null;
        if ($result['rule_id'] !== null) {
            $matchedRule = null;
            foreach ($rules as $rule) {
                if ($rule['id'] === $result['rule_id']) {
                    $matchedRule = $rule;

                    break;
                }
            }

            if ($matchedRule !== null) {
                $hit = [
                    'rule_id'   => $matchedRule['id'],
                    'rule_name' => $matchedRule['name'],
                    'action'    => $matchedRule['action'],
                ];
            }
        }

        $attributes['status']       = $result['status'];
        $attributes['audit_remark'] = $result['remark'];
        $attributes['published_at'] = $result['status'] === 1 ? null : $normalized['published_at'];

        if ($isNew) {
            $attributes['created_at'] = $now;
            $attributes['updated_at'] = $now;
            $vodId                    = (int) Db::name('vod')->insertGetId($attributes);
        } else {
            if ($uptime) {
                $attributes['updated_at'] = $now;
            }
            Db::name('vod')->where('id', $id)->update($attributes);
            $vodId = (int) $id;
        }

        $this->writeSources($vodId, 'vod_play_source', 'vod_play_url', $playSources);
        $this->writeSources($vodId, 'vod_down_source', 'vod_down_url', $downSources);
        $this->writePersons($vodId, $persons);
        $this->writePlots($vodId, $plots);

        $this->tagService->attachIds(1, $vodId, $tagIds);
        $this->klassService->attachIds(1, $vodId, $classIds);

        $this->writeI18n($vodId, $i18n, $now);

        return [
            'vod_id' => $vodId,
            'hit'    => $hit === null ? null : [
                'rule_id'   => $hit['rule_id'],
                'rule_name' => $hit['rule_name'],
                'action'    => $hit['action'],
                'vod_name'  => $name,
                'remark'    => (string) $attributes['audit_remark'],
            ],
        ];
    }

    /**
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $existing
     *
     * @return array{0: int, 1: int}
     */
    private function resolveType(array $data, ?array $existing, bool $isNew): array
    {
        if (array_key_exists('type_id', $data)) {
            if ($data['type_id'] === null || !$this->strictPosInt($data['type_id'])) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $typeId = (int) $data['type_id'];
        } elseif ($isNew) {
            throw new ApiException(ErrorCode::ValidationFailed);
        } else {
            /** @var array<string, mixed> $existing */
            return [(int) $existing['type_id'], (int) $existing['type_id_1']];
        }

        $type = Db::name('type')->where('id', $typeId)->find();
        if ($type === null || (int) $type['mid'] !== 1) {
            throw new ApiException(ErrorCode::VodTypeInvalid);
        }

        $typeId1 = (int) $type['pid'];

        return [$typeId, $typeId1];
    }

    /**
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $existing
     *
     * @return array{0: int, 1: string, 2: string|null}
     */
    private function resolveAuditInputs(array $data, ?array $existing, bool $isNew): array
    {
        if (array_key_exists('status', $data)) {
            if (!$this->strictUint($data['status']) || (int) $data['status'] > 4) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $status = (int) $data['status'];
        } else {
            $status = $existing === null ? 0 : (int) ($existing['status'] ?? 0);
        }

        $remark = $this->mergeGuardedString($data, $existing, 'audit_remark', 255);

        if (array_key_exists('published_at', $data)) {
            $publishedAt = $this->parsePublishedAt($data['published_at']);
        } else {
            $existingPublishedAt = $existing['published_at'] ?? null;
            $publishedAt         = $existing === null || $existingPublishedAt === null ? null : (string) $existingPublishedAt;
        }

        return [$status, $remark, $publishedAt];
    }

    private function parsePublishedAt(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || $value === '') {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        try {
            $dt = new DateTimeImmutable($value);
        } catch (Exception) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $dt->format('Y-m-d H:i:s');
    }

    /**
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $existing
     */
    private function resolveEn(array $data, ?array $existing, string $name): string
    {
        $en = $this->mergeGuardedString($data, $existing, 'en', 255);
        if ($en === '') {
            $en = Pinyin::get($name, 255);
        }

        return $en;
    }

    /**
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $existing
     */
    private function resolveLetter(array $data, ?array $existing, string $en): string
    {
        $letter = $this->mergeGuardedString($data, $existing, 'letter', 1);
        if ($letter === '') {
            $candidate = $en                                    === '' ? '' : mb_strtoupper(mb_substr($en, 0, 1));
            $letter    = preg_match('/^[A-Z0-9]$/', $candidate) === 1 ? $candidate : '';
        }

        return $letter;
    }

    /**
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $existing
     */
    private function resolveBlurb(array $data, ?array $existing, string $content): string
    {
        $blurb = $this->mergeGuardedString($data, $existing, 'blurb', 255);
        if (trim($blurb) === '') {
            $plain = trim((string) strip_tags($content));
            $blurb = mb_substr($plain, 0, 100);
        }

        return $blurb;
    }

    /**
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $existing
     */
    private function mergeGuardedString(array $data, ?array $existing, string $key, int $maxLength): string
    {
        if (!array_key_exists($key, $data)) {
            return (string) ($existing[$key] ?? '');
        }

        return $this->assertGuardedString($data[$key], $maxLength);
    }

    private function assertGuardedString(mixed $value, int $maxLength, bool $required = false): string
    {
        if (!is_string($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $value = trim($value);
        if ($required && $value === '') {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if (mb_strlen($value) > $maxLength) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if (FormatCharGuard::hasDisallowedChar($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $value;
    }

    /**
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $existing
     */
    private function mergeUint(array $data, ?array $existing, string $key, int $max): int
    {
        if (!array_key_exists($key, $data)) {
            return (int) ($existing[$key] ?? 0);
        }

        $value = $data[$key];
        if (!$this->strictUint($value) || (int) $value > $max) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return (int) $value;
    }

    /**
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $existing
     */
    private function mergeUrl(array $data, ?array $existing, string $key, int $maxLength): string
    {
        if (!array_key_exists($key, $data)) {
            return (string) ($existing[$key] ?? '');
        }

        $value = $data[$key];
        if (!is_string($value) || mb_strlen($value) > $maxLength || preg_match(self::URL_OR_EMPTY, $value) !== 1) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $value;
    }

    /**
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $existing
     */
    private function mergeScore(array $data, ?array $existing): string
    {
        if (!array_key_exists('douban_score', $data)) {
            return $existing !== null ? (string) $existing['douban_score'] : '0.0';
        }

        $value = $data['douban_score'];
        if (!is_int($value) && !is_float($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if ($value < 0 || $value > 10) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return sprintf('%.1f', $value);
    }

    /**
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $existing
     *
     * @return list<string|array{name: string, url: string}>
     */
    private function mergeScreenshots(array $data, ?array $existing): array
    {
        if (!array_key_exists('pic_screenshot', $data)) {
            if ($existing === null || $existing['pic_screenshot'] === null) {
                return [];
            }

            return PlayListCodec::screenshotItems($existing['pic_screenshot']);
        }

        $raw = $data['pic_screenshot'];
        if (!is_array($raw) || !array_is_list($raw)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if (count($raw) > self::MAX_SCREENSHOTS) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $urls = [];
        foreach ($raw as $item) {
            // ：元素是地址字符串，或带自定义名称的 `{name, url}`（v10 `名称$地址`）。名称不得含 v10 分隔符 `$`/`#`。
            $name = null;
            if (is_array($item)) {
                if (array_keys($item) !== ['name', 'url'] && array_keys($item) !== ['url', 'name']) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }
                $name = $this->assertGuardedString($item['name'], 255);
                if (strpbrk($name, '$#') !== false) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }
                $item = $item['url'];
            }
            $url    = $this->assertGuardedString($item, 1024);
            $urls[] = $name === null ? $url : ['name' => $name, 'url' => $url];
        }

        return $urls;
    }

    /**
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $existing
     */
    private function mergeContent(array $data, ?array $existing): string
    {
        if (!array_key_exists('content', $data)) {
            return $existing !== null ? (string) $existing['content'] : '';
        }

        $value = $data['content'];
        if (!is_string($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if (strlen($value) > 16777215) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        // ：正文图片 `<upload.protocol>:` 存为 `mac:`（v10 各模型 saveData()）
        return ContentProtocol::imgSrcToMac(HtmlSanitizer::purify($value), ImageProtocol::fromConfig($this->configService));
    }

    /**
     * 阶段 2F 计划：`sid`/`nid` 均可选，给出时必须是原生 JSON 整数（`"1"`
     * 这种数字字符串按 422 拒绝）且落在 `[1, MAX_SID]`/`[1, MAX_NID]`
     * 范围内，同一批（`sid` 是整个 `play_sources`/`down_sources`，`nid` 是
     * 单条线路的 `urls`）内不得重复；缺省的由 `SequenceNumberAllocator`
     * 分配（本批已占用的最大值 + 1 起递增，跳过已占用值，全部不给即
     * 1..n，与旧客户端行为完全一致）。`writeSources()` 按这里分配好的
     * `sid`/`nid` 原样落库，不再重新编号——这是本计划要修的问题本身。
     *
     * @param array<int, string> $allowedUrlSchemes
     *
     * @return array<int, array{sid: int, flag: string, server: string, note: string, urls: array<int, array{nid: int, name: string, url: string}>}>
     */
    private function normalizeSourceList(mixed $raw, array $allowedUrlSchemes): array
    {
        if (!is_array($raw) || !array_is_list($raw)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if (count($raw) > self::MAX_PLAY_SOURCES) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $sidGivenList  = [];
        $parsedSources = [];

        foreach ($raw as $entry) {
            if (!is_array($entry) || array_is_list($entry)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            foreach (array_keys($entry) as $key) {
                if (!in_array($key, ['sid', 'flag', 'server', 'note', 'urls'], true)) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }
            }

            if (!array_key_exists('flag', $entry) || $entry['flag'] === null) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $flag   = $this->normalizePlayCode($entry['flag'], true);
            $server = $this->normalizePlayCode($this->presentOrDefault($entry, 'server', ''), false);
            $note   = $this->assertGuardedString($this->presentOrDefault($entry, 'note', ''), 255);

            $sidGiven = null;
            if (array_key_exists('sid', $entry)) {
                if (!$this->strictJsonIntInRange($entry['sid'], 1, self::MAX_SID)) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }
                $sidGiven = (int) $entry['sid'];
            }

            $urlsRaw = $entry['urls'] ?? null;
            if (!is_array($urlsRaw) || !array_is_list($urlsRaw)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            if (count($urlsRaw) > self::MAX_URLS_PER_SOURCE) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }

            $nidGivenList = [];
            $parsedUrls   = [];
            foreach ($urlsRaw as $u) {
                if (!is_array($u) || array_is_list($u)) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }
                foreach (array_keys($u) as $key) {
                    if (!in_array($key, ['nid', 'name', 'url'], true)) {
                        throw new ApiException(ErrorCode::ValidationFailed);
                    }
                }
                if (!array_key_exists('url', $u) || $u['url'] === null) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }

                $url = $this->assertGuardedString($u['url'], 1024, true);
                if (!UrlSchemeGuard::isAllowedScheme($url, $allowedUrlSchemes)) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }

                $nidGiven = null;
                if (array_key_exists('nid', $u)) {
                    if (!$this->strictJsonIntInRange($u['nid'], 1, self::MAX_NID)) {
                        throw new ApiException(ErrorCode::ValidationFailed);
                    }
                    $nidGiven = (int) $u['nid'];
                }

                $nidGivenList[] = $nidGiven;
                $parsedUrls[]   = [
                    'name' => $this->assertGuardedString($this->presentOrDefault($u, 'name', ''), 100),
                    'url'  => $url,
                ];
            }

            $allocatedNids = SequenceNumberAllocator::allocate($nidGivenList, self::MAX_NID);

            $urls = [];
            foreach ($allocatedNids as $i => $nid) {
                $urls[] = ['nid' => $nid, 'name' => $parsedUrls[$i]['name'], 'url' => $parsedUrls[$i]['url']];
            }

            $sidGivenList[]  = $sidGiven;
            $parsedSources[] = ['flag' => $flag, 'server' => $server, 'note' => $note, 'urls' => $urls];
        }

        $allocatedSids = SequenceNumberAllocator::allocate($sidGivenList, self::MAX_SID);

        $sources = [];
        foreach ($allocatedSids as $i => $sid) {
            $sources[] = [
                'sid'    => $sid,
                'flag'   => $parsedSources[$i]['flag'],
                'server' => $parsedSources[$i]['server'],
                'note'   => $parsedSources[$i]['note'],
                'urls'   => $parsedSources[$i]['urls'],
            ];
        }

        return $sources;
    }

    /**
     * `sid`/`nid` 必须是原生 JSON 整数（不接受数字字符串），与 3B
     * `MangaService::strictJsonIntInRange()` 同一口径——请求体是 JSON，
     * 类型可辨，不同于 GET 查询参数恒为字符串的场景（那种场景才需要
     * `ConcernsStrictIntegers` 的"严格数字字符串"口径）。
     */
    private function strictJsonIntInRange(mixed $value, int $min, int $max): bool
    {
        return is_int($value) && $value >= $min && $value <= $max;
    }

    /**
     * `flag`/`server`（2A 同口径）：纯数字自动追加 `_`，之后必须匹配
     * `^[A-Za-z0-9_-]{1,30}$`；不要求对应 `player`/`play_server` 字典存在
     * （计划做法：采集会带来未知播放器，前台只出启用的）。
     */
    private function normalizePlayCode(mixed $raw, bool $required): string
    {
        if (!is_string($raw)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $code = trim($raw);
        if ($code === '') {
            if ($required) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }

            return '';
        }

        if (ctype_digit($code)) {
            $code .= '_';
        }

        if (preg_match('/^[A-Za-z0-9_-]{1,30}$/', $code) !== 1) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $code;
    }

    /**
     * @return array<int, array{role: int, name: string, sort: int}>
     */
    private function normalizePersons(mixed $raw): array
    {
        if ($raw === []) {
            return [];
        }
        if (!is_array($raw) || array_is_list($raw)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        foreach (array_keys($raw) as $key) {
            if (!array_key_exists((string) $key, self::ROLE_MAP)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        $rows = [];
        foreach (self::ROLE_MAP as $roleKey => $roleId) {
            if (!array_key_exists($roleKey, $raw)) {
                continue;
            }

            $list = $raw[$roleKey];
            if (!is_array($list) || !array_is_list($list)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            if (count($list) > self::MAX_PERSONS_PER_ROLE) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }

            $seen = [];
            $sort = 1;
            foreach ($list as $item) {
                $name = $this->assertGuardedString($item, 100, true);
                if (isset($seen[$name])) {
                    continue;
                }
                $seen[$name] = true;
                $rows[]      = ['role' => $roleId, 'name' => $name, 'sort' => $sort++];
            }
        }

        return $rows;
    }

    /**
     * @return array<int, array{nid: int, name: string, detail: string}>
     */
    private function normalizePlots(mixed $raw): array
    {
        if (!is_array($raw) || !array_is_list($raw)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if (count($raw) > self::MAX_PLOTS) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $rows = [];
        $nid  = 1;
        foreach ($raw as $entry) {
            if (!is_array($entry) || array_is_list($entry)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            foreach (array_keys($entry) as $key) {
                if (!in_array($key, ['name', 'detail'], true)) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }
            }

            $name = $this->assertGuardedString($this->presentOrDefault($entry, 'name', ''), 255);

            $detail = $this->presentOrDefault($entry, 'detail', '');
            if (!is_string($detail) || strlen($detail) > 16777215) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }

            $rows[] = ['nid' => $nid++, 'name' => $name, 'detail' => $detail];
        }

        return $rows;
    }

    /**
     * @return array<int, string>
     */
    private function normalizeNameList(mixed $raw, int $max): array
    {
        if (!is_array($raw) || !array_is_list($raw)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if (count($raw) > $max) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $names = [];
        foreach ($raw as $item) {
            if (!is_string($item)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $names[] = $item;
        }

        return $names;
    }

    /**
     * 阶段 4A-0 起 `ContentI18nRepository::normalize()` 的字段白名单可参数化，
     * 声明的返回类型相应变宽；本方法未传 `$fields`，实际仍是 `DEFAULT_FIELDS`
     * 那五个字段，只是 PHPStan 无法从调用点静态收窄。
     *
     * @return array<string, array<string, string>|null>
     */
    private function normalizeI18n(mixed $raw): array
    {
        return $this->i18nRepository->normalize($raw, self::I18N_FIELDS);
    }

    /**
     * 键存在且值为 `null` 时视为非法（422），不当作"未提供"处理；键不存在时
     * 返回 `$default`。用于嵌套对象里的可选子字段。
     *
     * @param array<string, mixed> $entry
     */
    private function presentOrDefault(array $entry, string $key, mixed $default): mixed
    {
        if (!array_key_exists($key, $entry)) {
            return $default;
        }
        if ($entry[$key] === null) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $entry[$key];
    }

    /**
     * @param array<string, mixed> $data
     * @param array<int, string>   $allowedKeys
     */
    private function assertNoUnknownKeys(array $data, array $allowedKeys): void
    {
        foreach (array_keys($data) as $key) {
            if (!in_array($key, $allowedKeys, true)) {
                // ：带上键名（失败信封可选键 `field`），GET 后原样 PUT 回派生字段时调用方能定位。
                throw new ApiException(ErrorCode::ValidationFailed, field: RequestKeyName::forField($key));
            }
        }
    }

    /**
     * 阶段 2F 计划：`sid`/`nid` 由 `normalizeSourceList()` 分配好后原样写入，
     * 不再按数组下标重新生成——这是本计划要修的问题本身（迁入的有空档
     * 影片，任意一次整单 PUT 都会把 sid/nid 压缩，历史引用静默错位）。
     *
     * @param array<int, array{sid: int, flag: string, server: string, note: string, urls: array<int, array{nid: int, name: string, url: string}>}> $sources
     */
    private function writeSources(int $vodId, string $sourceTable, string $urlTable, array $sources): void
    {
        Db::name($urlTable)->where('vod_id', $vodId)->delete();
        Db::name($sourceTable)->where('vod_id', $vodId)->delete();

        foreach ($sources as $source) {
            $sid = $source['sid'];

            $sourceId = Db::name($sourceTable)->insertGetId([
                'vod_id'      => $vodId,
                'sid'         => $sid,
                'flag'        => $source['flag'],
                'server'      => $source['server'],
                'note'        => $source['note'],
                'episode_num' => count($source['urls']),
            ]);

            foreach ($source['urls'] as $url) {
                Db::name($urlTable)->insert([
                    'vod_id'    => $vodId,
                    'source_id' => $sourceId,
                    'sid'       => $sid,
                    'nid'       => $url['nid'],
                    'name'      => $url['name'],
                    'url'       => $url['url'],
                ]);
            }
        }
    }

    /**
     * @param array<int, array{role: int, name: string, sort: int}> $persons
     */
    private function writePersons(int $vodId, array $persons): void
    {
        Db::name('vod_person')->where('vod_id', $vodId)->delete();

        foreach ($persons as $person) {
            Db::name('vod_person')->insert([
                'vod_id'   => $vodId,
                'role'     => $person['role'],
                'actor_id' => 0,
                'name'     => $person['name'],
                'sort'     => $person['sort'],
            ]);
        }
    }

    /**
     * @param array<int, array{nid: int, name: string, detail: string}> $plots
     */
    private function writePlots(int $vodId, array $plots): void
    {
        Db::name('vod_plot')->where('vod_id', $vodId)->delete();

        foreach ($plots as $plot) {
            Db::name('vod_plot')->insert([
                'vod_id' => $vodId,
                'nid'    => $plot['nid'],
                'name'   => $plot['name'],
                'detail' => $plot['detail'],
            ]);
        }
    }

    /**
     * 阶段 4A-0 起 `ContentI18nRepository::normalize()` 的字段白名单可参数化，
     * 声明的返回类型相应变宽（见 `normalizeI18n()` 上方注释）。
     *
     * @param array<string, array<string, string>|null> $i18n
     */
    private function writeI18n(int $vodId, array $i18n, string $now): void
    {
        $this->i18nRepository->write('vod_i18n', 'vod_id', $vodId, $i18n, $now, self::I18N_FIELDS);
    }

    /**
     * 详情：含全部拆分数据与 i18n；回收站内也可读（GET）。
     *
     * @return array<string, mixed>
     */
    public function detail(int $id): array
    {
        $row = Db::name('vod')->where('id', $id)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        $playSources = Db::name('vod_play_source')->where('vod_id', $id)->order('sid', 'asc')->select()->toArray();
        $downSources = Db::name('vod_down_source')->where('vod_id', $id)->order('sid', 'asc')->select()->toArray();
        $playUrls    = Db::name('vod_play_url')->where('vod_id', $id)->order('sid', 'asc')->order('nid', 'asc')->select()->toArray();
        $downUrls    = Db::name('vod_down_url')->where('vod_id', $id)->order('sid', 'asc')->order('nid', 'asc')->select()->toArray();

        $persons = Db::name('vod_person')->where('vod_id', $id)->order('role', 'asc')->order('sort', 'asc')->select()->toArray();
        $plots   = Db::name('vod_plot')->where('vod_id', $id)->order('nid', 'asc')->select()->toArray();

        $tags    = $this->taxonomyReader->tagNames(1, $id);
        $classes = $this->taxonomyReader->classNames(1, $id);

        $i18nRows = Db::name('vod_i18n')->where('vod_id', $id)->select()->toArray();

        return [
            'id'             => (int) $row['id'],
            'type_id'        => (int) $row['type_id'],
            'type_id_1'      => (int) $row['type_id_1'],
            'group_id'       => (int) $row['group_id'],
            'name'           => (string) $row['name'],
            'sub'            => (string) $row['sub'],
            'en'             => (string) $row['en'],
            'status'         => (int) $row['status'],
            'audit_remark'   => (string) $row['audit_remark'],
            'letter'         => (string) $row['letter'],
            'color'          => (string) $row['color'],
            'pic'            => (string) $row['pic'],
            'pic_thumb'      => (string) $row['pic_thumb'],
            'pic_slide'      => (string) $row['pic_slide'],
            'pic_original'   => (string) $row['pic_original'],
            'pic_screenshot' => PlayListCodec::screenshotItems($row['pic_screenshot']),
            'blurb'          => (string) $row['blurb'],
            'remarks'        => (string) $row['remarks'],
            'pubdate'        => (string) $row['pubdate'],
            'published_at'   => $row['published_at'],
            'total'          => (int) $row['total'],
            'serial'         => (string) $row['serial'],
            'tv'             => (string) $row['tv'],
            'weekday'        => (string) $row['weekday'],
            'area'           => (string) $row['area'],
            'lang'           => (string) $row['lang'],
            'year'           => (int) $row['year'],
            'version'        => (string) $row['version'],
            'state'          => (string) $row['state'],
            'author'         => (string) $row['author'],
            'jump_url'       => (string) $row['jump_url'],
            'tpl'            => (string) $row['tpl'],
            'tpl_play'       => (string) $row['tpl_play'],
            'tpl_down'       => (string) $row['tpl_down'],
            'is_end'         => (int) $row['is_end'],
            'is_locked'      => (int) $row['is_locked'],
            'level'          => (int) $row['level'],
            'copyright'      => (int) $row['copyright'],
            'points'         => (int) $row['points'],
            'points_play'    => (int) $row['points_play'],
            'points_down'    => (int) $row['points_down'],
            // ：后台编辑要读回人气字段（写入见 COUNTER_FIELDS）。
            'hits'         => (int) $row['hits'],
            'hits_day'     => (int) $row['hits_day'],
            'hits_week'    => (int) $row['hits_week'],
            'hits_month'   => (int) $row['hits_month'],
            'up'           => (int) $row['up'],
            'down'         => (int) $row['down'],
            'duration'     => (string) $row['duration'],
            'try_see'      => (int) $row['try_see'],
            'douban_id'    => (int) $row['douban_id'],
            'douban_score' => (float) $row['douban_score'],
            'reurl'        => (string) $row['reurl'],
            'pwd'          => (string) $row['pwd'],
            'pwd_url'      => (string) $row['pwd_url'],
            'pwd_play'     => (string) $row['pwd_play'],
            'pwd_play_url' => (string) $row['pwd_play_url'],
            'pwd_down'     => (string) $row['pwd_down'],
            'pwd_down_url' => (string) $row['pwd_down_url'],
            'content'      => (string) $row['content'],
            'has_plot'     => (int) $row['has_plot'],
            'recycled_at'  => $row['recycled_at'],
            'created_at'   => $row['created_at'],
            'updated_at'   => $row['updated_at'],
            'play_sources' => $this->groupSources($playSources, $playUrls),
            'down_sources' => $this->groupSources($downSources, $downUrls),
            'persons'      => $this->groupPersons($persons),
            'plots'        => array_map(static fn (array $p): array => [
                'nid'    => (int) $p['nid'],
                'name'   => (string) $p['name'],
                'detail' => (string) $p['detail'],
            ], $plots),
            'tags'      => $tags,
            'classes'   => $classes,
            'relations' => $this->contentRelationService->read(1, $id),
            'i18n'      => $this->formatI18n($i18nRows),
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $sources
     * @param array<int, array<string, mixed>> $urls
     *
     * @return array<int, array{flag: string, server: string, note: string, sid: int, urls: array<int, array{name: string, url: string, nid: int}>}>
     */
    private function groupSources(array $sources, array $urls): array
    {
        $urlsBySourceId = [];
        foreach ($urls as $url) {
            $urlsBySourceId[(int) $url['source_id']][] = [
                'name' => (string) $url['name'],
                'url'  => (string) $url['url'],
                'nid'  => (int) $url['nid'],
            ];
        }

        $result = [];
        foreach ($sources as $source) {
            $result[] = [
                'flag'   => (string) $source['flag'],
                'server' => (string) $source['server'],
                'note'   => (string) $source['note'],
                'sid'    => (int) $source['sid'],
                'urls'   => $urlsBySourceId[(int) $source['id']] ?? [],
            ];
        }

        return $result;
    }

    /**
     * @param array<int, array<string, mixed>> $persons
     *
     * @return array<string, array<int, string>>
     */
    private function groupPersons(array $persons): array
    {
        $result = ['actor' => [], 'director' => [], 'writer' => [], 'behind' => []];
        $byRole = array_flip(self::ROLE_MAP);

        foreach ($persons as $person) {
            $roleKey = $byRole[(int) $person['role']] ?? null;
            if ($roleKey !== null) {
                $result[$roleKey][] = (string) $person['name'];
            }
        }

        return $result;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<string, array<string, string>>
     */
    private function formatI18n(array $rows): array
    {
        return $this->i18nRepository->format($rows, self::I18N_FIELDS);
    }

    /**
     * 批量导出取数：与 `list()` / 批量操作共用同一份 {@see self::applyFilter()}，按 id 倒序（v10 `base_export` 按 `<表>_id desc`），
     * 用 id 游标分块（`$beforeId` 为上一块最后一个 id，`null` 从头取），导出端分块读、分块写，不把全部行读进内存。
     * 返回 v11 主表行（含全部列），v10 列名换算由 `LegacyContentRows` 负责。
     *
     * @return array<int, array<string, mixed>>
     */
    public function exportRows(VodListFilter $filter, ?int $beforeId, int $limit): array
    {
        $query = Db::name('vod');
        $this->applyFilter($query, $filter);
        if ($beforeId !== null) {
            $query->where('id', '<', $beforeId);
        }

        return $query->order('id', 'desc')->limit($limit)->select()->toArray();
    }

    /**
     * 视频海报管理（，v10 `ResourceHub::poster()`，`application/admin/controller/ResourceHub.php:1239-1276`）：
     * 已审核（`status=1`）且有海报（`pic<>''`）、不在回收站的影片，`$filter` 为 `recommended`（`level>0`）/`not_recommended`（`level=0`）/
     * `all`，按 `level desc, hits desc` 排序；另返回同一基础条件下的已推荐数量。复用 {@see list()}。
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, recommended_count: int}
     */
    public function posters(string $filter, int $page, int $perPage): array
    {
        $base = ['status' => 1, 'pic' => 'non_empty'];
        $raw  = $filter === 'all' ? $base : $base + ['level' => $filter];

        $result = $this->list(VodListFilter::fromArray($raw), $page, $perPage, 'level', false);
        if ($filter === 'recommended') {
            $result['recommended_count'] = $result['total'];
        } else {
            $query = Db::name('vod');
            $this->applyFilter($query, VodListFilter::fromArray($base + ['level' => 'recommended']));
            $result['recommended_count'] = $query->count();
        }

        return $result;
    }

    /**
     * 影片列表：筛选（`$filter`）+ 排序（`$order`/`$repeat`）+ 分页。筛选条件
     * 构建复用 `applyFilter()`（与 `batch()` 共用，计划做法第 1 条：列表与
     * 批量不允许各自维护一份筛选逻辑）。`play_flags` 按当前页全部 id 一次
     * 批量查询，不逐行查询（避免 N+1）。
     *
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function list(VodListFilter $filter, int $page, int $perPage, string $order, bool $repeat): array
    {
        $query = Db::name('vod');
        $this->applyFilter($query, $filter);

        if ($repeat) {
            $vodTable = $query->getTable();
            $query->whereRaw("name IN (SELECT name FROM `{$vodTable}` WHERE recycled_at IS NULL GROUP BY name HAVING COUNT(*) > 1)");
        }

        $total = (clone $query)->count();

        if ($repeat) {
            // 独立审核决议（计划做法第 1 条）：repeat 与 order 冲突时 repeat 的排序优先。
            $query->order('name', 'asc')->order('id', 'asc');
        } else {
            $columns = match ($order) {
                'id'         => ['id'],
                'hits'       => ['hits'],
                'hits_day'   => ['hits_day'],
                'hits_week'  => ['hits_week'],
                'hits_month' => ['hits_month'],
                // ：复合排序，v10 海报管理 `vod_level desc, vod_hits desc`。
                'level' => ['level', 'hits'],
                default => ['updated_at'],
            };
            foreach ($columns as $column) {
                $query->order($column, 'desc');
            }
            $query->order('id', 'desc');
        }

        // ：先按排序取当前页 id 再取整行，`content` 等宽列不进 filesort（10 万行时 8 秒 → 零点几秒）。
        $rows = DeferredPage::rows($query, $page, $perPage, static fn (array $ids): array => Db::name('vod')->whereIn('id', $ids)->select()->toArray());

        $ids              = array_map(static fn (array $row): int => (int) $row['id'], $rows);
        $playFlagsByVodId = $this->loadPlayFlags($ids);
        // ：照 v10 列表每行附 AI SEO 状态与有无角色（当前页各一次查询）。
        $seoStatus = SeoAiStatusReader::forIds(1, $ids);
        /** @var \think\db\Query $roleQuery */
        $roleQuery = Db::name('role');
        $withRole  = $ids === [] ? [] : array_flip(array_map('intval', $roleQuery->whereIn('vod_id', $ids)->whereNull('recycled_at')->group('vod_id')->column('vod_id')));

        $items = array_map(static fn (array $row): array => [
            'id'            => (int) $row['id'],
            'type_id'       => (int) $row['type_id'],
            'type_id_1'     => (int) $row['type_id_1'],
            'name'          => (string) $row['name'],
            'en'            => (string) $row['en'],
            'status'        => (int) $row['status'],
            'level'         => (int) $row['level'],
            'is_locked'     => (int) $row['is_locked'],
            'copyright'     => (int) $row['copyright'],
            'pic'           => (string) $row['pic'],
            'remarks'       => (string) $row['remarks'],
            'hits'          => (int) $row['hits'],
            'hits_day'      => (int) $row['hits_day'],
            'hits_week'     => (int) $row['hits_week'],
            'hits_month'    => (int) $row['hits_month'],
            'score'         => (float) $row['score'],
            'play_flags'    => $playFlagsByVodId[(int) $row['id']] ?? [],
            'published_at'  => $row['published_at'],
            'recycled_at'   => $row['recycled_at'],
            'created_at'    => $row['created_at'],
            'updated_at'    => $row['updated_at'],
            'seo_ai_status' => $seoStatus[(int) $row['id']] ?? SeoAiStatusReader::STATUS_NONE,
            'has_role'      => isset($withRole[(int) $row['id']]),
            'check_state'   => (int) ($row['check_state'] ?? 0),
            'check_reason'  => (string) ($row['check_reason'] ?? ''),
            'check_time'    => (int) ($row['check_time'] ?? 0),
        ], $rows);

        return ['items' => $items, 'total' => $total];
    }

    /**
     * @param array<int, int> $vodIds
     *
     * @return array<int, array<int, string>>
     */
    private function loadPlayFlags(array $vodIds): array
    {
        if ($vodIds === []) {
            return [];
        }

        $rows = Db::name('vod_play_source')
            ->whereIn('vod_id', $vodIds)
            ->order('vod_id', 'asc')->order('sid', 'asc')
            ->field(['vod_id', 'flag'])
            ->select()->toArray();

        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row['vod_id']][] = (string) $row['flag'];
        }

        return $result;
    }

    /**
     * 筛选条件构建的唯一实现（计划做法第 1 条）：`list()` 与 `batch()` 都调用
     * 这一个方法，不允许再分叉出第二份筛选逻辑。只构建 WHERE 条件；排序
     * （`order`/`repeat`）是列表独有的展示关注点，不在这里处理。
     *
     * @param BaseQuery $query Db::name('vod') 得到的查询对象，本方法直接在其上追加 where 条件。
     */
    /**
     * @param bool $batchScope        批量口径：分类只按 `type_id` 精确匹配（v10 `vodBatchFilterWhere()`），列表页仍含子分类
     * @param bool $ignoreRecycle    彻底删除命中全部行（v10 `delData()` `_recycle=all`）
     */
    private function applyFilter(BaseQuery $query, VodListFilter $filter, bool $batchScope = false, bool $ignoreRecycle = false): void
    {
        if (!$ignoreRecycle) {
            if ($filter->recycle) {
                $query->whereNotNull('recycled_at');
            } else {
                $query->whereNull('recycled_at');
            }
        }

        if ($filter->typeId !== null) {
            if ($batchScope) {
                $query->where('type_id', $filter->typeId);
            } else {
                $query->whereRaw('(type_id = ? OR type_id_1 = ?)', [$filter->typeId, $filter->typeId]);
            }
        }
        if ($filter->level !== null) {
            $query->where('level', $filter->level);
        }
        if ($filter->levelScope !== null) {
            $query->where('level', $filter->levelScope === 'recommended' ? '>' : '=', 0);
        }
        if ($filter->status !== null) {
            $query->where('status', $filter->status);
        }
        if ($filter->isLocked !== null) {
            $query->where('is_locked', $filter->isLocked);
        }
        if ($filter->check !== null) {
            $query->where('check_state', $filter->check);
        }
        if ($filter->copyright !== null) {
            $query->where('copyright', $filter->copyright);
        }
        if ($filter->isEnd !== null) {
            $query->where('is_end', $filter->isEnd);
        }
        if ($filter->hasPlot !== null) {
            $query->where('has_plot', $filter->hasPlot);
        }
        if ($filter->state !== null) {
            $query->where('state', $filter->state);
        }
        if ($filter->area !== null) {
            $query->where('area', $filter->area);
        }
        if ($filter->lang !== null) {
            $query->where('lang', $filter->lang);
        }
        if ($filter->weekday !== null) {
            $query->whereLike('weekday', '%' . self::escapeLike($filter->weekday) . '%');
        }
        if ($filter->hasPoints !== null) {
            $query->whereRaw($filter->hasPoints === 1 ? '(points_play > 0 OR points_down > 0)' : '(points_play = 0 AND points_down = 0)');
        }

        $vodTable  = $query->getTable();
        $playTable = Db::name('vod_play_source')->getTable();
        $downTable = Db::name('vod_down_source')->getTable();

        if ($filter->hasPlay !== null) {
            $exists = "EXISTS (SELECT 1 FROM `{$playTable}` WHERE `{$playTable}`.vod_id = `{$vodTable}`.id)";
            $query->whereRaw($filter->hasPlay === 1 ? $exists : ('NOT ' . $exists));
        }
        if ($filter->role !== null) {
            $roleTable = Db::name('role')->getTable();
            $exists    = "EXISTS (SELECT 1 FROM `{$roleTable}` WHERE `{$roleTable}`.vod_id = `{$vodTable}`.id)";
            $query->whereRaw($filter->role === 1 ? $exists : ('NOT ' . $exists));
        }
        if ($filter->url !== null) {
            $playUrlTable = Db::name('vod_play_url')->getTable();
            $query->whereRaw("NOT EXISTS (SELECT 1 FROM `{$playUrlTable}` WHERE `{$playUrlTable}`.vod_id = `{$vodTable}`.id)");
        }
        if ($filter->player !== null) {
            if ($filter->player === 'none') {
                $query->whereRaw("NOT EXISTS (SELECT 1 FROM `{$playTable}` WHERE `{$playTable}`.vod_id = `{$vodTable}`.id)");
            } else {
                $query->whereRaw("EXISTS (SELECT 1 FROM `{$playTable}` WHERE `{$playTable}`.vod_id = `{$vodTable}`.id AND `{$playTable}`.flag = ?)", [$filter->player]);
            }
        }
        if ($filter->downer !== null) {
            if ($filter->downer === 'none') {
                $query->whereRaw("NOT EXISTS (SELECT 1 FROM `{$downTable}` WHERE `{$downTable}`.vod_id = `{$vodTable}`.id)");
            } else {
                $query->whereRaw("EXISTS (SELECT 1 FROM `{$downTable}` WHERE `{$downTable}`.vod_id = `{$vodTable}`.id AND `{$downTable}`.flag = ?)", [$filter->downer]);
            }
        }
        if ($filter->server !== null) {
            $query->whereRaw(
                "(EXISTS (SELECT 1 FROM `{$playTable}` WHERE `{$playTable}`.vod_id = `{$vodTable}`.id AND `{$playTable}`.server = ?) "
                . "OR EXISTS (SELECT 1 FROM `{$downTable}` WHERE `{$downTable}`.vod_id = `{$vodTable}`.id AND `{$downTable}`.server = ?))",
                [$filter->server, $filter->server],
            );
        }
        if ($filter->pic !== null) {
            if ($filter->pic === 'empty') {
                $query->where('pic', '');
            } elseif ($filter->pic === 'non_empty') {
                $query->where('pic', '<>', '');
            } elseif ($filter->pic === 'sync_failed') {
                $query->whereRaw(
                    "EXISTS (SELECT 1 FROM `image_sync_failure` WHERE `image_sync_failure`.mid = ? AND `image_sync_failure`.rid = `{$vodTable}`.id AND `image_sync_failure`.field = 'pic')",
                    [AnnexMid::Vod->value],
                );
            } else {
                $query->whereRaw("(pic LIKE 'http://%' OR pic LIKE 'https://%')");
                $publicUrl = $this->ownDiskPublicUrlPrefix();
                if ($publicUrl !== '') {
                    $query->whereRaw('pic NOT LIKE ?', [self::escapeLike($publicUrl) . '%']);
                }
            }
        }
        if ($filter->wd !== null) {
            $personTable = Db::name('vod_person')->getTable();
            // （v10 `mac_search_wd_like`）：关键词按繁简变体各匹配一遍。
            [$nameSql, $nameBinds]     = ChineseVariants::likeCondition(['name', 'sub'], $filter->wd);
            [$personSql, $personBinds] = ChineseVariants::likeCondition(["`{$personTable}`.name"], $filter->wd);
            $query->whereRaw(
                "({$nameSql} OR EXISTS (SELECT 1 FROM `{$personTable}` WHERE `{$personTable}`.vod_id = `{$vodTable}`.id AND `{$personTable}`.role = 1 AND {$personSql}))",
                [...$nameBinds, ...$personBinds],
            );
        }
    }

    /**
     * `LIKE` 通配符转义（`\`/`%`/`_`），配合 MySQL 默认转义字符 `\`（不需要
     * 显式 `ESCAPE` 子句）；`strtr()` 传数组参数是单次同时替换，不会把刚
     * 转义出来的反斜杠再次转义。
     */
    private static function escapeLike(string $value): string
    {
        return strtr($value, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']);
    }

    /**
     * @param array<int, int> $ids
     */
    public function recycle(array $ids): int
    {
        return $this->recycleBinService->recycle('vod', $ids, 'vod');
    }

    /**
     * @param array<int, int> $ids
     */
    public function restore(array $ids): int
    {
        return $this->recycleBinService->restore('vod', $ids, 'vod');
    }

    /**
     * 「重复数据」一键按重名删除：未回收行里同名的一组，
     * 只保留 `id` 最小（`min`）或最大（`max`）的一条，其余物理删除。实现与语义见
     * {@see DuplicateNameCleaner}。
     *
     * @return int 实际物理删除的行数
     */
    public function deleteDuplicates(string $retain): int
    {
        return DuplicateNameCleaner::run(
            'vod',
            $retain,
            fn (array $ids): int => $this->recycle($ids),
            fn (array $ids): int => $this->delete($ids),
        );
    }

    /**
     * 物理删除：只允许回收站内的影片，`ids` 中存在未回收的行即 422
     * `vod_not_in_recycle`（整批拒绝，不做"能删的先删"）；不存在的 id 忽略。
     * 提交后对本站默认磁盘图片调用 `Filesystem::delete()`（失败只记 warning，
     * 不回滚）。
     *
     * @param array<int, int> $ids
     */
    public function delete(array $ids): int
    {
        $rows = DeadlockRetry::run(function () use ($ids): array {
            return Db::transaction(function () use ($ids): array {
                /** @var array<int, array<string, mixed>> $rows */
                $rows = Db::name('vod')->whereIn('id', $ids)->lock(true)->select()->toArray();

                foreach ($rows as $row) {
                    if ($row['recycled_at'] === null) {
                        throw new ApiException(ErrorCode::VodNotInRecycle);
                    }
                }

                foreach ($rows as $row) {
                    $vodId = (int) $row['id'];
                    Db::name('vod_play_url')->where('vod_id', $vodId)->delete();
                    Db::name('vod_play_source')->where('vod_id', $vodId)->delete();
                    Db::name('vod_down_url')->where('vod_id', $vodId)->delete();
                    Db::name('vod_down_source')->where('vod_id', $vodId)->delete();
                    Db::name('vod_person')->where('vod_id', $vodId)->delete();
                    Db::name('vod_plot')->where('vod_id', $vodId)->delete();
                    Db::name('vod_i18n')->where('vod_id', $vodId)->delete();
                    Db::name('content_tag')->where('mid', 1)->where('rid', $vodId)->delete();
                    Db::name('content_class')->where('mid', 1)->where('rid', $vodId)->delete();
                    Db::name('vod')->where('id', $vodId)->delete();
                }

                return $rows;
            });
        });

        if ($rows !== []) {
            $this->cacheKey->bumpDomain('vod');
            $this->meiliSyncService->syncMany(MeiliMid::VOD, array_map(static fn (array $row): int => (int) $row['id'], $rows));
            $this->pageCacheInvalidator->invalidateContentMany('vod', array_map(
                static fn (array $row): array => ['id' => (int) $row['id'], 'category_id' => (int) $row['type_id']],
                $rows,
            ));
        }

        foreach ($rows as $row) {
            $this->deleteOwnDiskImages($row);
        }

        return count($rows);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function deleteOwnDiskImages(array $row): void
    {
        $urls = [
            (string) $row['pic'],
            (string) $row['pic_thumb'],
            (string) $row['pic_slide'],
            (string) $row['pic_original'],
        ];
        if ($row['pic_screenshot'] !== null) {
            $urls = [...$urls, ...PlayListCodec::screenshotUrls(PlayListCodec::screenshotItems($row['pic_screenshot']))];
        }

        $this->diskImageCleaner->deleteOwnDiskImages($urls);
    }

    /**
     * 本站默认磁盘的公开 URL 前缀，`applyFilter()` 的 `pic=external` 筛选用它
     * 判断某个 `pic` 是否属于本站磁盘。
     */
    private function ownDiskPublicUrlPrefix(): string
    {
        return $this->diskImageCleaner->ownDiskPublicUrlPrefix();
    }

    // ==================================================================
    // 阶段 2C「影片后台列表筛选与批量操作」计划：POST /admin/vods/batch。
    // ==================================================================

    /**
     * @param array<string, mixed> $data
     *
     * @return array{matched: int, updated: int, skipped: int, skipped_ids: array<int, int>}
     */
    public function batch(array $data): array
    {
        $ops = $this->parseBatchRequest($data);
        if ($ops['filter'] !== null) {
            // HTTP 的 filter 模式走 ContentBatchTaskService 后台任务；这里是内部直接调用时一次跑完全部命中行。
            $matched = 0;
            $updated = 0;
            $cursor  = 0;
            do {
                $slice  = $this->runFilterSlice($ops, $cursor, 1);
                $cursor = $slice['cursor'];
                $matched += $slice['processed'];
                $updated += $slice['updated'];
            } while (!$slice['done']);

            return ['matched' => $matched, 'updated' => $updated, 'skipped' => $matched - $updated, 'skipped_ids' => []];
        }

        /** @var array<int, int> $targetIds */
        $targetIds = $ops['ids'];
        if ($ops['delete'] && $targetIds !== []) {
            /** @var array<int, array<string, mixed>> $rows */
            $rows = Db::name('vod')->whereIn('id', $targetIds)->field(['id', 'recycled_at'])->select()->toArray();
            foreach ($rows as $row) {
                if ($row['recycled_at'] === null) {
                    throw new ApiException(ErrorCode::VodNotInRecycle);
                }
            }
        }

        $result  = $this->runBatchOnIds($targetIds, $ops, false);
        $matched = count($targetIds);

        return [
            'matched'     => $matched,
            'updated'     => $result['updated'],
            'skipped'     => $matched - $result['updated'],
            'skipped_ids' => array_slice($result['skipped'], 0, 100),
        ];
    }

    /**
     * ：filter 模式同步校验，返回命中数（批量口径：分类只按 `type_id` 精确匹配；彻底删除命中全部行，含非回收站）。
     *
     * @param array<string, mixed> $data
     */
    public function prepareFilterBatch(array $data): int
    {
        $ops = $this->parseBatchRequest($data);
        if ($ops['filter'] === null) {
            throw new ApiException(ErrorCode::VodBatchTargetInvalid);
        }

        return (int) $this->filterBatchQuery($ops)->count();
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array{cursor: int, processed: int, updated: int, done: bool}
     */
    public function runFilterBatchSlice(array $data, int $afterId, int $maxChunks): array
    {
        $ops = $this->parseBatchRequest($data);
        if ($ops['filter'] === null) {
            throw new ApiException(ErrorCode::VodBatchTargetInvalid);
        }

        return $this->runFilterSlice($ops, $afterId, $maxChunks);
    }

    /**
     * @param array<string, mixed> $ops
     *
     * @return array{cursor: int, processed: int, updated: int, done: bool}
     */
    private function runFilterSlice(array $ops, int $afterId, int $maxChunks): array
    {
        $cursor    = $afterId;
        $processed = 0;
        $updated   = 0;
        for ($i = 0; $i < $maxChunks; ++$i) {
            $ids = array_map('intval', $this->filterBatchQuery($ops)->where('id', '>', $cursor)->order('id', 'asc')->limit(self::BATCH_CHUNK_SIZE)->column('id'));
            if ($ids === []) {
                return ['cursor' => $cursor, 'processed' => $processed, 'updated' => $updated, 'done' => true];
            }
            $result = $this->runBatchOnIds($ids, $ops, true);
            $cursor = max($ids);
            $processed += count($ids);
            $updated   += $result['updated'];
            if (count($ids) < self::BATCH_CHUNK_SIZE) {
                return ['cursor' => $cursor, 'processed' => $processed, 'updated' => $updated, 'done' => true];
            }
        }

        return ['cursor' => $cursor, 'processed' => $processed, 'updated' => $updated, 'done' => false];
    }

    /**
     * @param array<string, mixed> $ops
     */
    private function filterBatchQuery(array $ops): BaseQuery
    {
        /** @var VodListFilter $filter */
        $filter = $ops['filter'];
        $query  = Db::name('vod');
        $this->applyFilter($query, $filter, true, (bool) $ops['delete']);

        return $query;
    }

    /**
     * 解析并校验批量请求体（ids / filter 两种目标共用）。
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function parseBatchRequest(array $data): array
    {
        $this->assertNoUnknownKeys($data, self::ALLOWED_BATCH_KEYS);

        $hasIds    = array_key_exists('ids', $data);
        $hasFilter = array_key_exists('filter', $data);
        if ($hasIds === $hasFilter) {
            throw new ApiException(ErrorCode::VodBatchTargetInvalid);
        }

        $ops = array_values(array_diff(array_intersect(self::ALLOWED_BATCH_KEYS, array_keys($data)), ['ids', 'filter']));
        if ($ops === []) {
            throw new ApiException(ErrorCode::VodBatchOpRequired);
        }
        $exclusive = array_intersect(['recycle', 'restore', 'delete'], $ops);
        if (count($exclusive) > 1 || (count($exclusive) === 1 && count($ops) > 1)) {
            throw new ApiException(ErrorCode::VodBatchOpConflict);
        }

        $setFields = array_key_exists('set', $data) ? $this->normalizeBatchSet($data['set']) : null;
        $parsed    = [
            'ids'            => null,
            'filter'         => null,
            'setFields'      => $setFields,
            'tagIds'         => $setFields !== null && $setFields['tags'] !== null ? $this->tagService->resolveIds($setFields['tags']) : null,
            'removePlayFlag' => array_key_exists('remove_play_flag', $data) ? $this->normalizePlayCode($data['remove_play_flag'], true) : null,
            'removeDownFlag' => array_key_exists('remove_down_flag', $data) ? $this->normalizePlayCode($data['remove_down_flag'], true) : null,
            'renamePlayFlag' => array_key_exists('rename_play_flag', $data) ? $this->normalizeRenamePlayFlag($data['rename_play_flag']) : null,
            'replace'        => array_key_exists('replace', $data) ? $this->normalizeBatchReplace($data['replace']) : null,
            'recycle'        => $this->boolOpFlag($data, 'recycle'),
            'restore'        => $this->boolOpFlag($data, 'restore'),
            'delete'         => $this->boolOpFlag($data, 'delete'),
        ];

        if ($hasFilter) {
            // 独立审核 QA 第一轮 P2-1：空 filter `{}` 解码后是 `[]`，视为不加任何筛选条件；只拒绝非数组与非空 list。
            if (!is_array($data['filter']) || ($data['filter'] !== [] && array_is_list($data['filter']))) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $parsed['filter'] = VodListFilter::fromArray($data['filter']);
        } else {
            $parsed['ids'] = $this->normalizeBatchIds($data['ids']);
            if ($parsed['delete'] && count($parsed['ids']) > self::BATCH_MAX_DELETE) {
                throw new ApiException(ErrorCode::VodBatchTooMany);
            }
        }

        return $parsed;
    }

    /**
     * @param array<int, int>      $targetIds
     * @param array<string, mixed> $ops
     *
     * @return array{updated: int, skipped: array<int, int>}
     */
    private function runBatchOnIds(array $targetIds, array $ops, bool $deleteAnyRecycle): array
    {
        $updated = 0;
        $skipped = [];
        foreach (array_chunk($targetIds, self::BATCH_CHUNK_SIZE) as $chunkIds) {
            $result = $this->processBatchChunk($chunkIds, $ops, $deleteAnyRecycle);
            $updated += $result['updated'];
            array_push($skipped, ...$result['skipped']);
            foreach ($result['deletedRows'] as $row) {
                $this->deleteOwnDiskImages($row);
            }
        }

        if ($updated > 0) {
            $this->cacheKey->bumpDomain('vod');
            $this->meiliSyncService->syncMany(MeiliMid::VOD, $targetIds);
        }

        return ['updated' => $updated, 'skipped' => $skipped];
    }

    /**
     * @param array<int, int>      $chunkIds
     * @param array<string, mixed> $ops      {@see parseBatchRequest()}
     *
     * @return array{updated: int, skipped: array<int, int>, deletedRows: array<int, array<string, mixed>>}
     */
    private function processBatchChunk(array $chunkIds, array $ops, bool $deleteAnyRecycle): array
    {
        /** @var ?array{columns: array<string, mixed>, hitsRandom: ?array{min: int, max: int}, tags: ?array<int, string>} $setFields */
        $setFields = $ops['setFields'];
        /** @var ?array<int, int> $tagIds */
        $tagIds = $ops['tagIds'];
        /** @var ?string $removePlayFlag */
        $removePlayFlag = $ops['removePlayFlag'];
        /** @var ?string $removeDownFlag */
        $removeDownFlag = $ops['removeDownFlag'];
        /** @var ?array{from: string, to: string} $renamePlayFlag */
        $renamePlayFlag = $ops['renamePlayFlag'];
        /** @var ?array{field: string, search: string, replace: string} $replace */
        $replace   = $ops['replace'];
        $doRecycle = (bool) $ops['recycle'];
        $doRestore = (bool) $ops['restore'];
        $doDelete  = (bool) $ops['delete'];

        /** @var array{updated: int, skipped: array<int, int>, deletedRows: array<int, array<string, mixed>>} $result */
        $result = DeadlockRetry::run(function () use ($chunkIds, $setFields, $tagIds, $removePlayFlag, $removeDownFlag, $renamePlayFlag, $replace, $doRecycle, $doRestore, $doDelete, $deleteAnyRecycle): array {
            return Db::transaction(function () use ($chunkIds, $setFields, $tagIds, $removePlayFlag, $removeDownFlag, $renamePlayFlag, $replace, $doRecycle, $doRestore, $doDelete, $deleteAnyRecycle): array {
                if ($doRecycle) {
                    $now = date('Y-m-d H:i:s');
                    // 独立审核 QA 第一轮 P3-1：先按当前状态精确选出真正会命中的
                    // id（同一事务内，不存在额外的 TOCTOU 窗口），再只更新这些
                    // 行——这样命中的 id 集合和更新的 id 集合是同一份，未命中的
                    // 直接算 skipped，不用像原来那样只知道"影响了几行"却不知道
                    // 是哪几行。
                    $matchedIds = array_map('intval', Db::name('vod')->whereIn('id', $chunkIds)->whereNull('recycled_at')->order('id', 'asc')->lock(true)->column('id'));
                    if ($matchedIds !== []) {
                        Db::name('vod')->whereIn('id', $matchedIds)->update(['recycled_at' => $now]);
                    }

                    return ['updated' => count($matchedIds), 'skipped' => array_values(array_diff($chunkIds, $matchedIds)), 'deletedRows' => []];
                }
                if ($doRestore) {
                    $matchedIds = array_map('intval', Db::name('vod')->whereIn('id', $chunkIds)->whereNotNull('recycled_at')->order('id', 'asc')->lock(true)->column('id'));
                    if ($matchedIds !== []) {
                        Db::name('vod')->whereIn('id', $matchedIds)->update(['recycled_at' => null]);
                    }

                    return ['updated' => count($matchedIds), 'skipped' => array_values(array_diff($chunkIds, $matchedIds)), 'deletedRows' => []];
                }
                if ($doDelete) {
                    return $this->deleteBatchChunk($chunkIds, $deleteAnyRecycle);
                }

                // 会写拆分表/content_tag 的块先按 id 升序锁主表行，防止与
                // VodService::update() 的加锁顺序相反导致死锁（计划做法「锁顺序」）；
                // 只改主表列的块（没有 tags/remove_*_flag/url replace）直接 UPDATE
                // 即可。独立审核 QA 第一轮 P1-2：`replace` 作用于 `play_url`/
                // `down_url` 时同样会写拆分表（`vod_play_url`/`vod_down_url`），
                // 原来漏了这一种，导致它跟 `VodService::update()` 的加锁顺序不一致
                // （对方是先锁 vod 行再写拆分表），两边并发时可能互相看不到对方已经
                // 锁的行、产生死锁，或者在没有加锁保护的情况下把已经被对方删除重建
                // 的拆分行悄悄"替换成功"却什么都没真正写进去。
                // ：`actor`/`director` 替换写 `vod_person`，改播放来源写 `vod_play_source`，同样先锁主表行。
                $replaceTouchesUrls = $replace !== null && in_array($replace['field'], ['play_url', 'down_url', 'actor', 'director'], true);
                if ($tagIds !== null || $removePlayFlag !== null || $removeDownFlag !== null || $renamePlayFlag !== null || $replaceTouchesUrls) {
                    Db::name('vod')->whereIn('id', $chunkIds)->order('id', 'asc')->lock(true)->select();
                }

                $guaranteed = $setFields !== null && ($setFields['columns'] !== [] || $setFields['hitsRandom'] !== null);

                if ($setFields !== null && $setFields['columns'] !== []) {
                    Db::name('vod')->whereIn('id', $chunkIds)->update($setFields['columns']);
                }
                if ($setFields !== null && $setFields['hitsRandom'] !== null) {
                    $min = $setFields['hitsRandom']['min'];
                    $max = $setFields['hitsRandom']['max'];
                    Db::name('vod')->whereIn('id', $chunkIds)->update([
                        'hits' => Db::raw('FLOOR(' . $min . ' + RAND() * (' . ($max - $min + 1) . '))'),
                    ]);
                }

                $updatedCount = 0;
                $skipped      = [];

                foreach ($chunkIds as $vodId) {
                    $touched = $guaranteed;

                    if ($tagIds !== null) {
                        $this->tagService->attachIds(1, $vodId, $tagIds);
                        $touched = true;
                    }
                    if ($removePlayFlag !== null && $this->applyRemoveFlag($vodId, 'vod_play_source', 'vod_play_url', $removePlayFlag)) {
                        $touched = true;
                    }
                    if ($removeDownFlag !== null && $this->applyRemoveFlag($vodId, 'vod_down_source', 'vod_down_url', $removeDownFlag)) {
                        $touched = true;
                    }
                    if ($renamePlayFlag !== null && $this->applyRenamePlayFlag($vodId, $renamePlayFlag['from'], $renamePlayFlag['to'])) {
                        $touched = true;
                    }
                    if ($replace !== null && $this->applyReplaceToVod($vodId, $replace)) {
                        $touched = true;
                    }

                    if ($touched) {
                        $updatedCount++;
                    } else {
                        $skipped[] = $vodId;
                    }
                }

                return ['updated' => $updatedCount, 'skipped' => $skipped, 'deletedRows' => []];
            });
        });

        return $result;
    }

    /**
     * 独立审核 QA 第一轮 P1-1：`$chunkIds` 是外层在这个块事务开始之前（可能
     * 隔了别的块、别的请求）就选出来的——如果这里直接按 id 删，"选中时在
     * 回收站、真正删除前被别人还原"这段窗口期完全没有防护，会把已经被还原的
     * 行也物理删掉。比照 `delete()`（单条物理删除）的做法：块事务内重新按
     * `recycled_at IS NOT NULL` 查一遍并加行锁，只删这次真正命中回收站的行；
     * `$chunkIds` 里没命中的（已经被还原）计入 `skipped`，不视为失败、不抛异常
     * ——批量操作里单个目标状态变化不该中断整个批次。
     *
     * @param array<int, int> $chunkIds
     *
     * @return array{updated: int, skipped: array<int, int>, deletedRows: array<int, array<string, mixed>>}
     */
    private function deleteBatchChunk(array $chunkIds, bool $anyRecycle = false): array
    {
        // ：filter 模式彻底删除照 v10 `delData()` `_recycle=all`，命中的全部行都删（不要求在回收站）。
        $query = Db::name('vod')->whereIn('id', $chunkIds);
        if (!$anyRecycle) {
            $query->whereNotNull('recycled_at');
        }
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $query->order('id', 'asc')->lock(true)->select()->toArray();

        $matchedIds = array_map(static fn (array $row): int => (int) $row['id'], $rows);
        $skipped    = array_values(array_diff($chunkIds, $matchedIds));

        foreach ($rows as $row) {
            $vodId = (int) $row['id'];
            Db::name('vod_play_url')->where('vod_id', $vodId)->delete();
            Db::name('vod_play_source')->where('vod_id', $vodId)->delete();
            Db::name('vod_down_url')->where('vod_id', $vodId)->delete();
            Db::name('vod_down_source')->where('vod_id', $vodId)->delete();
            Db::name('vod_person')->where('vod_id', $vodId)->delete();
            Db::name('vod_plot')->where('vod_id', $vodId)->delete();
            Db::name('vod_i18n')->where('vod_id', $vodId)->delete();
            Db::name('content_tag')->where('mid', 1)->where('rid', $vodId)->delete();
            Db::name('content_class')->where('mid', 1)->where('rid', $vodId)->delete();
            Db::name('vod')->where('id', $vodId)->delete();
        }

        return ['updated' => count($rows), 'skipped' => $skipped, 'deletedRows' => $rows];
    }

    /**
     * 删除匹配 `$flag` 的整条线路（及其地址）。阶段 2F 修正：剩余线路
     * **不再重排** `sid`——旧实现按剩余行的排名把 `sid` 压缩为 `1..n`，
     * 会让写入的播放记录/`vod_play_fail`/弹幕等按 `(vod_id, sid[, nid])`
     * 的引用静默错位，与 v10「下标前移」的行为不同、且是应当修正的问题。
     */
    private function applyRemoveFlag(int $vodId, string $sourceTable, string $urlTable, string $flag): bool
    {
        $source = Db::name($sourceTable)->where('vod_id', $vodId)->where('flag', $flag)->find();
        if ($source === null) {
            return false;
        }

        Db::name($urlTable)->where('source_id', $source['id'])->delete();
        Db::name($sourceTable)->where('id', $source['id'])->delete();

        return true;
    }

    /**
     * 单个字段的批量替换（`str_replace`，区分大小写）。成功写入返回
     * `true`，校验失败（超长/含格式字符/URL 协议不合法）返回 `false`
     * （调用方计入 `skipped`，不写入、不抛异常——批量操作里单行失败不能
     * 中断整个批次）。
     *
     * @param array{field: string, search: string, replace: string} $replace
     */
    private function applyReplaceToVod(int $vodId, array $replace): bool
    {
        $field       = $replace['field'];
        $search      = $replace['search'];
        $replacement = $replace['replace'];

        if ($field === 'play_url' || $field === 'down_url') {
            return $this->applyReplaceToUrls($vodId, $field, $search, $replacement);
        }
        if ($field === 'actor' || $field === 'director') {
            return $this->applyReplaceToPersons($vodId, self::ROLE_MAP[$field], $search, $replacement);
        }

        $current = (string) Db::name('vod')->where('id', $vodId)->value($field);
        $new     = str_replace($search, $replacement, $current);

        if ($field === 'content') {
            if (strlen($new) > self::REPLACE_FIELD_MAX_LENGTH['content']) {
                return false;
            }
            Db::name('vod')->where('id', $vodId)->update(['content' => HtmlSanitizer::purify($new)]);

            return true;
        }

        // $field 走到这里已经排除 play_url/down_url（上面提前 return），
        // 剩下的取值必然是 REPLACE_FIELD_MAX_LENGTH 的键（normalizeBatchReplace()
        // 已按 REPLACE_FIELDS 白名单校验过）；?? 只是为了不依赖 PHPStan 对
        // 常量数组字面量键的窄化推断，不会真的走到 InternalError 分支。
        $maxLength = self::REPLACE_FIELD_MAX_LENGTH[$field] ?? null;
        if ($maxLength === null) {
            throw new ApiException(ErrorCode::InternalError);
        }
        if (mb_strlen($new) > $maxLength || FormatCharGuard::hasDisallowedChar($new)) {
            return false;
        }

        // 独立审核决议（计划做法第 2 条第 4 点）：`name` 被替换后 `en`/`letter`
        // 不重新派生，与 v10 行为一致，这里不额外调用 resolveEn()/resolveLetter()。
        Db::name('vod')->where('id', $vodId)->update([$field => $new]);

        return true;
    }

    /**
     * `play_url`/`down_url`：对该影片名下全部地址逐条替换，按"该影片原子"
     * 处理——任一地址替换后不合法，整条影片本次替换全部跳过（不做半条影片
     * 生效、半条影片不生效），返回是否成功写入。
     *
     * 独立审核 QA 第一轮 P1-2：调用方（`processBatchChunk()`）已经把这个
     * 分支并入了"先按 id 升序锁 vod 主表行"的预锁范围，与 `VodService::
     * update()` 锁顺序一致，理论上不会再出现"这里读到的行，落更新语句时已经
     * 被并发的 update() 删掉重建"这种情况；下面拆成 `readReplaceUrlUpdates()`
     * （读取 + 校验，产出"行 id => 新 url"的映射）与 `writeReplaceUrlUpdates()`
     * （按行 id 落更新、核对受影响行数）两个私有方法，除了各自单一职责更清楚，
     * 也是独立审核 QA 复核第二轮的要求：测试需要在"读取之后、写入之前"这个
     * 窗口注入并发场景（模拟另一个事务已经把这些 url 行删掉重建），不给生产
     * 代码本身加任何测试专用钩子，只能靠拆分出一个可以分别反射调用的读/写
     * 边界。
     */
    private function applyReplaceToUrls(int $vodId, string $field, string $search, string $replacement): bool
    {
        $table   = $field === 'play_url' ? 'vod_play_url' : 'vod_down_url';
        $updates = $this->readReplaceUrlUpdates($vodId, $table, $field, $search, $replacement);

        if ($updates === false) {
            return false;
        }

        return $this->writeReplaceUrlUpdates($table, $updates);
    }

    /**
     * @return array<int, string>|false `行 id => 替换后的新 url` 的映射（值
     *                                   与原值相同的行不需要真的写，不出现在
     *                                   映射里）；`false` 表示校验失败，整条
     *                                   影片本次替换跳过。
     */
    private function readReplaceUrlUpdates(int $vodId, string $table, string $field, string $search, string $replacement): array|false
    {
        /** @var array<int, array<string, mixed>> $rows */
        $rows = Db::name($table)->where('vod_id', $vodId)->select()->toArray();
        if ($rows === []) {
            return false;
        }

        $updates = [];
        foreach ($rows as $row) {
            // trim 后再做长度/FormatCharGuard/协议校验，与 2B `assertGuardedString()`
            // + `normalizeSourceList()` 里 url 字段的校验顺序保持一致。
            $old = (string) $row['url'];
            $new = trim(str_replace($search, $replacement, $old));
            if (mb_strlen($new) > 1024 || FormatCharGuard::hasDisallowedChar($new) || !$this->isReplacedSourceUrlValid($field, $new)) {
                return false;
            }
            if ($new !== $old) {
                $updates[(int) $row['id']] = $new;
            }
        }

        return $updates;
    }

    /**
     * @param array<int, string> $updates `行 id => 新 url`
     */
    private function writeReplaceUrlUpdates(string $table, array $updates): bool
    {
        foreach ($updates as $id => $url) {
            $affected = Db::name($table)->where('id', $id)->update(['url' => $url]);
            if ($affected === 0) {
                // 受影响行数为 0：这一行已经不存在了（被并发写入删掉重建），
                // 不能当成功写入算，也不能只跳过这一行——整条影片本次替换
                // 全部跳过（与上面校验失败分支的"该影片原子"处理一致）。
                return false;
            }
        }

        return true;
    }

    /**
     * `replace` 操作对 `play_url`/`down_url` 替换结果的协议校验，独立封装成
     * 这一个方法，调用方（`applyReplaceToUrls()`）不用关心具体校验实现：
     * `fix/stage2b-qa` 合并后统一改为调用 2B 的 `UrlSchemeGuard`，与
     * `normalizeSourceList()` 里播放/下载地址的协议白名单同一套判定
     * （含 HTML 实体、百分号编码、全角冒号归一化）。
     */
    private function isReplacedSourceUrlValid(string $field, string $url): bool
    {
        $allowedSchemes = $field === 'play_url' ? UrlSchemeGuard::PLAY_URL_SCHEMES : UrlSchemeGuard::DOWN_URL_SCHEMES;

        return UrlSchemeGuard::isAllowedScheme($url, $allowedSchemes);
    }

    /**
     * @return array{columns: array<string, mixed>, hitsRandom: ?array{min: int, max: int}, tags: ?array<int, string>}
     */
    private function normalizeBatchSet(mixed $raw): array
    {
        // 空数组 `[]` 在 PHP 里 `array_is_list()` 恒为 true（PHPStan 也据此推导
        // 出走到 `$raw === []` 时 `$raw` 已经不可能是空数组），所以下面不需要再
        // 单独判断空数组，`array_is_list($raw)` 这一项已经把它挡住了。
        if (!is_array($raw) || array_is_list($raw)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        foreach (array_keys($raw) as $key) {
            if (!in_array($key, self::ALLOWED_SET_KEYS, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        $hasStatus      = array_key_exists('status', $raw);
        $hasRemark      = array_key_exists('audit_remark', $raw);
        $hasPublishedAt = array_key_exists('published_at', $raw);
        if (($hasRemark || $hasPublishedAt) && !$hasStatus) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $columns = [];

        if (array_key_exists('level', $raw)) {
            $columns['level'] = $this->uintInRange($raw['level'], 0, 9);
        }
        if (array_key_exists('is_locked', $raw)) {
            $columns['is_locked'] = $this->uintInRange($raw['is_locked'], 0, 1);
        }
        if (array_key_exists('copyright', $raw)) {
            $columns['copyright'] = $this->uintInRange($raw['copyright'], 0, 1);
        }
        if (array_key_exists('points_play', $raw)) {
            $columns['points_play'] = $this->uintInRange($raw['points_play'], 0, 65535);
        }
        if (array_key_exists('points_down', $raw)) {
            $columns['points_down'] = $this->uintInRange($raw['points_down'], 0, 65535);
        }
        if (array_key_exists('type_id', $raw)) {
            if (!$this->strictPosInt($raw['type_id'])) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $typeId = (int) $raw['type_id'];
            $type   = Db::name('type')->where('id', $typeId)->find();
            if ($type === null || (int) $type['mid'] !== 1) {
                throw new ApiException(ErrorCode::VodTypeInvalid);
            }
            $columns['type_id']   = $typeId;
            $columns['type_id_1'] = (int) $type['pid'];
        }

        if ($hasStatus) {
            if (!$this->strictUint($raw['status']) || (int) $raw['status'] > 4) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $status            = (int) $raw['status'];
            $columns['status'] = $status;

            if ($status === 2) {
                $remark = $hasRemark ? $raw['audit_remark'] : null;
                if (!is_string($remark) || trim($remark) === '') {
                    throw new ApiException(ErrorCode::VodRejectRemarkRequired);
                }
                $remark = trim($remark);
                if (mb_strlen($remark) > 255 || FormatCharGuard::hasDisallowedChar($remark)) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }
                $columns['audit_remark'] = $remark;
                $columns['published_at'] = null;
            } elseif ($status === 4) {
                if (!$hasPublishedAt || !is_string($raw['published_at']) || $raw['published_at'] === '') {
                    throw new ApiException(ErrorCode::VodPublishTimeRequired);
                }
                $publishedAt = $this->parsePublishedAt($raw['published_at']);
                $now         = date('Y-m-d H:i:s');
                if ($publishedAt === null || $publishedAt <= $now) {
                    throw new ApiException(ErrorCode::VodPublishTimeFuture);
                }
                $columns['published_at'] = $publishedAt;
                $columns['audit_remark'] = '';
            } else {
                $columns['audit_remark'] = '';
                $columns['published_at'] = null;
            }
        }

        $hitsRandom = null;
        if (array_key_exists('hits_random', $raw)) {
            $hr = $raw['hits_random'];
            if (!is_array($hr) || array_is_list($hr)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            foreach (array_keys($hr) as $key) {
                if (!in_array($key, ['min', 'max'], true)) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }
            }
            if (!array_key_exists('min', $hr) || !array_key_exists('max', $hr)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $min = $this->uintInRange($hr['min'], 0, 4294967295);
            $max = $this->uintInRange($hr['max'], 0, 4294967295);
            if ($min > $max) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $hitsRandom = ['min' => $min, 'max' => $max];
        }

        $tags = array_key_exists('tags', $raw) ? $this->normalizeNameList($raw['tags'], self::MAX_TAGS) : null;

        return ['columns' => $columns, 'hitsRandom' => $hitsRandom, 'tags' => $tags];
    }

    private function uintInRange(mixed $value, int $min, int $max): int
    {
        if (!$this->strictUint($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $int = (int) $value;
        if ($int < $min || $int > $max) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $int;
    }

    /**
     * @return array{field: string, search: string, replace: string}
     */
    private function normalizeBatchReplace(mixed $raw): array
    {
        if (!is_array($raw) || array_is_list($raw)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        foreach (array_keys($raw) as $key) {
            if (!in_array($key, ['field', 'search', 'replace'], true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }
        if (!array_key_exists('field', $raw) || !is_string($raw['field']) || !in_array($raw['field'], self::REPLACE_FIELDS, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $search = $raw['search'] ?? null;
        if (!is_string($search) || $search === '' || mb_strlen($search) > 255) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $replacement = $raw['replace'] ?? null;
        if (!is_string($replacement) || mb_strlen($replacement) > 255) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return ['field' => $raw['field'], 'search' => $search, 'replace' => $replacement];
    }

    /**
     * @return array<int, int>
     */
    private function normalizeBatchIds(mixed $raw): array
    {
        if (!is_array($raw) || !array_is_list($raw) || $raw === [] || count($raw) > 1000) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $ids = [];
        foreach ($raw as $item) {
            if (!$this->strictPosInt($item) || (int) $item > 4294967295) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $ids[] = (int) $item;
        }

        $ids = array_values(array_unique($ids));
        sort($ids);

        return $ids;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function boolOpFlag(array $data, string $key): bool
    {
        if (!array_key_exists($key, $data)) {
            return false;
        }
        if ($data[$key] !== true) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return true;
    }

    // ==================================================================
    // 阶段 2C 计划：POST /admin/vods/replace-flag。
    // ==================================================================

    /**
     * @param array<string, mixed> $data
     *
     * @return array{play: int, down: int}
     */
    public function replaceFlag(array $data): array
    {
        $this->assertNoUnknownKeys($data, ['old', 'new', 'scope']);

        if (!array_key_exists('old', $data) || !array_key_exists('new', $data) || $data['old'] === null || $data['new'] === null) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $old = $this->normalizePlayCode($data['old'], true);
        $new = $this->normalizePlayCode($data['new'], true);
        if ($old === $new) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $scope = $data['scope'] ?? 'both';
        if (!is_string($scope) || !in_array($scope, ['play', 'down', 'both'], true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $playCount = $scope !== 'down' ? $this->replaceFlagInTable('vod_play_source', $old, $new) : 0;
        $downCount = $scope !== 'play' ? $this->replaceFlagInTable('vod_down_source', $old, $new) : 0;

        if ($playCount > 0 || $downCount > 0) {
            $this->cacheKey->bumpDomain('vod');
        }

        return ['play' => $playCount, 'down' => $downCount];
    }

    /**
     * 精确匹配（不是子串替换）；按 `id` 升序分块循环处理直到没有匹配行，
     * 不设总量上限（计划做法第 3 条）。
     */
    private function replaceFlagInTable(string $table, string $old, string $new): int
    {
        $total = 0;

        while (true) {
            $ids = Db::name($table)->where('flag', $old)->order('id', 'asc')->limit(self::BATCH_CHUNK_SIZE)->column('id');
            if ($ids === []) {
                break;
            }

            $count = DeadlockRetry::run(function () use ($table, $old, $new, $ids): int {
                return Db::name($table)->whereIn('id', $ids)->where('flag', $old)->update(['flag' => $new]);
            });

            $total += $count;
            if ($count === 0) {
                // 防御性退出：理论上不应该发生（上面刚查到匹配行），避免死循环。
                break;
            }
        }

        return $total;
    }
    /**
     * ：`rename_play_flag {from, to}`，把来源为 `from` 的播放组改成 `to`（v10 `ck_play`）。
     *
     * @return array{from: string, to: string}
     */
    private function normalizeRenamePlayFlag(mixed $raw): array
    {
        if (!is_array($raw) || array_is_list($raw) || array_keys($raw) !== ['from', 'to'] && array_keys($raw) !== ['to', 'from']) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $from = $this->normalizePlayCode($raw['from'], true);
        $to   = $this->normalizePlayCode($raw['to'], true);
        if ($from === $to) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return ['from' => $from, 'to' => $to];
    }

    /**
     * ：把来源 `$from` 的播放组改成 `$to`；该部已有 `$to` 组时跳过（避免同一部出现两个同名来源）。
     */
    private function applyRenamePlayFlag(int $vodId, string $from, string $to): bool
    {
        if (Db::name('vod_play_source')->where('vod_id', $vodId)->where('flag', $to)->count() > 0) {
            return false;
        }

        return Db::name('vod_play_source')->where('vod_id', $vodId)->where('flag', $from)->update(['flag' => $to]) > 0;
    }

    /**
     * ：`actor`/`director` 替换照 v10 `batch_replace()`（对逗号拼接的整串 `str_replace`），
     * 替换后按逗号重新拆分写回该角色的 `vod_person`；任一姓名超长或含格式字符则整部跳过。
     */
    private function applyReplaceToPersons(int $vodId, int $role, string $search, string $replacement): bool
    {
        $names = array_map('strval', Db::name('vod_person')->where('vod_id', $vodId)->where('role', $role)->order('sort', 'asc')->column('name'));
        $old   = implode(',', $names);
        $new   = str_replace($search, $replacement, $old);
        if ($new === $old) {
            return false;
        }

        $list = [];
        foreach (explode(',', $new) as $name) {
            $name = trim($name);
            if ($name === '' || in_array($name, $list, true)) {
                continue;
            }
            if (mb_strlen($name) > 100 || FormatCharGuard::hasDisallowedChar($name)) {
                return false;
            }
            $list[] = $name;
        }

        Db::name('vod_person')->where('vod_id', $vodId)->where('role', $role)->delete();
        foreach ($list as $sort => $name) {
            Db::name('vod_person')->insert(['vod_id' => $vodId, 'role' => $role, 'actor_id' => 0, 'name' => $name, 'sort' => $sort]);
        }

        return true;
    }
}
