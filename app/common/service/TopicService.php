<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\content\BatchChunkRunner;
use app\common\service\content\ContentI18nRepository;
use app\common\service\content\ContentTaxonomyReader;
use app\common\service\content\DiskImageCleaner;
use app\common\service\content\RecycleBinService;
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
 * 专题（阶段 4B「专题与网址导航后台」计划任务 4B-1）：保存（含 i18n/tag/
 * 关联内容）、详情、列表、回收站、物理删除、批量。骨架照抄 `ActorService`
 * （阶段 4A），与其差异点（均按计划做法核实过）：
 *
 * - **无分类**（v10 专题没有 `type_id`），`type_id`/`classes` 不在允许键
 *   集合内，传入即 422（未知键）。
 * - `topic` 34 列里没有 `is_locked` 列（`website`/`actor`/`role` 才有），
 *   批量操作不提供该项。
 * - `mid_scope` 是 v10 `topic_type`「分类」自由文本（多个用逗号分隔，如 `动作,喜剧`；`{maccms:topic class}` 按它
 *   模糊匹配）， 起不再兼任「关联模块 1/2」：字符串原样存（≤255 字），整数按十进制串存，其它类型 422。
 * - `extend` 是 JSON 对象，键集合固定为 v10 `topic_extend` 的 8 个筛选键
 *   （`type`/`area`/`lang`/`year`/`star`/`director`/`state`/`version`，
 *   核自 `application/common/model/Topic.php:316` 的默认值字面量），值统一
 *   为字符串；与 `tags` 同一口径的全量替换语义——未提交时按空对象
 *   处理（8 个键全部落空字符串）。
 * - **关联内容写 `content_relation`**（`src_mid=self::MID`）：`dst_mid` 只
 *   允许 `1`（影片）/`2`（文章），`dst_id` 必须命中对应表的真实行，否则
 *   422；同一 `(dst_mid, dst_id)` 出现多次时静默去重（保留首次出现的位置），
 *   与 `TagService::resolveIds()` 对重复标签的处理同一口径；与 `tags`
 *   同样是全量替换语义——保存时先删本专题名下的全部关联行、再按
 *   入参顺序重新插入（`sort` 从 0 起），同一个写事务内完成。
 * - `topic`/`topic_i18n.content` 建表时未声明 `limit`，是 `TEXT`
 *   （65535 字节），不是 `MEDIUMTEXT`——同 `actor`/`role`，不是 `art`/
 *   `vod`/`manga`/`website` 那种 `MEDIUMTEXT`。
 * - `topic.status` 语义是「0=隐藏 1=显示」（不是 actor 的「0=待审 1=已审」），
 *   建表默认值也是 `1`——新建未提交 `status` 时落库默认改成 `1`（沿用列的
 *   真实默认值），不是 `ActorService` 硬编码的 `0`。
 * - `topic` 表落地时同样缺 `recycled_at`，随新迁移
 *   `20260912000002_add_recycled_at_to_topic_website.php` 一并补齐。
 */
final class TopicService
{
    use ConcernsStrictIntegers;

    /** `mid=3`：专题模块（`content_tag`/`content_relation` 共用）。 */
    private const MID = 3;

    /** `topic_i18n` 的可译字段白名单（阶段 4B-0，比主表少 `mid_scope`/`extend`； 加 `type`：v10 `topic_type` 的译文，原文是 `mid_scope`）。 */
    private const I18N_FIELDS = ['name', 'sub', 'blurb', 'seo_key', 'seo_des', 'seo_title', 'content', 'remarks', 'tag', 'type'];

    /** ：`topic_i18n.remarks` 是 varchar(255)，不是通用的 100。 */
    private const I18N_MAX_LENGTH_OVERRIDES = ['remarks' => 255];

    /** `topic`/`topic_i18n.content` 是 `TEXT`（65535 字节），不是 MEDIUMTEXT。 */
    private const CONTENT_MAX_BYTES = 65535;

    /**
     * v10 `mac_topic.topic_extend` 序列化结构固定的 8 个筛选键，核自
     * `application/common/model/Topic.php:316` 缺省值字面量
     * `{"type":"","area":"","lang":"","year":"","star":"","director":"","state":"","version":""}`。
     */
    private const EXTEND_FIELDS = ['type', 'area', 'lang', 'year', 'star', 'director', 'state', 'version'];

    private const ALLOWED_DST_MID = [1, 2];

    private const MAX_RELATIONS = 500;

    private const ALLOWED_TOP_LEVEL_KEYS = [
        'name', 'en', 'sub', 'letter', 'color', 'tpl', 'mid_scope',
        'pic', 'pic_thumb', 'pic_slide', 'seo_key', 'seo_des', 'seo_title',
        'blurb', 'remarks', 'level', 'sort', 'content', 'extend', 'made_at',
        'status', 'tags', 'relations', 'i18n',
        'up', 'down', 'score', 'score_all', 'score_num', 'hits', 'hits_day', 'hits_week', 'hits_month',
    ];

    /** 单行文本字段：键 => 列宽。全部经 trim + `FormatCharGuard`。 */
    private const STRING_FIELDS = [
        'sub'       => 255, 'color' => 6, 'tpl' => 30,
        'pic_thumb' => 1024, 'pic_slide' => 1024,
        'seo_key'   => 255, 'seo_des' => 255, 'seo_title' => 255,
        'blurb'     => 255, 'remarks' => 100,
    ];

    /** 非负整数字段：键 => 上限（下限恒为 0）。`sort` 是 `smallint unsigned`。 */
    private const UINT_FIELDS = ['level' => 9, 'sort' => 65535];

    /**
     * 计数字段：键 => 列宽上限。只在请求带了该键时写入——不带时不回写读到的旧值，
     * 免得覆盖保存期间并发累加的点击数。`hits*` 是 int unsigned，其余 mediumint unsigned。
     */
    private const COUNTER_FIELDS = [
        'hits' => 4294967295, 'hits_day' => 4294967295, 'hits_week' => 4294967295, 'hits_month' => 4294967295,
        'up'   => 16777215, 'down' => 16777215, 'score_all' => 16777215, 'score_num' => 16777215,
    ];

    private const MAX_TAGS = 50;

    private const ALLOWED_BATCH_KEYS = ['ids', 'set'];
    private const BATCH_CHUNK_SIZE   = 1000;

    public function __construct(
        private readonly TagService $tagService,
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
        // ：v10「更新时间」勾选，取出后再做未知键校验。
        $uptime = ContentUptime::pull($data);
        $this->assertNoUnknownKeys($data, self::ALLOWED_TOP_LEVEL_KEYS);

        $tagNames = array_key_exists('tags', $data) ? $this->normalizeNameList($data['tags'], self::MAX_TAGS) : [];
        $tagIds   = $this->tagService->resolveIds($tagNames);

        // 存在性校验（读操作）不需要跟写事务绑在一起，与 `ActorService::save()`
        // 先解析 tag/class id 再进事务同一个理由。
        $relations = array_key_exists('relations', $data) ? $this->normalizeRelations($data['relations']) : [];

        $topicId = DeadlockRetry::run(function () use ($id, $data, $tagIds, $relations, $uptime): int {
            return Db::transaction(function () use ($id, $data, $tagIds, $relations, $uptime): int {
                return $this->persist($id, $data, $tagIds, $relations, $uptime);
            });
        });

        $this->cacheKey->bumpDomain('topic');
        $this->meiliSyncService->syncOne(MeiliMid::TOPIC, $topicId);

        $this->pageCacheInvalidator->invalidateContent('topic', $topicId, null);

        return $this->detail($topicId);
    }

    /**
     * @param array<string, mixed>                          $data
     * @param array<int, int>                                $tagIds
     * @param array<int, array{dst_mid: int, dst_id: int}>   $relations
     */
    private function persist(?int $id, array $data, array $tagIds, array $relations, bool $uptime = true): int
    {
        $isNew = $id === null;
        $now   = date('Y-m-d H:i:s');

        $existing = null;
        if (!$isNew) {
            $existing = Db::name('topic')->where('id', $id)->lock(true)->find();
            if ($existing === null || $existing['recycled_at'] !== null) {
                throw new ApiException(ErrorCode::NotFound);
            }
        }

        $attributes = [];

        foreach (self::STRING_FIELDS as $key => $maxLength) {
            $attributes[$key] = $this->mergeGuardedString($data, $existing, $key, $maxLength);
        }

        $attributes['pic'] = $this->mergeGuardedString($data, $existing, 'pic', 1024);
        if (array_key_exists('pic', $data) && $attributes['pic'] !== '' && !UrlSchemeGuard::isAllowedScheme($attributes['pic'], UrlSchemeGuard::IMAGE_URL_SCHEMES)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        foreach (self::UINT_FIELDS as $key => $max) {
            $attributes[$key] = $this->mergeUint($data, $existing, $key, $max);
        }

        $name = $this->mergeGuardedString($data, $existing, 'name', 255);
        if (trim($name) === '') {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $attributes['name'] = $name;

        $attributes['en']        = $this->resolveEn($data, $existing, $name);
        $attributes['letter']    = $this->resolveLetter($data, $existing, $attributes['en']);
        $attributes['mid_scope'] = $this->resolveMidScope($data, $existing);
        $attributes['content']   = $this->mergeContent($data, $existing);
        $attributes['extend']    = $this->resolveExtend($data);
        $attributes['made_at']   = $this->mergeNullableDatetime($data, $existing, 'made_at');
        // ：照 v10 `Topic.php:405-407`，简介为空时取正文去标签后的前 100 字。
        if (trim($attributes['blurb']) === '') {
            $attributes['blurb'] = mb_substr(trim(strip_tags($attributes['content'])), 0, 100);
        }

        foreach (self::COUNTER_FIELDS as $key => $max) {
            if (array_key_exists($key, $data)) {
                $attributes[$key] = $this->mergeUint($data, $existing, $key, $max);
            }
        }
        if (array_key_exists('score', $data)) {
            $score = $data['score'];
            if ((!is_int($score) && !is_float($score)) || $score < 0 || $score > 10) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $attributes['score'] = round((float) $score, 1);
        }

        if (array_key_exists('status', $data)) {
            if (!$this->strictUint($data['status']) || (int) $data['status'] > 1) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $attributes['status'] = (int) $data['status'];
        } else {
            // `topic.status` 建表默认值是 1（「0=隐藏 1=显示」），不是
            // `ActorService` 那种「0=待审」语义下硬编码的 0。
            $attributes['status'] = $existing === null ? 1 : (int) ($existing['status'] ?? 1);
        }

        $i18n = array_key_exists('i18n', $data) ? $this->i18nRepository->normalize($data['i18n'], self::I18N_FIELDS, self::CONTENT_MAX_BYTES, self::I18N_MAX_LENGTH_OVERRIDES) : [];

        if ($isNew) {
            $attributes['created_at'] = $now;
            $attributes['updated_at'] = $now;
            $topicId                  = (int) Db::name('topic')->insertGetId($attributes);
        } else {
            if ($uptime) {
                $attributes['updated_at'] = $now;
            }
            Db::name('topic')->where('id', $id)->update($attributes);
            $topicId = (int) $id;
        }

        $this->tagService->attachIds(self::MID, $topicId, $tagIds);
        $this->i18nRepository->write('topic_i18n', 'topic_id', $topicId, $i18n, $now, self::I18N_FIELDS);
        $this->writeRelations($topicId, $relations);

        return $topicId;
    }

    /**
     * @param array<int, array{dst_mid: int, dst_id: int}> $relations
     */
    private function writeRelations(int $topicId, array $relations): void
    {
        Db::name('content_relation')->where('src_mid', self::MID)->where('src_id', $topicId)->delete();

        foreach ($relations as $sort => $relation) {
            Db::name('content_relation')->insert([
                'src_mid'  => self::MID,
                'src_id'   => $topicId,
                'dst_mid'  => $relation['dst_mid'],
                'dst_id'   => $relation['dst_id'],
                'dst_name' => '',
                'sort'     => $sort,
            ]);
        }
    }

    /**
     * `relations` 全量替换语义：入参数组顺序即 `sort`（0 起），单专题上限
     * 500 条；`dst_mid` 只允许 1（影片）/2（文章），`dst_id` 必须命中对应
     * 表的真实行，否则 422。同一 `(dst_mid, dst_id)` 重复出现时静默去重
     * （保留首次出现的位置），不额外报错——与 `tags` 对重复名称的处理同一
     * 口径。
     *
     * @return array<int, array{dst_mid: int, dst_id: int}>
     */
    private function normalizeRelations(mixed $raw): array
    {
        if (!is_array($raw) || !array_is_list($raw)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if (count($raw) > self::MAX_RELATIONS) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $seen   = [];
        $result = [];

        foreach ($raw as $item) {
            if (!is_array($item) || array_is_list($item)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            foreach (array_keys($item) as $key) {
                if (!in_array($key, ['dst_mid', 'dst_id'], true)) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }
            }
            if (!array_key_exists('dst_mid', $item) || !array_key_exists('dst_id', $item)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }

            if (!is_int($item['dst_mid']) || !in_array($item['dst_mid'], self::ALLOWED_DST_MID, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $dstMid = $item['dst_mid'];

            if (!$this->strictPosInt($item['dst_id'])) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $dstId = (int) $item['dst_id'];

            $table = $dstMid === 1 ? 'vod' : 'art';
            if (Db::name($table)->where('id', $dstId)->find() === null) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }

            $key = $dstMid . ':' . $dstId;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $result[]   = ['dst_mid' => $dstMid, 'dst_id' => $dstId];
        }

        return $result;
    }

    /**
     * `mid_scope`（v10 `topic_type`「分类」自由文本，）：未提交保留原值；字符串原样存，最长 255 字（列宽）；
     * 整数按十进制串存（v11 早期客户端提交过 `1`/`2`）；其它类型 422。
     *
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $existing
     */
    private function resolveMidScope(array $data, ?array $existing): string
    {
        if (!array_key_exists('mid_scope', $data)) {
            return $existing !== null ? (string) $existing['mid_scope'] : '';
        }

        $value = $data['mid_scope'];
        if (is_int($value)) {
            $value = (string) $value;
        }
        if (!is_string($value) || mb_strlen($value, 'UTF-8') > 255) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $value;
    }

    /**
     * `extend` 全量替换语义：未提交按空对象处理（8 个键全部落空字符串）；
     * 提交时必须是对象（不能是列表），只能含 8 个固定键，值必须是字符串，
     * 缺省的键落空字符串。
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, string>
     */
    private function resolveExtend(array $data): array
    {
        $defaults = array_fill_keys(self::EXTEND_FIELDS, '');

        if (!array_key_exists('extend', $data)) {
            return $defaults;
        }

        $raw = $data['extend'];
        if (!is_array($raw)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        // JSON `{}` 与 `[]` 解码成 PHP 后都是空数组，无法区分——空对象按
        // 「全部落默认值」处理，不当作非法列表拒绝。
        if ($raw !== [] && array_is_list($raw)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        foreach (array_keys($raw) as $key) {
            if (!in_array($key, self::EXTEND_FIELDS, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        $result = $defaults;
        foreach (self::EXTEND_FIELDS as $field) {
            if (array_key_exists($field, $raw)) {
                $result[$field] = $this->assertGuardedString($raw[$field], 255);
            }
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

        // ：正文图片 `<upload.protocol>:` 存为 `mac:`（v10 各模型 saveData()）
        return ContentProtocol::imgSrcToMac(HtmlSanitizer::purify($value), ImageProtocol::fromConfig($this->configService));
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
        $row = Db::name('topic')->where('id', $id)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        $tags     = $this->taxonomyReader->tagNames(self::MID, $id);
        $i18nRows = Db::name('topic_i18n')->where('topic_id', $id)->select()->toArray();

        $relationRows = Db::name('content_relation')
            ->where('src_mid', self::MID)->where('src_id', $id)
            ->order('sort', 'asc')
            ->field(['dst_mid', 'dst_id'])
            ->select()->toArray();

        return [
            'id'          => (int) $row['id'],
            'name'        => (string) $row['name'],
            'en'          => (string) $row['en'],
            'sub'         => (string) $row['sub'],
            'status'      => (int) $row['status'],
            'sort'        => (int) $row['sort'],
            'letter'      => (string) $row['letter'],
            'color'       => (string) $row['color'],
            'tpl'         => (string) $row['tpl'],
            'mid_scope'   => (string) $row['mid_scope'],
            'pic'         => (string) $row['pic'],
            'pic_thumb'   => (string) $row['pic_thumb'],
            'pic_slide'   => (string) $row['pic_slide'],
            'seo_key'     => (string) $row['seo_key'],
            'seo_des'     => (string) $row['seo_des'],
            'seo_title'   => (string) $row['seo_title'],
            'blurb'       => (string) $row['blurb'],
            'remarks'     => (string) $row['remarks'],
            'level'       => (int) $row['level'],
            'up'          => (int) $row['up'],
            'down'        => (int) $row['down'],
            'score'       => (float) $row['score'],
            'score_all'   => (int) $row['score_all'],
            'score_num'   => (int) $row['score_num'],
            'hits'        => (int) $row['hits'],
            'hits_day'    => (int) $row['hits_day'],
            'hits_week'   => (int) $row['hits_week'],
            'hits_month'  => (int) $row['hits_month'],
            'content'     => (string) $row['content'],
            'extend'      => $row['extend'] === null ? array_fill_keys(self::EXTEND_FIELDS, '') : (array) json_decode((string) $row['extend'], true),
            'hits_at'     => $row['hits_at'],
            'made_at'     => $row['made_at'],
            'created_at'  => $row['created_at'],
            'updated_at'  => $row['updated_at'],
            'recycled_at' => $row['recycled_at'],
            'tags'        => $tags,
            'relations'   => array_map(static fn (array $r): array => [
                'dst_mid' => (int) $r['dst_mid'],
                'dst_id'  => (int) $r['dst_id'],
            ], $relationRows),
            'i18n' => $this->i18nRepository->format($i18nRows, self::I18N_FIELDS),
        ];
    }

    /**
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function list(TopicListFilter $filter, int $page, int $perPage): array
    {
        $query = Db::name('topic');
        $this->applyFilter($query, $filter);

        $total = (clone $query)->count();

        $rows = $query->order('updated_at', 'desc')->order('id', 'desc')
            ->field(['id', 'name', 'en', 'status', 'sort', 'level', 'pic', 'hits', 'hits_day', 'hits_week', 'hits_month', 'updated_at', 'recycled_at'])
            ->page($page, $perPage)->select()->toArray();

        $items = array_map(static fn (array $row): array => [
            'id'          => (int) $row['id'],
            'name'        => (string) $row['name'],
            'en'          => (string) $row['en'],
            'status'      => (int) $row['status'],
            'sort'        => (int) $row['sort'],
            'level'       => (int) $row['level'],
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
    private function applyFilter(BaseQuery $query, TopicListFilter $filter): void
    {
        if ($filter->recycle) {
            $query->whereNotNull('recycled_at');
        } else {
            $query->whereNull('recycled_at');
        }

        if ($filter->status !== null) {
            $query->where('status', $filter->status);
        }
        if ($filter->wd !== null) {
            // （v10 `mac_search_wd_like`）：关键词按繁简变体各匹配一遍。
            [$wdSql, $wdBinds] = ChineseVariants::likeCondition(['name', 'sub', 'en'], $filter->wd);
            $query->whereRaw($wdSql, $wdBinds);
        }
    }

    /**
     * @param array<int, int> $ids
     */
    public function recycle(array $ids): int
    {
        return $this->recycleBinService->recycle('topic', $ids, 'topic');
    }

    /**
     * @param array<int, int> $ids
     */
    public function restore(array $ids): int
    {
        return $this->recycleBinService->restore('topic', $ids, 'topic');
    }

    /**
     * 物理删除：只允许回收站内的专题，`ids` 中存在未回收的行即 422
     * `topic_not_in_recycle`（整批拒绝）；不存在的 id 忽略。清连带数据：
     * `topic_i18n`、`content_tag`（`mid=3`）、`content_relation` 两个方向
     * （`src_mid=3 AND src_id=` 本条，以及 `dst_mid=3 AND dst_id=` 本条）。
     *
     * @param array<int, int> $ids
     */
    public function delete(array $ids): int
    {
        $rows = DeadlockRetry::run(function () use ($ids): array {
            return Db::transaction(function () use ($ids): array {
                /** @var array<int, array<string, mixed>> $rows */
                $rows = Db::name('topic')->whereIn('id', $ids)->lock(true)->select()->toArray();

                foreach ($rows as $row) {
                    if ($row['recycled_at'] === null) {
                        throw new ApiException(ErrorCode::TopicNotInRecycle);
                    }
                }

                foreach ($rows as $row) {
                    $topicId = (int) $row['id'];
                    $this->deleteRelatedRows($topicId);
                    Db::name('topic')->where('id', $topicId)->delete();
                }

                return $rows;
            });
        });

        if ($rows !== []) {
            $this->cacheKey->bumpDomain('topic');
            $this->meiliSyncService->syncMany(MeiliMid::TOPIC, array_map(static fn (array $row): int => (int) $row['id'], $rows));
            $this->pageCacheInvalidator->invalidateContentMany('topic', array_map(
                static fn (array $row): array => ['id' => (int) $row['id'], 'category_id' => null],
                $rows,
            ));
        }

        foreach ($rows as $row) {
            $this->diskImageCleaner->deleteOwnDiskImages([
                (string) $row['pic'], (string) $row['pic_thumb'], (string) $row['pic_slide'],
            ]);
        }

        return count($rows);
    }

    private function deleteRelatedRows(int $topicId): void
    {
        Db::name('topic_i18n')->where('topic_id', $topicId)->delete();
        Db::name('content_tag')->where('mid', self::MID)->where('rid', $topicId)->delete();
        Db::name('content_relation')->where('src_mid', self::MID)->where('src_id', $topicId)->delete();
        Db::name('content_relation')->where('dst_mid', self::MID)->where('dst_id', $topicId)->delete();
    }

    // ==================================================================
    // 阶段 4B「专题与网址导航后台」计划：POST /admin/topics/batch。
    // ==================================================================

    /**
     * @param array<string, mixed> $data
     *
     * @return array{matched: int, updated: int, skipped: int, skipped_ids: array<int, int>}
     */
    public function batch(array $data): array
    {
        $this->assertNoUnknownKeys($data, self::ALLOWED_BATCH_KEYS);

        if (!array_key_exists('ids', $data)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $targetIds = $this->normalizeBatchIds($data['ids']);

        if (!array_key_exists('set', $data)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $setFields = $this->normalizeBatchSet($data['set']);

        $matched = count($targetIds);

        $chunkResult = $this->batchChunkRunner->run(
            $targetIds,
            self::BATCH_CHUNK_SIZE,
            fn (array $chunkIds): array => $this->processBatchChunk($chunkIds, $setFields),
        );

        if ($chunkResult['updated'] > 0) {
            $this->cacheKey->bumpDomain('topic');
            $this->meiliSyncService->syncMany(MeiliMid::TOPIC, $targetIds);
        }

        return [
            'matched'     => $matched,
            'updated'     => $chunkResult['updated'],
            'skipped'     => $matched - $chunkResult['updated'],
            'skipped_ids' => $chunkResult['skippedIds'],
        ];
    }

    /**
     * @param array<int, int>                                                            $chunkIds
     * @param array{columns: array<string, mixed>, hitsRandom: ?array{min: int, max: int}} $setFields
     *
     * @return array{updated: int, skipped: array<int, int>, deletedRows: array<int, array<string, mixed>>}
     */
    private function processBatchChunk(array $chunkIds, array $setFields): array
    {
        /** @var array{updated: int, skipped: array<int, int>, deletedRows: array<int, array<string, mixed>>} $result */
        $result = DeadlockRetry::run(function () use ($chunkIds, $setFields): array {
            return Db::transaction(function () use ($chunkIds, $setFields): array {
                if ($setFields['columns'] !== []) {
                    Db::name('topic')->whereIn('id', $chunkIds)->update($setFields['columns']);
                }
                if ($setFields['hitsRandom'] !== null) {
                    $min = $setFields['hitsRandom']['min'];
                    $max = $setFields['hitsRandom']['max'];
                    Db::name('topic')->whereIn('id', $chunkIds)->update([
                        'hits' => Db::raw('FLOOR(' . $min . ' + RAND() * (' . ($max - $min + 1) . '))'),
                    ]);
                }

                return ['updated' => count($chunkIds), 'skipped' => [], 'deletedRows' => []];
            });
        });

        return $result;
    }

    /**
     * @return array{columns: array<string, mixed>, hitsRandom: ?array{min: int, max: int}}
     */
    private function normalizeBatchSet(mixed $raw): array
    {
        if (!is_array($raw) || array_is_list($raw)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $allowedKeys = ['level', 'status', 'hits_random'];
        foreach (array_keys($raw) as $key) {
            if (!in_array($key, $allowedKeys, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        $columns = [];

        if (array_key_exists('level', $raw)) {
            $columns['level'] = $this->uintInRange($raw['level'], 0, 9);
        }
        if (array_key_exists('status', $raw)) {
            $columns['status'] = $this->uintInRange($raw['status'], 0, 1);
        }

        $hitsRandom = null;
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
            $hitsRandom = ['min' => $min, 'max' => $max];
        }

        return ['columns' => $columns, 'hitsRandom' => $hitsRandom];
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
