<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\AnnexMid;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\content\BatchChunkRunner;
use app\common\service\content\ContentI18nRepository;
use app\common\service\content\ContentTaxonomyReader;
use app\common\service\content\DiskImageCleaner;
use app\common\service\content\RecycleBinService;
use app\common\service\contentbatch\FilterBatchable;
use app\common\service\search\MeiliMid;
use app\common\service\search\MeiliSyncService;
use app\common\util\CacheKey;
use app\common\util\ChineseVariants;
use app\common\util\ContentProtocol;
use app\common\util\ContentUptime;
use app\common\util\DeadlockRetry;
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
 * 网址导航（阶段 4B「专题与网址导航后台」计划任务 4B-2）：保存（含 i18n/
 * tag/class）、详情、列表、回收站、物理删除、批量。骨架照抄 `ActorService`
 * （阶段 4A），与其差异点（均按计划做法核实过）：
 *
 * - `mid=11`（注意是修正后的口径，不是 v10/旧注释里的 9），`type_id` 必须
 *   命中 `type` 表且 `mid=11`，否则 422 `website_type_invalid`；
 *   `type_id_1` 回填父分类 id。
 * - v10 `mac_website` 有 `website_class`（逗号串），与 `website_tag` 同构，
 *   `KlassService::ALLOWED_MID` 已登记 11——`classes` 走 `KlassService`，
 *   与 `tags` 走 `TagService` 同一口径（均 `mid=11`）。
 * - `website.name` 列宽只有 60（不是 `actor.name` 的 255），`website_i18n.
 *   name` 同样只有 60——`ContentI18nRepository::normalize()` 阶段 4B 新增的
 *   `$maxLengthOverrides` 参数按此覆盖默认的 255。
 * - `pic_screenshot` 是 JSON 数组（URL 字符串列表），每项都过
 *   `UrlSchemeGuard`（同 `pic`），上限 50 项；全量替换语义，未提交时保留
 *   原值。
 * - `referer`/`referer_day`/`referer_week`/`referer_month`/`referer_at`
 *   与 `hits`/`hits_day`/`hits_week`/`hits_month`/`hits_at`、`score`/
 *   `score_all`/`score_num`/`up`/`down` 一律只读，不在允许键集合内，传入
 *   即 422（未知键）——计数由 4D 的 `visit`/`hit` 端点经缓冲写入。
 * - `website.sort` 建表是普通有符号 `integer`（不是 `topic.sort` 那种
 *   `smallint unsigned`），上限按有符号 32 位整数的正数上界
 *   `2147483647`（下限仍是 0，同其它 UINT_FIELDS 口径，站长不需要负数
 *   排序）。
 * - `website`/`website_i18n.content` 建表显式声明 `limit=>16777215`，是
 *   `MEDIUMTEXT`，与 `art`/`vod`/`manga` 同一档，不是 `actor`/`role`/
 *   `topic` 那种未声明 `limit` 的 `TEXT`（65535 字节）。
 * - 批量项只有 `status`/`is_locked`/`level`/`type_id`（计划原文没有列
 *   `随机 hits`，与 `TopicService`/`ActorService` 的批量项集合不同，
 *   照字面实现，不额外加 `hits_random`）。
 * - 物理删除：清 `website_i18n`、`content_tag`/`content_class`（`mid=11`）
 *   两张关联表；不做 v10 的 `mac_tmpwebsite` 查重（阶段 12）。
 * - `website` 表落地时同样缺 `recycled_at`，随新迁移
 *   `20260912000002_add_recycled_at_to_topic_website.php` 一并补齐。
 */
final class WebsiteService implements FilterBatchable
{
    use ConcernsStrictIntegers;

    /** `mid=11`：网址导航模块（`type`/`content_tag`/`content_class` 共用）。 */
    private const MID = 11;

    /** `website_i18n` 的可译字段白名单（阶段 4B-0，没有 `alias`/`seo_*`； 补 v10 `mac_content_lang_fields('website')` 的 area/lang/tag/class/remarks；v10 `website_lang` 的键是 `language`）。 */
    private const I18N_FIELDS = ['name', 'sub', 'blurb', 'content', 'area', 'language', 'tag', 'class', 'remarks'];

    /** `website_i18n.name` 实际列宽只有 60，覆盖 `ContentI18nRepository` 通用的 255；`remarks` 是  新列 varchar(255)，不是通用的 100。 */
    private const I18N_MAX_LENGTH_OVERRIDES = ['name' => 60, 'remarks' => 255];

    /** `website`/`website_i18n.content` 建表显式声明 `limit=>16777215`，是 MEDIUMTEXT。 */
    private const CONTENT_MAX_BYTES = 16777215;

    private const ALLOWED_TOP_LEVEL_KEYS = [
        'type_id', 'name', 'en', 'sub', 'letter', 'color', 'is_locked', 'sort',
        'jump_url', 'pic', 'pic_screenshot', 'logo', 'area', 'lang', 'level',
        'remarks', 'tpl', 'blurb', 'content', 'made_at', 'status', 'tags', 'classes', 'i18n',
    ];

    /** 单行文本字段：键 => 列宽。全部经 trim + `FormatCharGuard`。 */
    private const STRING_FIELDS = [
        'sub'     => 255, 'color' => 6, 'area' => 20, 'lang' => 20,
        'remarks' => 100, 'tpl' => 30, 'blurb' => 255, 'logo' => 255,
    ];

    /** `website.name` 列宽只有 60（不是 `actor.name` 的 255）。 */
    private const NAME_MAX_LENGTH = 60;

    /** 非负整数字段：键 => 上限（下限恒为 0）。`sort` 是有符号 `integer`，按其正数上界。 */
    private const UINT_FIELDS = ['level' => 9, 'is_locked' => 1, 'sort' => 2147483647];

    private const MAX_PIC_SCREENSHOT = 50;

    private const URL_OR_EMPTY = '/^($|https?:\/\/\S+$|\/(?!\/|\\\\)\S*$)/D';

    private const MAX_TAGS    = 50;
    private const MAX_CLASSES = 20;

    private const ALLOWED_BATCH_KEYS = ['ids', 'filter', 'set', 'delete'];
    private const BATCH_CHUNK_SIZE   = 1000;

    public function __construct(
        private readonly TagService $tagService,
        private readonly AutoTagService $autoTagService,
        private readonly KlassService $klassService,
        private readonly CacheKey $cacheKey,
        private readonly ContentI18nRepository $i18nRepository,
        private readonly ContentTaxonomyReader $taxonomyReader,
        private readonly RecycleBinService $recycleBinService,
        private readonly DiskImageCleaner $diskImageCleaner,
        private readonly BatchChunkRunner $batchChunkRunner,
        private readonly MeiliSyncService $meiliSyncService,
        private readonly PageCacheInvalidator $pageCacheInvalidator,
        private readonly ConfigService $configService,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function create(array $data): array
    {
        return $this->save(null, $data);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function update(int $id, array $data): array
    {
        return $this->save($id, $data);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function save(?int $id, array $data): array
    {
        // ：`uptag` 用云服务关键词覆盖标签（v10「更新标签」勾选），先于未知键校验处理并去掉该键。
        $data = $this->autoTagService->applyUptag(self::MID, $id, $data);
        // ：v10「更新时间」勾选，取出后再做未知键校验。
        $uptime = ContentUptime::pull($data);
        $this->assertNoUnknownKeys($data, self::ALLOWED_TOP_LEVEL_KEYS);

        $tagNames   = array_key_exists('tags', $data) ? $this->normalizeNameList($data['tags'], self::MAX_TAGS) : [];
        $classNames = array_key_exists('classes', $data) ? $this->normalizeNameList($data['classes'], self::MAX_CLASSES) : [];

        $tagIds   = $this->tagService->resolveIds($tagNames);
        $classIds = $this->klassService->resolveIds(self::MID, $classNames);

        $websiteId = DeadlockRetry::run(function () use ($id, $data, $tagIds, $classIds, $uptime): int {
            return Db::transaction(function () use ($id, $data, $tagIds, $classIds, $uptime): int {
                return $this->persist($id, $data, $tagIds, $classIds, $uptime);
            });
        });

        $this->cacheKey->bumpDomain('website');
        $this->meiliSyncService->syncOne(MeiliMid::WEBSITE, $websiteId);

        $detail = $this->detail($websiteId);
        $this->pageCacheInvalidator->invalidateContent('website', $websiteId, (int) $detail['type_id']);

        return $detail;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<int, int>      $tagIds
     * @param array<int, int>      $classIds
     */
    private function persist(?int $id, array $data, array $tagIds, array $classIds, bool $uptime = true): int
    {
        $isNew = $id === null;
        $now   = date('Y-m-d H:i:s');

        $existing = null;
        if (!$isNew) {
            $existing = Db::name('website')->where('id', $id)->lock(true)->find();
            if ($existing === null || $existing['recycled_at'] !== null) {
                throw new ApiException(ErrorCode::NotFound);
            }
        }

        [$typeId, $typeId1] = $this->resolveType($data, $existing, $isNew);

        $attributes = ['type_id' => $typeId, 'type_id_1' => $typeId1];

        foreach (self::STRING_FIELDS as $key => $maxLength) {
            $attributes[$key] = $this->mergeGuardedString($data, $existing, $key, $maxLength);
        }

        $attributes['pic'] = $this->mergeGuardedString($data, $existing, 'pic', 1024);
        if (array_key_exists('pic', $data) && $attributes['pic'] !== '' && !UrlSchemeGuard::isAllowedScheme($attributes['pic'], UrlSchemeGuard::IMAGE_URL_SCHEMES)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if (array_key_exists('logo', $data) && $attributes['logo'] !== '' && !UrlSchemeGuard::isAllowedScheme($attributes['logo'], UrlSchemeGuard::IMAGE_URL_SCHEMES)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        foreach (self::UINT_FIELDS as $key => $max) {
            $attributes[$key] = $this->mergeUint($data, $existing, $key, $max);
        }

        $attributes['jump_url']       = $this->mergeUrl($data, $existing, 'jump_url', 255);
        $picScreenshot                = $this->resolvePicScreenshot($data, $existing);
        $attributes['pic_screenshot'] = json_encode($picScreenshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $name = $this->mergeGuardedString($data, $existing, 'name', self::NAME_MAX_LENGTH);
        if (trim($name) === '') {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $attributes['name'] = $name;

        $attributes['en']      = $this->resolveEn($data, $existing, $name);
        $attributes['letter']  = $this->resolveLetter($data, $existing, $attributes['en']);
        $attributes['content'] = $this->mergeContent($data, $existing);
        $attributes['made_at'] = $this->mergeNullableDatetime($data, $existing, 'made_at');

        if (array_key_exists('status', $data)) {
            if (!$this->strictUint($data['status']) || (int) $data['status'] > 1) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $attributes['status'] = (int) $data['status'];
        } else {
            $attributes['status'] = $existing === null ? 0 : (int) ($existing['status'] ?? 0);
        }

        $i18n = array_key_exists('i18n', $data)
            ? $this->i18nRepository->normalize($data['i18n'], self::I18N_FIELDS, self::CONTENT_MAX_BYTES, self::I18N_MAX_LENGTH_OVERRIDES)
            : [];

        if ($isNew) {
            $attributes['created_at'] = $now;
            $attributes['updated_at'] = $now;
            $websiteId                = (int) Db::name('website')->insertGetId($attributes);
        } else {
            if ($uptime) {
                $attributes['updated_at'] = $now;
            }
            Db::name('website')->where('id', $id)->update($attributes);
            $websiteId = (int) $id;
        }

        $this->tagService->attachIds(self::MID, $websiteId, $tagIds);
        $this->klassService->attachIds(self::MID, $websiteId, $classIds);

        $this->i18nRepository->write('website_i18n', 'website_id', $websiteId, $i18n, $now, self::I18N_FIELDS);

        return $websiteId;
    }

    /**
     * `type_id` 必须命中 `type` 表且 `mid=11`（注意是修正后的口径，不是
     * v10/旧注释里的 9），否则 422 `website_type_invalid`；`type_id_1`
     * 回填父分类 id。
     *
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
        if ($type === null || (int) $type['mid'] !== self::MID) {
            throw new ApiException(ErrorCode::WebsiteTypeInvalid);
        }

        $typeId1 = (int) $type['pid'];

        return [$typeId, $typeId1];
    }

    /**
     * `pic_screenshot` 全量替换语义：JSON 数组（URL 字符串列表），每项
     * 经 trim + `FormatCharGuard` + `UrlSchemeGuard`（同 `pic`），上限
     * 50 项；未提交时保留原值。
     *
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $existing
     *
     * @return array<int, string>
     */
    private function resolvePicScreenshot(array $data, ?array $existing): array
    {
        if (!array_key_exists('pic_screenshot', $data)) {
            if ($existing === null || $existing['pic_screenshot'] === null) {
                return [];
            }

            return (array) json_decode((string) $existing['pic_screenshot'], true);
        }

        $raw = $data['pic_screenshot'];
        if (!is_array($raw) || !array_is_list($raw)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if (count($raw) > self::MAX_PIC_SCREENSHOT) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $result = [];
        foreach ($raw as $item) {
            $url = $this->assertGuardedString($item, 1024);
            if ($url !== '' && !UrlSchemeGuard::isAllowedScheme($url, UrlSchemeGuard::GENERIC_URL_SCHEMES)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $result[] = $url;
        }

        return $result;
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
    private function mergeContent(array $data, ?array $existing): string
    {
        if (!array_key_exists('content', $data)) {
            return $existing !== null ? (string) $existing['content'] : '';
        }

        $value = $data['content'];
        if (!is_string($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if (strlen($value) > self::CONTENT_MAX_BYTES) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        // ：v10 `admin/controller/Website.php:203` 对网址正文整段做 `<upload.protocol>:` → `mac:`
        return ContentProtocol::allToMac(HtmlSanitizer::purify($value), ImageProtocol::fromConfig($this->configService));
    }

    /**
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $existing
     */
    private function mergeNullableDatetime(array $data, ?array $existing, string $key): ?string
    {
        if (!array_key_exists($key, $data)) {
            return $existing !== null ? $existing[$key] : null;
        }

        $value = $data[$key];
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
    private function mergeGuardedString(array $data, ?array $existing, string $key, int $maxLength): string
    {
        if (!array_key_exists($key, $data)) {
            return (string) ($existing[$key] ?? '');
        }

        return $this->assertGuardedString($data[$key], $maxLength);
    }

    private function assertGuardedString(mixed $value, int $maxLength): string
    {
        if (!is_string($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $value = trim($value);
        if (mb_strlen($value) > $maxLength || FormatCharGuard::hasDisallowedChar($value)) {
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
     * @return array<string, mixed>
     */
    public function detail(int $id): array
    {
        $row = Db::name('website')->where('id', $id)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        $tags    = $this->taxonomyReader->tagNames(self::MID, $id);
        $classes = $this->taxonomyReader->classNames(self::MID, $id);

        $i18nRows = Db::name('website_i18n')->where('website_id', $id)->select()->toArray();

        return [
            'id'             => (int) $row['id'],
            'type_id'        => (int) $row['type_id'],
            'type_id_1'      => (int) $row['type_id_1'],
            'name'           => (string) $row['name'],
            'sub'            => (string) $row['sub'],
            'en'             => (string) $row['en'],
            'status'         => (int) $row['status'],
            'letter'         => (string) $row['letter'],
            'color'          => (string) $row['color'],
            'is_locked'      => (int) $row['is_locked'],
            'sort'           => (int) $row['sort'],
            'jump_url'       => (string) $row['jump_url'],
            'pic'            => (string) $row['pic'],
            'pic_screenshot' => $row['pic_screenshot'] === null ? [] : (array) json_decode((string) $row['pic_screenshot'], true),
            'logo'           => (string) $row['logo'],
            'area'           => (string) $row['area'],
            'lang'           => (string) $row['lang'],
            'level'          => (int) $row['level'],
            'hits'           => (int) $row['hits'],
            'hits_day'       => (int) $row['hits_day'],
            'hits_week'      => (int) $row['hits_week'],
            'hits_month'     => (int) $row['hits_month'],
            'referer'        => (int) $row['referer'],
            'referer_day'    => (int) $row['referer_day'],
            'referer_week'   => (int) $row['referer_week'],
            'referer_month'  => (int) $row['referer_month'],
            'score'          => (float) $row['score'],
            'score_all'      => (int) $row['score_all'],
            'score_num'      => (int) $row['score_num'],
            'up'             => (int) $row['up'],
            'down'           => (int) $row['down'],
            'remarks'        => (string) $row['remarks'],
            'tpl'            => (string) $row['tpl'],
            'blurb'          => (string) $row['blurb'],
            'content'        => (string) $row['content'],
            'hits_at'        => $row['hits_at'],
            'made_at'        => $row['made_at'],
            'referer_at'     => $row['referer_at'],
            'created_at'     => $row['created_at'],
            'updated_at'     => $row['updated_at'],
            'recycled_at'    => $row['recycled_at'],
            'tags'           => $tags,
            'classes'        => $classes,
            'i18n'           => $this->i18nRepository->format($i18nRows, self::I18N_FIELDS),
        ];
    }

    /**
     * `$repeat`：只列「名称重复」的网址
     * （同名且未进回收站的行数 > 1），按名称升序、同名按 id 升序，忽略 `$order`。v10 用物理临时表取
     * `GROUP BY website_name HAVING COUNT>1`，v11 用子查询得到同样结果（类 1 架构偏离，不建临时表）。
     * 与 `ArtService::list()` 的 repeat 同一写法：其它筛选条件仍然生效，重复判定只看未回收的行。
     *
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function list(WebsiteListFilter $filter, int $page, int $perPage, string $order, bool $repeat = false): array
    {
        $query = Db::name('website');
        $this->applyFilter($query, $filter);

        if ($repeat) {
            $table = $query->getTable();
            $query->whereRaw("name IN (SELECT name FROM `{$table}` WHERE recycled_at IS NULL GROUP BY name HAVING COUNT(*) > 1)");
        }

        $total = (clone $query)->count();

        $column = match ($order) {
            'id'         => 'id',
            'hits'       => 'hits',
            'hits_day'   => 'hits_day',
            'hits_week'  => 'hits_week',
            'hits_month' => 'hits_month',
            default      => 'updated_at',
        };

        if ($repeat) {
            $query->order('name', 'asc')->order('id', 'asc');
        } else {
            $query->order($column, 'desc')->order('id', 'desc');
        }

        $rows = $query
            ->field(['id', 'type_id', 'type_id_1', 'name', 'en', 'status', 'sort', 'level', 'is_locked', 'jump_url', 'pic', 'hits', 'hits_day', 'hits_week', 'hits_month', 'updated_at', 'recycled_at'])
            ->page($page, $perPage)->select()->toArray();

        $items = array_map(static fn (array $row): array => [
            'id'        => (int) $row['id'],
            'type_id'   => (int) $row['type_id'],
            'type_id_1' => (int) $row['type_id_1'],
            'name'      => (string) $row['name'],
            'en'        => (string) $row['en'],
            'status'    => (int) $row['status'],
            'sort'      => (int) $row['sort'],
            'level'     => (int) $row['level'],
            'is_locked' => (int) $row['is_locked'],
            // ：v10 网址列表显示跳转地址并据此「检测」回链（`view_new/website/index.html:130`）
            'jump_url'    => (string) $row['jump_url'],
            'pic'         => (string) $row['pic'],
            'hits'        => (int) $row['hits'],
            'hits_day'    => (int) $row['hits_day'],
            'hits_week'   => (int) $row['hits_week'],
            'hits_month'  => (int) $row['hits_month'],
            'updated_at'  => $row['updated_at'],
            'recycled_at' => $row['recycled_at'],
        ], $rows);

        return ['items' => $items, 'total' => $total];
    }

    /**
     * 筛选条件构建的唯一实现（阶段 18R「列表筛选参数与批量操作」计划）。
     * 只构建 WHERE 条件；排序是列表独有的展示关注点，不在这里处理。
     */
    /**
     * @param bool $batchScope     批量口径：分类只按 `type_id` 精确匹配（v10 `Website::batch()`），列表页仍含子分类
     * @param bool $ignoreRecycle 彻底删除命中全部行（v10 `delData()` `_recycle=all`）
     */
    private function applyFilter(BaseQuery $query, WebsiteListFilter $filter, bool $batchScope = false, bool $ignoreRecycle = false): void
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
        if ($filter->locked !== null) {
            $query->where('is_locked', $filter->locked);
        }
        if ($filter->auditStatus !== null) {
            $query->where('status', $filter->auditStatus);
        }
        if ($filter->pic !== null) {
            if ($filter->pic === 'empty') {
                $query->where('pic', '');
            } elseif ($filter->pic === 'sync_failed') {
                $table = $query->getTable();
                $query->whereRaw(
                    "EXISTS (SELECT 1 FROM `image_sync_failure` WHERE `image_sync_failure`.mid = ? AND `image_sync_failure`.rid = `{$table}`.id AND `image_sync_failure`.field = 'pic')",
                    [AnnexMid::Website->value],
                );
            } else {
                $query->whereRaw("(pic LIKE 'http://%' OR pic LIKE 'https://%')");
                $publicUrl = $this->diskImageCleaner->ownDiskPublicUrlPrefix();
                if ($publicUrl !== '') {
                    $query->whereRaw('pic NOT LIKE ?', [self::escapeLike($publicUrl) . '%']);
                }
            }
        }
        if ($filter->wd !== null) {
            // （v10 `mac_search_wd_like`）：关键词按繁简变体各匹配一遍。
            [$wdSql, $wdBinds] = ChineseVariants::likeCondition(['name', 'sub'], $filter->wd);
            $query->whereRaw($wdSql, $wdBinds);
        }
    }

    /**
     * `LIKE` 通配符转义（`\`/`%`/`_`），配合 MySQL 默认转义字符 `\`（不需要
     * 显式 `ESCAPE` 子句），同 `ArtService::escapeLike()`。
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
        return $this->recycleBinService->recycle('website', $ids, 'website');
    }

    /**
     * @param array<int, int> $ids
     */
    public function restore(array $ids): int
    {
        return $this->recycleBinService->restore('website', $ids, 'website');
    }

    /**
     * 物理删除：只允许回收站内的网址，`ids` 中存在未回收的行即 422
     * `website_not_in_recycle`（整批拒绝）；不存在的 id 忽略。清连带数据：
     * `website_i18n`、`content_tag`/`content_class`（`mid=11`）。
     *
     * @param array<int, int> $ids
     */
    public function delete(array $ids): int
    {
        $rows = DeadlockRetry::run(function () use ($ids): array {
            return Db::transaction(fn (): array => $this->purgeLockedRows($ids, true));
        });

        $this->afterPurge($rows);

        return count($rows);
    }

    /**
     * 锁行并物理删除，必须在调用方的事务内调用。`$requireRecycled` 为真时，
     * 存在未回收的行即 422 `website_not_in_recycle`（整批拒绝）。
     *
     * @param array<int, int> $ids
     *
     * @return array<int, array<string, mixed>> 被删除的行（供提交后的缓存/磁盘清理）
     */
    private function purgeLockedRows(array $ids, bool $requireRecycled): array
    {
        /** @var array<int, array<string, mixed>> $rows */
        $rows = Db::name('website')->whereIn('id', $ids)->order('id', 'asc')->lock(true)->select()->toArray();

        if ($requireRecycled) {
            foreach ($rows as $row) {
                if ($row['recycled_at'] === null) {
                    throw new ApiException(ErrorCode::WebsiteNotInRecycle);
                }
            }
        }

        foreach ($rows as $row) {
            $websiteId = (int) $row['id'];
            $this->deleteRelatedRows($websiteId);
            Db::name('website')->where('id', $websiteId)->delete();
        }

        return $rows;
    }

    /**
     * 物理删除提交后的收尾：缓存域、Meili、页面缓存、自有磁盘图片。
     *
     * @param array<int, array<string, mixed>> $rows
     */
    private function afterPurge(array $rows): void
    {
        if ($rows !== []) {
            $this->cacheKey->bumpDomain('website');
            $this->meiliSyncService->syncMany(MeiliMid::WEBSITE, array_map(static fn (array $row): int => (int) $row['id'], $rows));
            $this->pageCacheInvalidator->invalidateContentMany('website', array_map(
                static fn (array $row): array => ['id' => (int) $row['id'], 'category_id' => (int) $row['type_id']],
                $rows,
            ));
        }

        foreach ($rows as $row) {
            $screenshots = $row['pic_screenshot'] === null ? [] : (array) json_decode((string) $row['pic_screenshot'], true);
            $this->diskImageCleaner->deleteOwnDiskImages([
                (string) $row['pic'], (string) $row['logo'], ...array_map('strval', $screenshots),
            ]);
        }
    }

    private function deleteRelatedRows(int $websiteId): void
    {
        Db::name('website_i18n')->where('website_id', $websiteId)->delete();
        Db::name('content_tag')->where('mid', self::MID)->where('rid', $websiteId)->delete();
        Db::name('content_class')->where('mid', self::MID)->where('rid', $websiteId)->delete();
    }

    // ==================================================================
    // 阶段 4B「专题与网址导航后台」计划：POST /admin/websites/batch。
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
        $result    = $this->runBatchOnIds($targetIds, $ops);
        $matched   = count($targetIds);

        return [
            'matched'     => $matched,
            'updated'     => $result['updated'],
            'skipped'     => $matched - $result['updated'],
            'skipped_ids' => $result['skippedIds'],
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
            throw new ApiException(ErrorCode::ValidationFailed);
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
            throw new ApiException(ErrorCode::ValidationFailed);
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
            $result = $this->runBatchOnIds($ids, $ops);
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
        /** @var WebsiteListFilter $filter */
        $filter = $ops['filter'];
        $query  = Db::name('website');
        $this->applyFilter($query, $filter, true, (bool) $ops['delete']);

        return $query;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array{ids: ?array<int, int>, filter: ?WebsiteListFilter, columns: ?array<string, mixed>, delete: bool}
     */
    private function parseBatchRequest(array $data): array
    {
        $this->assertNoUnknownKeys($data, self::ALLOWED_BATCH_KEYS);

        $hasIds    = array_key_exists('ids', $data);
        $hasFilter = array_key_exists('filter', $data);
        if ($hasIds === $hasFilter) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $hasSet   = array_key_exists('set', $data);
        $doDelete = array_key_exists('delete', $data);
        // v10 `batch()`：一个动作都没勾即 `param_err`；删除与改字段互斥（v10 删除分支直接结束）。
        if ($hasSet === $doDelete) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if ($doDelete && ($data['delete'] !== true || !$hasFilter)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $parsed = ['ids' => null, 'filter' => null, 'columns' => $hasSet ? $this->normalizeBatchSet($data['set']) : null, 'delete' => $doDelete];
        if ($hasFilter) {
            if (!is_array($data['filter']) || ($data['filter'] !== [] && array_is_list($data['filter']))) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $parsed['filter'] = WebsiteListFilter::fromArray($data['filter']);
        } else {
            $parsed['ids'] = $this->normalizeBatchIds($data['ids']);
        }

        return $parsed;
    }

    /**
     * @param array<int, int>      $targetIds
     * @param array<string, mixed> $ops
     *
     * @return array{updated: int, skippedIds: array<int, int>}
     */
    private function runBatchOnIds(array $targetIds, array $ops): array
    {
        /** @var ?array<string, mixed> $columns */
        $columns     = $ops['columns'];
        $chunkResult = $this->batchChunkRunner->run(
            $targetIds,
            self::BATCH_CHUNK_SIZE,
            fn (array $chunkIds): array => $columns === null
                ? $this->deleteBatchChunk($chunkIds)
                : $this->processBatchChunk($chunkIds, $columns),
        );

        if ($ops['delete']) {
            $this->afterPurge($chunkResult['deletedRows']);
        } elseif ($chunkResult['updated'] > 0) {
            $this->cacheKey->bumpDomain('website');
            $this->meiliSyncService->syncMany(MeiliMid::WEBSITE, $targetIds);
        }

        return ['updated' => $chunkResult['updated'], 'skippedIds' => $chunkResult['skippedIds']];
    }

    /**
     * 自动删除重名网址：在**未回收**的网址里按名称分组，
     * 每个重名组只留 id 最小（`min`）或最大（`max`）的一条，其余物理删除（连带 i18n、标签/扩展分类、自有磁盘图片，与批量物理删除同一条路径）。
     *
     * 偏离 v10（类别 3，v10 明显 bug）：v10 的 `retain=max` 只删掉每组 id 最小的那一条（SQL 是 `id in (min ids)`），三个同名只会少一个、
     * 并不「保留最大」；v11 按按钮文案「自动删除并保留最大」的本意做对。另：v10 删除前读的是 `repeat` 列表第 1 页时建的临时表（可能已过期），
     * v11 每次现算；v10 没有回收站概念，v11 只处理未回收的行（与 `repeat=1` 列表的判定一致）。
     *
     * @return array{deleted: int, groups: int}
     */
    public function deleteRepeats(string $retain): array
    {
        if (!in_array($retain, ['min', 'max'], true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $aggregate = $retain === 'max' ? 'MAX' : 'MIN';

        $table = Db::name('website')->getTable();
        /** @var array<int, array{keep_id: int|string}> $groups */
        $groups = $this->rawConnection()->query("SELECT {$aggregate}(id) AS keep_id FROM `{$table}` WHERE recycled_at IS NULL GROUP BY name HAVING COUNT(*) > 1");
        if ($groups === []) {
            return ['deleted' => 0, 'groups' => 0];
        }

        $query = Db::name('website');
        $query->whereNull('recycled_at')
            ->whereRaw("name IN (SELECT name FROM `{$table}` WHERE recycled_at IS NULL GROUP BY name HAVING COUNT(*) > 1)")
            ->whereRaw("id NOT IN (SELECT keep_id FROM (SELECT {$aggregate}(id) AS keep_id FROM `{$table}` WHERE recycled_at IS NULL GROUP BY name HAVING COUNT(*) > 1) AS keep_ids)");
        $targetIds = array_map('intval', $query->order('id', 'asc')->column('id'));

        $result = $this->batchChunkRunner->run(
            $targetIds,
            self::BATCH_CHUNK_SIZE,
            fn (array $chunkIds): array => $this->deleteBatchChunk($chunkIds),
        );
        $this->afterPurge($result['deletedRows']);

        return ['deleted' => $result['updated'], 'groups' => count($groups)];
    }

    private function rawConnection(): \think\db\PDOConnection
    {
        /** @var \think\db\PDOConnection $connection */
        $connection = Db::connect();

        return $connection;
    }

    /**
     * @param array<int, int> $chunkIds
     *
     * @return array{updated: int, skipped: array<int, int>, deletedRows: array<int, array<string, mixed>>}
     */
    private function deleteBatchChunk(array $chunkIds): array
    {
        /** @var array<int, array<string, mixed>> $rows */
        $rows = DeadlockRetry::run(function () use ($chunkIds): array {
            return Db::transaction(fn (): array => $this->purgeLockedRows($chunkIds, false));
        });

        $deletedIds = array_map(static fn (array $row): int => (int) $row['id'], $rows);

        return ['updated' => count($rows), 'skipped' => array_values(array_diff($chunkIds, $deletedIds)), 'deletedRows' => $rows];
    }

    /**
     * @param array<int, int>      $chunkIds
     * @param array<string, mixed> $columns
     *
     * @return array{updated: int, skipped: array<int, int>, deletedRows: array<int, array<string, mixed>>}
     */
    private function processBatchChunk(array $chunkIds, array $columns): array
    {
        /** @var array{updated: int, skipped: array<int, int>, deletedRows: array<int, array<string, mixed>>} $result */
        $result = DeadlockRetry::run(function () use ($chunkIds, $columns): array {
            return Db::transaction(function () use ($chunkIds, $columns): array {
                $plain = $columns;
                $hits  = $plain['hits_random'] ?? null;
                unset($plain['hits_random']);

                if ($plain !== []) {
                    Db::name('website')->whereIn('id', $chunkIds)->update($plain);
                }
                if (is_array($hits)) {
                    Db::name('website')->whereIn('id', $chunkIds)->update([
                        'hits' => Db::raw('FLOOR(' . $hits['min'] . ' + RAND() * (' . ($hits['max'] - $hits['min'] + 1) . '))'),
                    ]);
                }

                return ['updated' => count($chunkIds), 'skipped' => [], 'deletedRows' => []];
            });
        });

        return $result;
    }

    /**
     * 批量项：`status`/`is_locked`/`level`/`type_id` 与 v10 随机 `hits_random`
     * 。`hits_random` 在返回值里
     * 以数组形式带出，由 `processBatchChunk()` 拆成 `RAND()` 更新。
     *
     * @return array<string, mixed>
     */
    private function normalizeBatchSet(mixed $raw): array
    {
        if (!is_array($raw) || array_is_list($raw)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $allowedKeys = ['level', 'is_locked', 'status', 'type_id', 'hits_random'];
        foreach (array_keys($raw) as $key) {
            if (!in_array($key, $allowedKeys, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        $columns = [];

        if (array_key_exists('level', $raw)) {
            $columns['level'] = $this->uintInRange($raw['level'], 0, 9);
        }
        if (array_key_exists('is_locked', $raw)) {
            $columns['is_locked'] = $this->uintInRange($raw['is_locked'], 0, 1);
        }
        if (array_key_exists('status', $raw)) {
            $columns['status'] = $this->uintInRange($raw['status'], 0, 1);
        }
        if (array_key_exists('type_id', $raw)) {
            if (!$this->strictPosInt($raw['type_id'])) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $typeId = (int) $raw['type_id'];
            $type   = Db::name('type')->where('id', $typeId)->find();
            if ($type === null || (int) $type['mid'] !== self::MID) {
                throw new ApiException(ErrorCode::WebsiteTypeInvalid);
            }
            $columns['type_id']   = $typeId;
            $columns['type_id_1'] = (int) $type['pid'];
        }
        if (array_key_exists('hits_random', $raw)) {
            $hr = $raw['hits_random'];
            if (!is_array($hr) || array_is_list($hr) || !array_key_exists('min', $hr) || !array_key_exists('max', $hr) || count($hr) !== 2) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $min = $this->uintInRange($hr['min'], 0, 4294967295);
            $max = $this->uintInRange($hr['max'], 0, 4294967295);
            if ($min > $max) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $columns['hits_random'] = ['min' => $min, 'max' => $max];
        }

        return $columns;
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

        return $ids;
    }
}
