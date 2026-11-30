<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\content\BatchChunkRunner;
use app\common\service\content\ContentI18nRepository;
use app\common\service\content\DiskImageCleaner;
use app\common\service\content\SequenceNumberAllocator;
use app\common\util\CacheKey;
use app\common\util\DeadlockRetry;
use app\common\util\FormatCharGuard;
use app\common\util\HtmlSanitizer;
use app\common\util\Pinyin;
use app\common\util\RequestKeyName;
use app\common\util\UrlSchemeGuard;
use app\common\validate\ConcernsStrictIntegers;
use think\db\BaseQuery;
use think\facade\Db;

/**
 * 直播频道（阶段 4C「直播后台」计划任务 4C-2）：`live`/`live_url` 表，
 * 骨架照抄 `WebsiteService`（阶段 4B）与 `MangaService` 的线路保号写法
 * （阶段 3B），但按 4C 计划裁剪——与既有模块的差异点：
 *
 * - 外键列是 `cate_id`（不是计划旧文字误写的 `live_category_id`），必填
 *   且必须命中 `live_category` 表（不要求 `status=1`，后台可挂到停用
 *   分类），不存在按未知/无效值统一走 `validation_failed`（4C 计划正文
 *   只写「不存在 422」，没有像 `website_type_invalid` 那样点名专属错误码，
 *   不额外新增）。
 * - **无 `letter` 列**（`live` 表 19 列里没有，计划原文「letter 由 en 首字母
 *   派生」是笔误，已在计划里更正），不派生、不返回。
 * - **i18n 走 `live_i18n` 表**（4C 补丁批次补齐；4C 派单曾错误断言该表
 *   不存在，实际自 `20260910000007` 第 292-302 行起就在，与 `role_i18n`/
 *   `topic_i18n` 同构）：可译字段白名单是 `name`/`sub`/`blurb`/`content`
 *   四个（`status`/`source` 是译文元数据，由 `ContentI18nRepository::write()`
 *   统一写死 `1`/`manual`，不进白名单，做法与 `TopicService`/
 *   `WebsiteService` 一致），复用 `ContentI18nRepository`，不另写一套。
 *   `live_i18n.content` 同样是未声明 limit 的 `text`（65535 字节），与
 *   主表 `CONTENT_MAX_BYTES` 共用同一常量。
 * - **无 tags/classes**（计划未要求，未扩范围）。
 * - **无回收站**（`live` 没有 `recycled_at`），`destroy()` 直接物理删除，
 *   端点走 `DELETE /admin/lives` + body `ids`（与 actor/role/topic/website
 *   四个既有模块一致，4C 计划裁定），同时清空 `live_url`、`live_i18n`。
 * - `urls` 数组对应 `live_url` 表：`{sort?, quality, protocol, url}`，
 *   `protocol` 白名单 `hls`/`flv`/`rtmp`，`url` 协议白名单 `http`/`https`/
 *   `rtmp`（与 `UrlSchemeGuard` 现有的 `PLAY_URL_SCHEMES`/
 *   `GENERIC_URL_SCHEMES` 均不同，就地传入自定义白名单，不改
 *   `UrlSchemeGuard`），单频道上限 50 条；`sort` 保号复用
 *   `SequenceNumberAllocator`（2F/3B 同规则，1-255，不新写一份）。写入
 *   按 `live_id` 先删后插、`insertAll` 分批（同 `MangaService::writeChapters()`
 *   的写法），与主表同一事务。
 */
final class LiveService
{
    use ConcernsStrictIntegers;

    private const ALLOWED_TOP_LEVEL_KEYS = [
        'cate_id', 'name', 'sub', 'en', 'pic', 'status', 'is_locked',
        'sort', 'level', 'blurb', 'content', 'urls', 'i18n',
    ];

    /** `live_i18n` 的可译字段白名单（4C 补丁批次，比主表少 `cate_id`/`en`/`pic`/其余状态位）。 */
    private const I18N_FIELDS = ['name', 'sub', 'blurb', 'content'];

    /** `live`/`live_i18n.content` 都是未声明 limit 的 `text`（65535 字节），同 `actor`/`role`/`topic`。 */
    private const CONTENT_MAX_BYTES = 65535;

    private const NAME_MAX_LENGTH  = 255;
    private const SUB_MAX_LENGTH   = 255;
    private const EN_MAX_LENGTH    = 255;
    private const PIC_MAX_LENGTH   = 1024;
    private const BLURB_MAX_LENGTH = 255;

    /** 非负整数字段：键 => 上限（下限恒为 0）。 */
    private const UINT_FIELDS = ['is_locked' => 1, 'sort' => 65535, 'level' => 9];

    private const MAX_URLS           = 50;
    private const URL_MAX_LENGTH     = 1024;
    private const QUALITY_MAX_LENGTH = 30;
    private const MAX_URL_SORT       = 255;
    private const PROTOCOLS          = ['hls', 'flv', 'rtmp'];
    /** `live_url.url` 协议白名单：与播放线路（`PLAY_URL_SCHEMES`）、通用裸
     *  url（`GENERIC_URL_SCHEMES`）均不同，就地传入，不改 `UrlSchemeGuard`。 */
    private const URL_SCHEMES = ['http', 'https', 'rtmp'];

    private const ALLOWED_BATCH_KEYS = ['ids', 'set'];
    private const BATCH_CHUNK_SIZE   = 1000;

    public function __construct(
        private readonly CacheKey $cacheKey,
        private readonly ContentI18nRepository $i18nRepository,
        private readonly DiskImageCleaner $diskImageCleaner,
        private readonly BatchChunkRunner $batchChunkRunner,
        private readonly PageCacheInvalidator $pageCacheInvalidator,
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
        $this->assertNoUnknownKeys($data, self::ALLOWED_TOP_LEVEL_KEYS);

        // 数组缺省视为清空（全量替换语义，与其余标量字段的 PUT 合并语义不同，
        // 同 `VodService::normalizeSourceList()`/`MangaService::normalizeChapterSources()`
        // 对 `play_sources`/`down_sources`/`chapters` 的口径一致）。
        $urls = array_key_exists('urls', $data) ? $this->normalizeUrls($data['urls']) : [];

        $liveId = DeadlockRetry::run(function () use ($id, $data, $urls): int {
            return Db::transaction(function () use ($id, $data, $urls): int {
                return $this->persist($id, $data, $urls);
            });
        });

        $this->cacheKey->bumpDomain('live');

        $detail = $this->detail($liveId);
        $this->pageCacheInvalidator->invalidateContent('live', $liveId, (int) $detail['cate_id']);

        return $detail;
    }

    /**
     * @param array<string, mixed>                                                    $data
     * @param array<int, array{sort: int, quality: string, protocol: string, url: string}> $urls
     */
    private function persist(?int $id, array $data, array $urls): int
    {
        $isNew = $id === null;
        $now   = date('Y-m-d H:i:s');

        $existing = null;
        if (!$isNew) {
            $existing = Db::name('live')->where('id', $id)->lock(true)->find();
            if ($existing === null) {
                throw new ApiException(ErrorCode::NotFound);
            }
        }

        $attributes = ['cate_id' => $this->resolveCateId($data, $existing, $isNew)];

        $name = $this->mergeGuardedString($data, $existing, 'name', self::NAME_MAX_LENGTH);
        if (trim($name) === '') {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $attributes['name'] = $name;

        $attributes['sub'] = $this->mergeGuardedString($data, $existing, 'sub', self::SUB_MAX_LENGTH);
        $attributes['en']  = $this->resolveEn($data, $existing, $name);

        $attributes['pic'] = $this->mergeGuardedString($data, $existing, 'pic', self::PIC_MAX_LENGTH);
        if (array_key_exists('pic', $data) && $attributes['pic'] !== '' && !UrlSchemeGuard::isAllowedScheme($attributes['pic'], UrlSchemeGuard::IMAGE_URL_SCHEMES)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        foreach (self::UINT_FIELDS as $key => $max) {
            $attributes[$key] = $this->mergeUint($data, $existing, $key, $max);
        }

        $attributes['blurb']   = $this->mergeGuardedString($data, $existing, 'blurb', self::BLURB_MAX_LENGTH);
        $attributes['content'] = $this->mergeContent($data, $existing);

        if (array_key_exists('status', $data)) {
            if (!$this->strictUint($data['status']) || (int) $data['status'] > 1) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $attributes['status'] = (int) $data['status'];
        } else {
            $attributes['status'] = $existing === null ? 1 : (int) ($existing['status'] ?? 1);
        }

        $i18n = array_key_exists('i18n', $data)
            ? $this->i18nRepository->normalize($data['i18n'], self::I18N_FIELDS, self::CONTENT_MAX_BYTES)
            : [];

        if ($isNew) {
            $attributes['created_at'] = $now;
            $attributes['updated_at'] = $now;
            $liveId                   = (int) Db::name('live')->insertGetId($attributes);
        } else {
            $attributes['updated_at'] = $now;
            Db::name('live')->where('id', $id)->update($attributes);
            $liveId = (int) $id;
        }

        $this->writeUrls($liveId, $urls);
        $this->i18nRepository->write('live_i18n', 'live_id', $liveId, $i18n, $now, self::I18N_FIELDS);

        return $liveId;
    }

    /**
     * `cate_id` 必填（新建）；0 = 无分类，
     * 正整数必须命中 `live_category` 表，不要求 `status=1`（后台可挂到停用分类）。
     *
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $existing
     */
    private function resolveCateId(array $data, ?array $existing, bool $isNew): int
    {
        if (array_key_exists('cate_id', $data)) {
            if (!$this->strictUint($data['cate_id'])) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $cateId = (int) $data['cate_id'];
            if ($cateId === 0) {
                return 0;
            }
        } elseif ($isNew) {
            throw new ApiException(ErrorCode::ValidationFailed);
        } else {
            /** @var array<string, mixed> $existing */
            return (int) $existing['cate_id'];
        }

        if (Db::name('live_category')->where('id', $cateId)->find() === null) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $cateId;
    }

    /**
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $existing
     */
    private function resolveEn(array $data, ?array $existing, string $name): string
    {
        $en = $this->mergeGuardedString($data, $existing, 'en', self::EN_MAX_LENGTH);
        if ($en === '') {
            $en = Pinyin::slug($name, self::EN_MAX_LENGTH);
        }

        return $en;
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

        return HtmlSanitizer::purify($value);
    }

    /**
     * `urls` 全量替换语义：每项 `{sort?, quality, protocol, url}`，`sort`
     * 是唯一可选键；单频道上限 50 条；`sort` 保号复用
     * `SequenceNumberAllocator`（1-255，规则同 2F/3B 播放线路/漫画章节）。
     *
     * @return array<int, array{sort: int, quality: string, protocol: string, url: string}>
     */
    private function normalizeUrls(mixed $raw): array
    {
        if (!is_array($raw) || !array_is_list($raw)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if (count($raw) > self::MAX_URLS) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $sortGivenList = [];
        $parsed        = [];

        foreach ($raw as $entry) {
            if (!is_array($entry) || array_is_list($entry)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            foreach (array_keys($entry) as $key) {
                if (!in_array($key, ['sort', 'quality', 'protocol', 'url'], true)) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }
            }
            foreach (['quality', 'protocol', 'url'] as $key) {
                if (!array_key_exists($key, $entry)) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }
            }

            $quality = $this->assertGuardedString($entry['quality'], self::QUALITY_MAX_LENGTH);
            if ($quality === '') {
                throw new ApiException(ErrorCode::ValidationFailed);
            }

            if (!is_string($entry['protocol']) || !in_array($entry['protocol'], self::PROTOCOLS, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $protocol = $entry['protocol'];

            $url = $this->assertGuardedString($entry['url'], self::URL_MAX_LENGTH);
            if ($url === '' || !UrlSchemeGuard::isAllowedScheme($url, self::URL_SCHEMES)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }

            $sortGiven = null;
            if (array_key_exists('sort', $entry)) {
                if (!$this->strictJsonIntInRange($entry['sort'], 1, self::MAX_URL_SORT)) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }
                $sortGiven = (int) $entry['sort'];
            }

            $sortGivenList[] = $sortGiven;
            $parsed[]        = ['quality' => $quality, 'protocol' => $protocol, 'url' => $url];
        }

        $allocatedSorts = SequenceNumberAllocator::allocate($sortGivenList, self::MAX_URL_SORT);

        $urls = [];
        foreach ($allocatedSorts as $i => $sort) {
            $urls[] = [
                'sort'     => $sort,
                'quality'  => $parsed[$i]['quality'],
                'protocol' => $parsed[$i]['protocol'],
                'url'      => $parsed[$i]['url'],
            ];
        }

        return $urls;
    }

    /**
     * `sort` 必须是原生 JSON 整数（不接受数字字符串），与 2F/3B 计划对
     * 播放线路/漫画章节 `sid`/`nid` 的口径一致——请求体是 JSON，类型可辨。
     */
    private function strictJsonIntInRange(mixed $value, int $min, int $max): bool
    {
        return is_int($value) && $value >= $min && $value <= $max;
    }

    /**
     * 按 `live_id` 先删后插、`insertAll` 分批（同
     * `MangaService::writeChapters()` 写法），与主表同一事务。
     *
     * @param array<int, array{sort: int, quality: string, protocol: string, url: string}> $urls
     */
    private function writeUrls(int $liveId, array $urls): void
    {
        Db::name('live_url')->where('live_id', $liveId)->delete();
        if ($urls === []) {
            return;
        }

        $rows = array_map(static fn (array $u): array => [
            'live_id'  => $liveId,
            'sort'     => $u['sort'],
            'quality'  => $u['quality'],
            'protocol' => $u['protocol'],
            'url'      => $u['url'],
        ], $urls);

        foreach (array_chunk($rows, 500) as $chunk) {
            Db::name('live_url')->insertAll($chunk);
        }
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
        $row = Db::name('live')->where('id', $id)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        $urlRows  = Db::name('live_url')->where('live_id', $id)->order('sort', 'asc')->select()->toArray();
        $i18nRows = Db::name('live_i18n')->where('live_id', $id)->select()->toArray();

        return array_merge($this->format($row), [
            'urls' => array_map(static fn (array $u): array => [
                'sort'     => (int) $u['sort'],
                'quality'  => (string) $u['quality'],
                'protocol' => (string) $u['protocol'],
                'url'      => (string) $u['url'],
            ], $urlRows),
            'i18n' => $this->i18nRepository->format($i18nRows, self::I18N_FIELDS),
        ]);
    }

    /**
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function list(LiveListFilter $filter, int $page, int $perPage): array
    {
        $query = Db::name('live');
        $this->applyFilter($query, $filter);
        $total = (clone $query)->count();

        // ：照 v10 `Live::index()` `live_sort desc, live_id desc`。
        $rows = $query->order('sort', 'desc')->order('id', 'desc')
            ->field(['id', 'cate_id', 'name', 'en', 'status', 'sort', 'level', 'is_locked', 'pic', 'hits', 'hits_day', 'hits_week', 'hits_month', 'updated_at'])
            ->page($page, $perPage)->select()->toArray();

        return ['items' => array_map($this->formatListItem(...), $rows), 'total' => $total];
    }

    /**
     * 筛选条件构建的唯一实现（阶段 18R「列表筛选参数与批量操作」计划）。
     * 只构建 WHERE 条件；排序是列表独有的展示关注点，不在这里处理。
     */
    private function applyFilter(BaseQuery $query, LiveListFilter $filter): void
    {
        if ($filter->cateId !== null) {
            $query->where('cate_id', $filter->cateId);
        }
        if ($filter->status !== null) {
            $query->where('status', $filter->status);
        }
        if ($filter->wd !== null) {
            $like = '%' . self::escapeLike($filter->wd) . '%';
            $query->whereRaw('(name LIKE ? OR sub LIKE ? OR en LIKE ?)', [$like, $like, $like]);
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
     * 物理删除：`ids` 中不存在的行忽略；清连带数据 `live_url`、`live_i18n`
     * （4C 补丁批次补齐）。尽最大努力清理本站磁盘上的 `pic`。
     *
     * @param array<int, int> $ids
     */
    public function delete(array $ids): int
    {
        $rows = DeadlockRetry::run(function () use ($ids): array {
            return Db::transaction(function () use ($ids): array {
                /** @var array<int, array<string, mixed>> $rows */
                $rows = Db::name('live')->whereIn('id', $ids)->lock(true)->select()->toArray();

                foreach ($rows as $row) {
                    $liveId = (int) $row['id'];
                    Db::name('live_url')->where('live_id', $liveId)->delete();
                    Db::name('live_i18n')->where('live_id', $liveId)->delete();
                    Db::name('live')->where('id', $liveId)->delete();
                }

                return $rows;
            });
        });

        if ($rows !== []) {
            $this->cacheKey->bumpDomain('live');
            $this->pageCacheInvalidator->invalidateContentMany('live', array_map(
                static fn (array $row): array => ['id' => (int) $row['id'], 'category_id' => (int) $row['cate_id']],
                $rows,
            ));
        }

        foreach ($rows as $row) {
            $this->diskImageCleaner->deleteOwnDiskImages([(string) $row['pic']]);
        }

        return count($rows);
    }

    // ==================================================================
    // 阶段 4C「直播后台」计划：POST /admin/lives/batch。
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
        $columns = $this->normalizeBatchSet($data['set']);

        $matched = count($targetIds);

        $chunkResult = $this->batchChunkRunner->run(
            $targetIds,
            self::BATCH_CHUNK_SIZE,
            fn (array $chunkIds): array => $this->processBatchChunk($chunkIds, $columns),
        );

        if ($chunkResult['updated'] > 0) {
            $this->cacheKey->bumpDomain('live');
        }

        return [
            'matched'     => $matched,
            'updated'     => $chunkResult['updated'],
            'skipped'     => $matched - $chunkResult['updated'],
            'skipped_ids' => $chunkResult['skippedIds'],
        ];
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
                Db::name('live')->whereIn('id', $chunkIds)->update($columns);

                return ['updated' => count($chunkIds), 'skipped' => [], 'deletedRows' => []];
            });
        });

        return $result;
    }

    /**
     * 批量项：`status`/`is_locked`/`sort`/`cate_id`（4C 计划正文列出的
     * 集合）。
     *
     * @return array<string, mixed>
     */
    private function normalizeBatchSet(mixed $raw): array
    {
        if (!is_array($raw) || array_is_list($raw)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $allowedKeys = ['status', 'is_locked', 'sort', 'cate_id'];
        foreach (array_keys($raw) as $key) {
            if (!in_array($key, $allowedKeys, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        $columns = [];

        if (array_key_exists('status', $raw)) {
            $columns['status'] = $this->uintInRange($raw['status'], 0, 1);
        }
        if (array_key_exists('is_locked', $raw)) {
            $columns['is_locked'] = $this->uintInRange($raw['is_locked'], 0, 1);
        }
        if (array_key_exists('sort', $raw)) {
            $columns['sort'] = $this->uintInRange($raw['sort'], 0, 65535);
        }
        if (array_key_exists('cate_id', $raw)) {
            if (!$this->strictPosInt($raw['cate_id'])) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $cateId = (int) $raw['cate_id'];
            if (Db::name('live_category')->where('id', $cateId)->find() === null) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $columns['cate_id'] = $cateId;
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

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function format(array $row): array
    {
        return [
            'id'         => (int) $row['id'],
            'cate_id'    => (int) $row['cate_id'],
            'name'       => (string) $row['name'],
            'sub'        => (string) $row['sub'],
            'en'         => (string) $row['en'],
            'pic'        => (string) $row['pic'],
            'status'     => (int) $row['status'],
            'is_locked'  => (int) $row['is_locked'],
            'sort'       => (int) $row['sort'],
            'level'      => (int) $row['level'],
            'hits'       => (int) $row['hits'],
            'hits_day'   => (int) $row['hits_day'],
            'hits_week'  => (int) $row['hits_week'],
            'hits_month' => (int) $row['hits_month'],
            'blurb'      => (string) $row['blurb'],
            'content'    => (string) $row['content'],
            'hits_at'    => $row['hits_at'],
            'created_at' => $row['created_at'],
            'updated_at' => $row['updated_at'],
        ];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function formatListItem(array $row): array
    {
        return [
            'id'         => (int) $row['id'],
            'cate_id'    => (int) $row['cate_id'],
            'name'       => (string) $row['name'],
            'en'         => (string) $row['en'],
            'status'     => (int) $row['status'],
            'sort'       => (int) $row['sort'],
            'level'      => (int) $row['level'],
            'is_locked'  => (int) $row['is_locked'],
            'pic'        => (string) $row['pic'],
            'hits'       => (int) $row['hits'],
            'hits_day'   => (int) $row['hits_day'],
            'hits_week'  => (int) $row['hits_week'],
            'hits_month' => (int) $row['hits_month'],
            'updated_at' => $row['updated_at'],
        ];
    }
}
