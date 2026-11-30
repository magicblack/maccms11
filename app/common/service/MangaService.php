<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\AnnexMid;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\collect\PlayListCodec;
use app\common\service\content\BatchChunkRunner;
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
use app\common\util\FormatCharGuard;
use app\common\util\HtmlSanitizer;
use app\common\util\ImageProtocol;
use app\common\util\Pinyin;
use app\common\util\RequestKeyName;
use app\common\util\UrlSchemeGuard;
use app\common\validate\ConcernsStrictIntegers;
use think\db\BaseQuery;
use think\facade\Db;

/**
 * 漫画核心（阶段 3B「漫画核心、章节、后台列表与批量」计划）：保存（含章节、
 * i18n）、详情、列表、回收站、物理删除、批量。结构照抄 `ArtService`（阶段
 * 3A），差异集中在：主表字段集合不同、正文是单篇 `content`（没有分页）、
 * 新增章节 `chapter_sources` 的 sid/nid 保号与落库、`last_chapter_at`
 * 维护、列表 `chapter_count`/`source_count` 聚合与 `has_chapters` 筛选、
 * 物理删除额外清理章节图片。
 *
 * Controller 只做「校验形状 → 调本 Service → ApiResponse」；本类负责全部
 * 业务规则。
 */
final class MangaService implements FilterBatchable
{
    use ConcernsStrictIntegers;

    /** `manga_i18n` 的可译字段。 */
    private const I18N_FIELDS = ['name', 'sub', 'blurb', 'remarks', 'content', 'tag', 'class'];

    /** `mid=12`：漫画模块（`type`/`content_tag`/`content_class` 共用）。 */
    private const MID = 12;

    /** `PUT`/`POST` 顶层允许的键——统计字段与服务端派生字段不在其中，出现即 422（未知键）。 */
    private const ALLOWED_TOP_LEVEL_KEYS = [
        'type_id', 'group_id', 'name', 'sub', 'en', 'letter', 'color',
        'source_name', 'author', 'pic', 'pic_thumb', 'pic_slide', 'pic_screenshot',
        'blurb', 'remarks', 'jump_url', 'tpl', 'level', 'is_locked',
        'points', 'points_detail', 'pwd', 'pwd_url', 'status',
        'content', 'serial', 'total', 'age_rating', 'orientation', 'is_vip', 'copyright_info',
        'chapter_sources', 'tags', 'classes', 'i18n',
        // ：关联内容（v10 `*_rel_*`），见 ContentRelationService。
        'relations',
    ];

    /** 单行文本字段：键 => 列宽（均按 `database/migrations/20260910000006_create_manga_tables.php` 的列宽）。 */
    private const STRING_FIELDS = [
        'sub'     => 255, 'color' => 6, 'source_name' => 30, 'author' => 255,
        'pic'     => 1024, 'pic_thumb' => 1024, 'pic_slide' => 1024,
        'remarks' => 100, 'tpl' => 30, 'pwd' => 10, 'pwd_url' => 255,
        'serial'  => 20, 'copyright_info' => 255,
    ];

    /** 非负整数字段：键 => 上限（下限恒为 0）。 */
    private const UINT_FIELDS = [
        'group_id'   => 65535, 'level' => 9, 'is_locked' => 1,
        'points'     => 65535, 'points_detail' => 65535, 'total' => 16777215,
        'age_rating' => 2, 'orientation' => 3, 'is_vip' => 1,
    ];

    private const URL_OR_EMPTY = '/^($|https?:\/\/\S+$|\/(?!\/|\\\\)\S*$)/D';

    /** 同 `ArtService`：只在本次请求显式提交了这个键时才校验协议白名单。 */
    private const GENERIC_URL_KEYS = ['pic', 'pic_thumb', 'pic_slide', 'pwd_url'];

    private const MAX_TAGS        = 50;
    private const MAX_CLASSES     = 20;
    private const MAX_SCREENSHOTS = 50;

    /** `content` 是单篇 HTML 介绍，没有分页，上限同 art 三列合计的 MEDIUMTEXT 上限。 */
    private const MAX_CONTENT_BYTES = 16777215;

    // 章节 chapter_sources 的数量/长度上限（阶段 3B 计划做法第 3 条）。
    private const MAX_CHAPTER_SOURCES     = 255;
    private const MAX_CHAPTERS_PER_SOURCE = 65535;
    private const MAX_CHAPTERS_TOTAL      = 10000;
    private const MAX_PAGES_PER_CHAPTER   = 2000;
    private const SOURCE_NAME_MAX         = 30;
    private const CHAPTER_NAME_MAX        = 255;
    private const CHAPTER_URL_MAX         = 1024;
    private const PAGE_URL_MAX            = 1024;
    private const CHAPTER_FROM_MAX        = 255;
    private const MAX_SID                 = 255;
    private const MAX_NID                 = 65535;

    /** 单次物理删除待清理图片路径超过这个数量时，只清理封面类图片（已知限制）。 */
    private const MAX_DELETE_IMAGE_URLS = 20000;

    private const ALLOWED_BATCH_KEYS = ['ids', 'filter', 'set', 'replace', 'recycle', 'restore', 'delete'];

    private const BATCH_CHUNK_SIZE = 1000;
    private const BATCH_MAX_DELETE = 1000;

    /** `replace` 操作允许的字段白名单（阶段 3B 计划做法第 5 条）。 */
    private const REPLACE_FIELDS = [
        'name', 'sub', 'en', 'remarks', 'blurb', 'author', 'source_name',
        'pic', 'pic_thumb', 'pic_slide', 'jump_url', 'content', 'serial', 'copyright_info',
    ];

    /** `replace` 操作的主表列字段 => 列宽（`content` 单独处理，见 `applyReplaceToContent()`）。 */
    private const REPLACE_FIELD_MAX_LENGTH = [
        'name'   => 255, 'sub' => 255, 'en' => 255, 'remarks' => 100, 'blurb' => 255,
        'author' => 255, 'source_name' => 30,
        'pic'    => 1024, 'pic_thumb' => 1024, 'pic_slide' => 1024, 'jump_url' => 150,
        'serial' => 20, 'copyright_info' => 255,
    ];

    public function __construct(
        private readonly TagService $tagService,
        private readonly AutoTagService $autoTagService,
        private readonly KlassService $klassService,
        private readonly CacheKey $cacheKey,
        private readonly ContentI18nRepository $i18nRepository,
        private readonly ContentTaxonomyReader $taxonomyReader,
        private readonly ContentRelationService $contentRelationService,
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

        // ：缺省＝不动库里的关联；提交＝全量替换（存在性校验在事务外，同 tags/classes）。
        $relations = array_key_exists('relations', $data) ? $this->contentRelationService->normalize($data['relations'], [1, 12]) : null;
        unset($data['relations']);

        // chapter_sources 的校验（含 sid/nid 分配）不依赖数据库状态，放在事务
        // 外做，事务内只负责按 manga_id 先删后插与 last_chapter_at 比较。
        // 用 array_key_exists 而不是 `??`：与 tags/classes/i18n 同一口径——
        // 键不存在时按"未提交"处理（等价于空章节，交给 normalizeChapterSources([])
        // 走一遍完整校验拿到规范形状）；键存在但显式为 null 时必须原样传给
        // normalizeChapterSources()，让它按"不是数组"报 422，而不是被 `??`
        // 悄悄吞成清空。
        $chapters = $this->normalizeChapterSources(
            array_key_exists('chapter_sources', $data) ? $data['chapter_sources'] : [],
        );

        $mangaId = DeadlockRetry::run(function () use ($id, $data, $tagIds, $classIds, $chapters, $uptime, $relations): int {
            return Db::transaction(function () use ($id, $data, $tagIds, $classIds, $chapters, $uptime, $relations): int {
                $mangaId = $this->persist($id, $data, $tagIds, $classIds, $chapters, $uptime);
                if ($relations !== null) {
                    $this->contentRelationService->write(self::MID, $mangaId, $relations);
                }

                return $mangaId;
            });
        });

        $this->cacheKey->bumpDomain('manga');
        $this->meiliSyncService->syncOne(MeiliMid::MANGA, $mangaId);

        $detail = $this->detail($mangaId);
        $this->pageCacheInvalidator->invalidateContent('manga', $mangaId, (int) $detail['type_id']);

        return $detail;
    }

    /**
     * 单事务内完成：锁主表行 → 合并/校验全部字段 → 写主表 → 写
     * `content_tag`/`content_class` → upsert/删除 `manga_i18n` →
     * 按 `manga_id` 先删后插 `manga_chapter`。
     *
     * @param array<string, mixed>                                                                          $data
     * @param array<int, int>                                                                               $tagIds
     * @param array<int, int>                                                                               $classIds
     * @param array{chapterFrom: string, chapterRows: array<int, array{sid: int, nid: int, name: string, url: string, pages: array<int, string>}>} $chapters
     */
    private function persist(?int $id, array $data, array $tagIds, array $classIds, array $chapters, bool $uptime = true): int
    {
        $isNew = $id === null;
        $now   = date('Y-m-d H:i:s');

        $existing = null;
        if (!$isNew) {
            $existing = Db::name('manga')->where('id', $id)->lock(true)->find();
            if ($existing === null || $existing['recycled_at'] !== null) {
                throw new ApiException(ErrorCode::NotFound);
            }
        }

        [$typeId, $typeId1] = $this->resolveType($data, $existing, $isNew);

        $attributes = ['type_id' => $typeId, 'type_id_1' => $typeId1];

        foreach (self::STRING_FIELDS as $key => $maxLength) {
            $value = $this->mergeGuardedString($data, $existing, $key, $maxLength);

            if (array_key_exists($key, $data) && in_array($key, self::GENERIC_URL_KEYS, true) && $value !== '' && !UrlSchemeGuard::isAllowedScheme($value, str_starts_with($key, 'pic') ? UrlSchemeGuard::IMAGE_URL_SCHEMES : UrlSchemeGuard::GENERIC_URL_SCHEMES)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }

            $attributes[$key] = $value;
        }

        foreach (self::UINT_FIELDS as $key => $max) {
            $attributes[$key] = $this->mergeUint($data, $existing, $key, $max);
        }

        $attributes['jump_url']       = $this->mergeUrl($data, $existing, 'jump_url', 150);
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
        $attributes['blurb']  = $this->resolveBlurb($data, $existing, [$content]);

        if (array_key_exists('status', $data)) {
            if (!$this->strictUint($data['status']) || (int) $data['status'] > 1) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $attributes['status'] = (int) $data['status'];
        } else {
            $attributes['status'] = $existing === null ? 0 : (int) ($existing['status'] ?? 0);
        }

        $i18n = array_key_exists('i18n', $data) ? $this->i18nRepository->normalize($data['i18n'], self::I18N_FIELDS) : [];

        $attributes['chapter_from'] = $chapters['chapterFrom'];

        if ($isNew) {
            $attributes['created_at']      = $now;
            $attributes['updated_at']      = $now;
            $attributes['last_chapter_at'] = $chapters['chapterRows'] !== [] ? $now : null;
            $mangaId                       = (int) Db::name('manga')->insertGetId($attributes);
        } else {
            if ($uptime) {
                $attributes['updated_at'] = $now;
            }

            /** @var array<int, array<string, mixed>> $existingChapterRows */
            $existingChapterRows = Db::name('manga_chapter')->where('manga_id', $id)
                ->field(['sid', 'nid', 'name', 'url', 'pages'])->select()->toArray();
            if ($this->chapterSetChanged($existingChapterRows, $chapters['chapterRows'])) {
                $attributes['last_chapter_at'] = $now;
            }

            Db::name('manga')->where('id', $id)->update($attributes);
            $mangaId = (int) $id;
        }

        $this->tagService->attachIds(self::MID, $mangaId, $tagIds);
        $this->klassService->attachIds(self::MID, $mangaId, $classIds);

        $this->i18nRepository->write('manga_i18n', 'manga_id', $mangaId, $i18n, $now, self::I18N_FIELDS);

        $this->writeChapters($mangaId, $chapters['chapterRows']);

        return $mangaId;
    }

    /**
     * @param array<int, array<string, mixed>>                                               $existingRows
     * @param array<int, array{sid: int, nid: int, name: string, url: string, pages: array<int, string>}> $newRows
     */
    private function chapterSetChanged(array $existingRows, array $newRows): bool
    {
        $normalizeExisting = static function (array $rows): array {
            $result = [];
            foreach ($rows as $row) {
                $pages    = $row['pages'] === null ? [] : array_values((array) json_decode((string) $row['pages'], true));
                $result[] = sprintf(
                    '%d|%d|%s|%s|%s',
                    (int) $row['sid'],
                    (int) $row['nid'],
                    (string) $row['name'],
                    (string) $row['url'],
                    json_encode(array_map('strval', $pages)),
                );
            }
            sort($result);

            return $result;
        };
        $normalizeNew = static function (array $rows): array {
            $result = [];
            foreach ($rows as $row) {
                $result[] = sprintf('%d|%d|%s|%s|%s', $row['sid'], $row['nid'], $row['name'], $row['url'], json_encode($row['pages']));
            }
            sort($result);

            return $result;
        };

        return $normalizeExisting($existingRows) !== $normalizeNew($newRows);
    }

    /**
     * @param array<int, array{sid: int, nid: int, name: string, url: string, pages: array<int, string>}> $chapterRows
     */
    private function writeChapters(int $mangaId, array $chapterRows): void
    {
        Db::name('manga_chapter')->where('manga_id', $mangaId)->delete();
        if ($chapterRows === []) {
            return;
        }

        $now  = date('Y-m-d H:i:s');
        $rows = array_map(static fn (array $r): array => [
            'manga_id'   => $mangaId,
            'sid'        => $r['sid'],
            'nid'        => $r['nid'],
            'name'       => $r['name'],
            'url'        => $r['url'],
            'pages'      => json_encode(array_values($r['pages']), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'created_at' => $now,
        ], $chapterRows);

        // 窄表分批 insertAll，每批 ≤500（2E2 的经验：单次 insertAll 太大容易撑爆
        // 单条 SQL 长度/内存）。
        foreach (array_chunk($rows, 500) as $chunk) {
            Db::name('manga_chapter')->insertAll($chunk);
        }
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
        if ($type === null || (int) $type['mid'] !== self::MID) {
            throw new ApiException(ErrorCode::MangaTypeInvalid);
        }

        $typeId1 = (int) $type['pid'];

        return [$typeId, $typeId1];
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
     * @param array<int, string>        $pageContents 已净化的正文（manga 只有单篇，元素恒为 1 个）
     */
    private function resolveBlurb(array $data, ?array $existing, array $pageContents): string
    {
        $blurb = $this->mergeGuardedString($data, $existing, 'blurb', 255);
        if (trim($blurb) === '') {
            $plain = trim((string) preg_replace('/\s+/', ' ', strip_tags(implode(' ', $pageContents))));
            $blurb = mb_substr($plain, 0, 100);
        }

        return $blurb;
    }

    /**
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $existing
     */
    private function mergeContent(array $data, ?array $existing): string
    {
        if (!array_key_exists('content', $data)) {
            return (string) ($existing['content'] ?? '');
        }

        $raw = $data['content'];
        if (!is_string($raw) || strlen($raw) > self::MAX_CONTENT_BYTES) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        // ：正文图片 `<upload.protocol>:` 存为 `mac:`（v10 各模型 saveData()）
        return ContentProtocol::imgSrcToMac(HtmlSanitizer::purify($raw), ImageProtocol::fromConfig($this->configService));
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
            $url = $this->assertGuardedString($item, 1024);
            if ($url !== '' && !UrlSchemeGuard::isAllowedScheme($url, UrlSchemeGuard::GENERIC_URL_SCHEMES)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $urls[] = $name === null ? $url : ['name' => $name, 'url' => $url];
        }

        return $urls;
    }

    /**
     * 章节来源/章节的校验与 sid/nid 分配（阶段 3B 计划做法第 3 条）：
     * - 来源 `name` 1-30 字符、不含 `$`/`#`/`,`，同一请求内不得重复。
     * - `sid`/`nid` 若给出必须是原生 JSON 整数（`"1"` 这种数字字符串按 422
     *   拒绝，与 2F 计划对 vod 播放线路 sid/nid 的口径一致）；缺省值由
     *   `SequenceNumberAllocator` 分配（sid 作用域是整个请求，nid 作用域是
     *   单个来源）。
     * - `chapter_from` 按 sid 位置拼接来源名，sid 空档处为空串。
     *
     * @return array{chapterFrom: string, chapterRows: array<int, array{sid: int, nid: int, name: string, url: string, pages: array<int, string>}>}
     */
    private function normalizeChapterSources(mixed $raw): array
    {
        if (!is_array($raw) || !array_is_list($raw)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if (count($raw) > self::MAX_CHAPTER_SOURCES) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $sourceSidGiven = [];
        $sourceNames    = [];
        $sourceChapters = [];
        $seenNames      = [];
        $totalChapters  = 0;

        foreach ($raw as $entry) {
            if (!is_array($entry) || array_is_list($entry)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            foreach (array_keys($entry) as $key) {
                if (!in_array($key, ['sid', 'name', 'chapters'], true)) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }
            }
            if (!array_key_exists('name', $entry) || !array_key_exists('chapters', $entry)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }

            $name = $this->assertGuardedString($entry['name'], self::SOURCE_NAME_MAX);
            if ($name === '' || str_contains($name, '$') || str_contains($name, '#') || str_contains($name, ',')) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            if (in_array($name, $seenNames, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $seenNames[] = $name;

            $sidGiven = null;
            if (array_key_exists('sid', $entry)) {
                if (!$this->strictJsonIntInRange($entry['sid'], 1, self::MAX_SID)) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }
                $sidGiven = (int) $entry['sid'];
            }

            [$chapters, $chapterCount] = $this->normalizeChapters($entry['chapters']);
            $totalChapters += $chapterCount;

            $sourceSidGiven[] = $sidGiven;
            $sourceNames[]    = $name;
            $sourceChapters[] = $chapters;
        }

        if ($totalChapters > self::MAX_CHAPTERS_TOTAL) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $allocatedSids = SequenceNumberAllocator::allocate($sourceSidGiven, self::MAX_SID);

        $maxSid      = $allocatedSids === [] ? 0 : max($allocatedSids);
        $segments    = array_fill(0, $maxSid, '');
        $chapterRows = [];
        foreach ($allocatedSids as $i => $sid) {
            $segments[$sid - 1] = $sourceNames[$i];
            foreach ($sourceChapters[$i] as $chapter) {
                $chapterRows[] = [
                    'sid'   => $sid,
                    'nid'   => $chapter['nid'],
                    'name'  => $chapter['name'],
                    'url'   => $chapter['url'],
                    'pages' => $chapter['pages'],
                ];
            }
        }

        $chapterFrom = implode('$$$', $segments);
        if (strlen($chapterFrom) > self::CHAPTER_FROM_MAX) {
            throw new ApiException(ErrorCode::MangaChapterFromTooLong);
        }

        return ['chapterFrom' => $chapterFrom, 'chapterRows' => $chapterRows];
    }

    /**
     * @return array{0: array<int, array{nid: int, name: string, url: string, pages: array<int, string>}>, 1: int}
     */
    private function normalizeChapters(mixed $raw): array
    {
        if (!is_array($raw) || !array_is_list($raw)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if (count($raw) > self::MAX_CHAPTERS_PER_SOURCE) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $nidGivenList = [];
        $parsed       = [];

        foreach ($raw as $chapterEntry) {
            if (!is_array($chapterEntry) || array_is_list($chapterEntry)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            foreach (array_keys($chapterEntry) as $key) {
                if (!in_array($key, ['nid', 'name', 'url', 'pages'], true)) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }
            }
            foreach (['name', 'url', 'pages'] as $key) {
                if (!array_key_exists($key, $chapterEntry)) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }
            }

            $cname = $this->assertGuardedString($chapterEntry['name'], self::CHAPTER_NAME_MAX);

            $url = $this->assertGuardedString($chapterEntry['url'], self::CHAPTER_URL_MAX);
            if ($url !== '' && !UrlSchemeGuard::isAllowedScheme($url, UrlSchemeGuard::GENERIC_URL_SCHEMES)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }

            $pagesRaw = $chapterEntry['pages'];
            if (!is_array($pagesRaw) || !array_is_list($pagesRaw)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            if (count($pagesRaw) > self::MAX_PAGES_PER_CHAPTER) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $pages = [];
            foreach ($pagesRaw as $p) {
                $page = $this->assertGuardedString($p, self::PAGE_URL_MAX);
                if ($page !== '' && !UrlSchemeGuard::isAllowedScheme($page, UrlSchemeGuard::GENERIC_URL_SCHEMES)) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }
                $pages[] = $page;
            }

            $nidGiven = null;
            if (array_key_exists('nid', $chapterEntry)) {
                if (!$this->strictJsonIntInRange($chapterEntry['nid'], 1, self::MAX_NID)) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }
                $nidGiven = (int) $chapterEntry['nid'];
            }

            $nidGivenList[] = $nidGiven;
            $parsed[]       = ['name' => $cname, 'url' => $url, 'pages' => $pages];
        }

        $allocatedNids = SequenceNumberAllocator::allocate($nidGivenList, self::MAX_NID);

        $chapters = [];
        foreach ($allocatedNids as $i => $nid) {
            $chapters[] = [
                'nid'   => $nid,
                'name'  => $parsed[$i]['name'],
                'url'   => $parsed[$i]['url'],
                'pages' => $parsed[$i]['pages'],
            ];
        }

        return [$chapters, count($chapters)];
    }

    /**
     * sid/nid 必须是原生 JSON 整数（不接受数字字符串），与 2F 计划对 vod
     * 播放线路 sid/nid 的口径一致——请求体是 JSON，类型可辨，不同于 GET
     * 查询参数恒为字符串的场景（那种场景才需要 `ConcernsStrictIntegers`
     * 的"严格数字字符串"口径）。
     */
    private function strictJsonIntInRange(mixed $value, int $min, int $max): bool
    {
        return is_int($value) && $value >= $min && $value <= $max;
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
     * 详情：不含统计字段（`hits*`/`up`/`down`/`score*`/`hits_at`/`made_at`/
     * `last_chapter_at`，同 `Art` 详情口径，这些只读字段只在列表项出现）；
     * 回收站内也可读（GET）。
     *
     * @return array<string, mixed>
     */
    public function detail(int $id): array
    {
        $row = Db::name('manga')->where('id', $id)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        $tags    = $this->taxonomyReader->tagNames(self::MID, $id);
        $classes = $this->taxonomyReader->classNames(self::MID, $id);

        $i18nRows = Db::name('manga_i18n')->where('manga_id', $id)->select()->toArray();

        /** @var array<int, array<string, mixed>> $chapterRows */
        $chapterRows = Db::name('manga_chapter')->where('manga_id', $id)
            ->order('sid', 'asc')->order('nid', 'asc')->select()->toArray();

        return [
            'id'              => (int) $row['id'],
            'type_id'         => (int) $row['type_id'],
            'type_id_1'       => (int) $row['type_id_1'],
            'group_id'        => (int) $row['group_id'],
            'name'            => (string) $row['name'],
            'sub'             => (string) $row['sub'],
            'en'              => (string) $row['en'],
            'status'          => (int) $row['status'],
            'letter'          => (string) $row['letter'],
            'color'           => (string) $row['color'],
            'source_name'     => (string) $row['source_name'],
            'author'          => (string) $row['author'],
            'pic'             => (string) $row['pic'],
            'pic_thumb'       => (string) $row['pic_thumb'],
            'pic_slide'       => (string) $row['pic_slide'],
            'pic_screenshot'  => PlayListCodec::screenshotItems($row['pic_screenshot']),
            'blurb'           => (string) $row['blurb'],
            'remarks'         => (string) $row['remarks'],
            'jump_url'        => (string) $row['jump_url'],
            'tpl'             => (string) $row['tpl'],
            'level'           => (int) $row['level'],
            'is_locked'       => (int) $row['is_locked'],
            'points'          => (int) $row['points'],
            'points_detail'   => (int) $row['points_detail'],
            'pwd'             => (string) $row['pwd'],
            'pwd_url'         => (string) $row['pwd_url'],
            'content'         => (string) $row['content'],
            'serial'          => (string) $row['serial'],
            'total'           => (int) $row['total'],
            'age_rating'      => (int) $row['age_rating'],
            'orientation'     => (int) $row['orientation'],
            'is_vip'          => (int) $row['is_vip'],
            'copyright_info'  => (string) $row['copyright_info'],
            'recycled_at'     => $row['recycled_at'],
            'created_at'      => $row['created_at'],
            'updated_at'      => $row['updated_at'],
            'chapter_sources' => $this->buildChapterSources((string) $row['chapter_from'], $chapterRows),
            'tags'            => $tags,
            'classes'         => $classes,
            'relations'       => $this->contentRelationService->read(self::MID, $id),
            'i18n'            => $this->i18nRepository->format($i18nRows, self::I18N_FIELDS),
        ];
    }

    /**
     * 按 `chapter_from`（`$$$` 拼接的来源名，按 sid 位置对应）与
     * `manga_chapter` 行重建 `chapter_sources`：sid 位置只是空段（既没有
     * 非空来源名也没有章节行）时视为"不存在的空档"，不输出——这样详情
     * 读出的结构原样 PUT 回去时才能重建出完全相同的 `chapter_from`
     * （阶段 3B 计划做法第 3 条：编辑保存必须原样回传 sid/nid）。
     *
     * @param array<int, array<string, mixed>> $chapterRows
     *
     * @return array<int, array{sid: int, name: string, chapters: array<int, array{nid: int, name: string, url: string, pages: array<int, string>}>}>
     */
    private function buildChapterSources(string $chapterFrom, array $chapterRows): array
    {
        $segments = $chapterFrom === '' ? [] : explode('$$$', $chapterFrom);

        $bySid = [];
        foreach ($chapterRows as $row) {
            $bySid[(int) $row['sid']][] = $row;
        }

        $namedSids = [];
        foreach ($segments as $index => $seg) {
            if ($seg !== '') {
                $namedSids[$index + 1] = $seg;
            }
        }

        $allSids = array_values(array_unique(array_merge(array_keys($namedSids), array_keys($bySid))));
        sort($allSids);

        $sources = [];
        foreach ($allSids as $sid) {
            $rows = $bySid[$sid] ?? [];
            usort($rows, static fn (array $a, array $b): int => ((int) $a['nid']) <=> ((int) $b['nid']));

            $sources[] = [
                'sid'      => $sid,
                'name'     => $namedSids[$sid] ?? '',
                'chapters' => array_map(static function (array $r): array {
                    $pages = $r['pages'] === null ? [] : array_values((array) json_decode((string) $r['pages'], true));

                    return [
                        'nid'   => (int) $r['nid'],
                        'name'  => (string) $r['name'],
                        'url'   => (string) $r['url'],
                        'pages' => array_map('strval', $pages),
                    ];
                }, $rows),
            ];
        }

        return $sources;
    }

    /**
     * 批量导出取数：与 `list()` / 批量操作共用同一份 {@see self::applyFilter()}，按 id 倒序（v10 `base_export` 按 `<表>_id desc`），
     * 用 id 游标分块（`$beforeId` 为上一块最后一个 id，`null` 从头取），导出端分块读、分块写，不把全部行读进内存。
     * 返回 v11 主表行（含全部列），v10 列名换算由 `LegacyContentRows` 负责。
     *
     * @return array<int, array<string, mixed>>
     */
    public function exportRows(MangaListFilter $filter, ?int $beforeId, int $limit): array
    {
        $query = Db::name('manga');
        $this->applyFilter($query, $filter);
        if ($beforeId !== null) {
            $query->where('id', '<', $beforeId);
        }

        return $query->order('id', 'desc')->limit($limit)->select()->toArray();
    }

    /**
     * 漫画列表：筛选（`$filter`）+ 排序（`$order`/`$repeat`）+ 分页。
     * `chapter_count`/`source_count` 用一次 `GROUP BY manga_id` 聚合查询按
     * 当前页 id 批量取回（不得 N+1，阶段 3B 计划做法第 4 条）。
     *
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function list(MangaListFilter $filter, int $page, int $perPage, string $order, bool $repeat): array
    {
        $query = Db::name('manga');
        $this->applyFilter($query, $filter);

        if ($repeat) {
            $mangaTable = $query->getTable();
            $query->whereRaw("name IN (SELECT name FROM `{$mangaTable}` WHERE recycled_at IS NULL GROUP BY name HAVING COUNT(*) > 1)");
        }

        $total = (clone $query)->count();

        if ($repeat) {
            $query->order('name', 'asc')->order('id', 'asc');
        } else {
            $column = match ($order) {
                'id'         => 'id',
                'hits'       => 'hits',
                'hits_day'   => 'hits_day',
                'hits_week'  => 'hits_week',
                'hits_month' => 'hits_month',
                default      => 'updated_at',
            };
            $query->order($column, 'desc')->order('id', 'desc');
        }

        /** @var \think\db\Query $query */
        $rows = $query->field([
            'id', 'type_id', 'type_id_1', 'name', 'sub', 'status', 'level', 'is_locked',
            'pic', 'author', 'serial', 'total', 'hits', 'hits_day', 'hits_week', 'hits_month', 'score',
            'last_chapter_at', 'updated_at', 'recycled_at',
            'check_state', 'check_reason', 'check_time',
        ])->page($page, $perPage)->select()->toArray();

        $ids = array_map(static fn (array $r): int => (int) $r['id'], $rows);

        $counts = [];
        if ($ids !== []) {
            /** @var \think\db\Query $chapterQuery */
            $chapterQuery = Db::name('manga_chapter');
            $countRows    = $chapterQuery->whereIn('manga_id', $ids)
                ->fieldRaw('manga_id, COUNT(*) AS chapter_count, COUNT(DISTINCT sid) AS source_count')
                ->group('manga_id')->select()->toArray();
            foreach ($countRows as $c) {
                $counts[(int) $c['manga_id']] = [
                    'chapter_count' => (int) $c['chapter_count'],
                    'source_count'  => (int) $c['source_count'],
                ];
            }
        }

        // ：照 v10 `Manga.php:84`（`seo_mid=8`，同 `SeoAiService`）列表每行附 AI SEO 状态（当前页一次查询）。
        $seoStatus = SeoAiStatusReader::forIds(8, $ids);

        $items = array_map(static function (array $row) use ($counts, $seoStatus): array {
            $id        = (int) $row['id'];
            $rowCounts = $counts[$id] ?? ['chapter_count' => 0, 'source_count' => 0];

            return [
                'id'              => $id,
                'type_id'         => (int) $row['type_id'],
                'type_id_1'       => (int) $row['type_id_1'],
                'name'            => (string) $row['name'],
                'sub'             => (string) $row['sub'],
                'status'          => (int) $row['status'],
                'level'           => (int) $row['level'],
                'is_locked'       => (int) $row['is_locked'],
                'pic'             => (string) $row['pic'],
                'author'          => (string) $row['author'],
                'serial'          => (string) $row['serial'],
                'total'           => (int) $row['total'],
                'chapter_count'   => $rowCounts['chapter_count'],
                'source_count'    => $rowCounts['source_count'],
                'hits'            => (int) $row['hits'],
                'hits_day'        => (int) $row['hits_day'],
                'hits_week'       => (int) $row['hits_week'],
                'hits_month'      => (int) $row['hits_month'],
                'score'           => (float) $row['score'],
                'last_chapter_at' => $row['last_chapter_at'],
                'updated_at'      => $row['updated_at'],
                'recycled_at'     => $row['recycled_at'],
                'seo_ai_status'   => $seoStatus[$id] ?? SeoAiStatusReader::STATUS_NONE,
                'check_state'     => (int) ($row['check_state'] ?? 0),
                'check_reason'    => (string) ($row['check_reason'] ?? ''),
                'check_time'      => (int) ($row['check_time'] ?? 0),
            ];
        }, $rows);

        return ['items' => $items, 'total' => $total];
    }

    /**
     * 筛选条件构建的唯一实现：`list()` 与 `batch()` 都调用这一个方法。
     */
    /**
     * @param bool $batchScope     批量口径：分类只按 `type_id` 精确匹配（v10 batch 筛选），列表页仍含子分类
     * @param bool $ignoreRecycle 彻底删除命中全部行（v10 `delData()` `_recycle=all`）
     */
    private function applyFilter(BaseQuery $query, MangaListFilter $filter, bool $batchScope = false, bool $ignoreRecycle = false): void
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
        if ($filter->status !== null) {
            $query->where('status', $filter->status);
        }
        if ($filter->isLocked !== null) {
            $query->where('is_locked', $filter->isLocked);
        }
        if ($filter->check !== null) {
            $query->where('check_state', $filter->check);
        }
        if ($filter->hasPoints !== null) {
            if ($filter->hasPoints === 1) {
                $query->whereRaw('(points > 0 OR points_detail > 0)');
            } else {
                $query->where('points', 0)->where('points_detail', 0);
            }
        }
        if ($filter->hasChapters !== null) {
            $mangaTable   = $query->getTable();
            $chapterTable = Db::name('manga_chapter')->getTable();
            $exists       = "EXISTS (SELECT 1 FROM `{$chapterTable}` WHERE `{$chapterTable}`.`manga_id` = `{$mangaTable}`.`id`)";
            if ($filter->hasChapters === 1) {
                $query->whereRaw($exists);
            } else {
                $query->whereRaw('NOT ' . $exists);
            }
        }
        if ($filter->pic !== null) {
            if ($filter->pic === 'empty') {
                $query->where('pic', '');
            } elseif ($filter->pic === 'sync_failed') {
                $table = $query->getTable();
                $query->whereRaw(
                    "EXISTS (SELECT 1 FROM `image_sync_failure` WHERE `image_sync_failure`.mid = ? AND `image_sync_failure`.rid = `{$table}`.id AND `image_sync_failure`.field = 'pic')",
                    [AnnexMid::Manga->value],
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
            [$wdSql, $wdBinds] = ChineseVariants::likeCondition(['name', 'sub', 'author'], $filter->wd);
            $query->whereRaw($wdSql, $wdBinds);
        }
    }

    /**
     * `LIKE` 通配符转义（`\`/`%`/`_`），配合 MySQL 默认转义字符 `\`。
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
        return $this->recycleBinService->recycle('manga', $ids, 'manga');
    }

    /**
     * @param array<int, int> $ids
     */
    public function restore(array $ids): int
    {
        return $this->recycleBinService->restore('manga', $ids, 'manga');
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
            'manga',
            $retain,
            fn (array $ids): int => $this->recycle($ids),
            fn (array $ids): int => $this->delete($ids),
        );
    }

    /**
     * 物理删除：只允许回收站内的漫画，`ids` 中存在未回收的行即 422
     * `manga_not_in_recycle`（整批拒绝）；不存在的 id 忽略。提交后对本站
     * 磁盘图片（封面类 + 章节 `pages` 中的本站图片）调用 `Filesystem::delete()`
     * （失败只记 warning，不回滚）。
     *
     * @param array<int, int> $ids
     */
    public function delete(array $ids): int
    {
        $rows = DeadlockRetry::run(function () use ($ids): array {
            return Db::transaction(function () use ($ids): array {
                /** @var array<int, array<string, mixed>> $rows */
                $rows = Db::name('manga')->whereIn('id', $ids)->lock(true)->select()->toArray();

                foreach ($rows as $row) {
                    if ($row['recycled_at'] === null) {
                        throw new ApiException(ErrorCode::MangaNotInRecycle);
                    }
                }

                $rows = $this->attachChapterPageUrls($rows);

                foreach ($rows as $row) {
                    $mangaId = (int) $row['id'];
                    $this->deleteRelatedRows($mangaId);
                    Db::name('manga')->where('id', $mangaId)->delete();
                }

                return $rows;
            });
        });

        if ($rows !== []) {
            $this->cacheKey->bumpDomain('manga');
            $this->meiliSyncService->syncMany(MeiliMid::MANGA, array_map(static fn (array $row): int => (int) $row['id'], $rows));
            $this->pageCacheInvalidator->invalidateContentMany('manga', array_map(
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
     * 在删除 `manga_chapter` 行之前，把每个待删漫画的章节图片 URL 挂到行数据
     * 上（`_chapter_page_urls` 键），供事务提交后的磁盘清理使用。
     *
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<int, array<string, mixed>>
     */
    private function attachChapterPageUrls(array $rows): array
    {
        if ($rows === []) {
            return $rows;
        }

        $ids = array_map(static fn (array $r): int => (int) $r['id'], $rows);

        /** @var array<int, array<string, mixed>> $chapterRows */
        $chapterRows = Db::name('manga_chapter')->whereIn('manga_id', $ids)->field(['manga_id', 'pages'])->select()->toArray();

        $urlsByManga = [];
        foreach ($chapterRows as $chapterRow) {
            if ($chapterRow['pages'] === null) {
                continue;
            }
            $decoded = array_map('strval', (array) json_decode((string) $chapterRow['pages'], true));
            $mangaId = (int) $chapterRow['manga_id'];

            $urlsByManga[$mangaId] = [...($urlsByManga[$mangaId] ?? []), ...$decoded];
        }

        foreach ($rows as &$row) {
            $row['_chapter_page_urls'] = $urlsByManga[(int) $row['id']] ?? [];
        }
        unset($row);

        return $rows;
    }

    private function deleteRelatedRows(int $mangaId): void
    {
        Db::name('manga_i18n')->where('manga_id', $mangaId)->delete();
        Db::name('manga_chapter')->where('manga_id', $mangaId)->delete();
        Db::name('content_tag')->where('mid', self::MID)->where('rid', $mangaId)->delete();
        Db::name('content_class')->where('mid', self::MID)->where('rid', $mangaId)->delete();
        Db::name('content_relation')->where('src_mid', self::MID)->where('src_id', $mangaId)->delete();
        Db::name('content_relation')->where('dst_mid', self::MID)->where('dst_id', $mangaId)->delete();
    }

    /**
     * 待清理图片路径（封面类 + 章节图片）超过 `MAX_DELETE_IMAGE_URLS` 时，
     * 只清理封面类图片，章节图片跳过并记 warning（阶段 3B 计划「已知限制」：
     * 避免一个请求内做过多 IO）。
     *
     * @param array<string, mixed> $row
     */
    private function deleteOwnDiskImages(array $row): void
    {
        $coverUrls = [
            (string) $row['pic'],
            (string) $row['pic_thumb'],
            (string) $row['pic_slide'],
        ];
        if ($row['pic_screenshot'] !== null) {
            $coverUrls = [...$coverUrls, ...PlayListCodec::screenshotUrls(PlayListCodec::screenshotItems($row['pic_screenshot']))];
        }

        /** @var array<int, string> $chapterUrls */
        $chapterUrls = array_map('strval', $row['_chapter_page_urls'] ?? []);

        $combined = array_unique([...$coverUrls, ...$chapterUrls]);
        if (count($combined) > self::MAX_DELETE_IMAGE_URLS) {
            trace('漫画物理删除：待清理图片数量超过 ' . self::MAX_DELETE_IMAGE_URLS . '，本次只清理封面类图片，章节图片跳过', 'warning');
            $this->diskImageCleaner->deleteOwnDiskImages(array_unique($coverUrls));

            return;
        }

        $this->diskImageCleaner->deleteOwnDiskImages($combined);
    }

    // ==================================================================
    // 阶段 3B「漫画」计划：POST /admin/mangas/batch。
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
            $rows = Db::name('manga')->whereIn('id', $targetIds)->field(['id', 'recycled_at'])->select()->toArray();
            foreach ($rows as $row) {
                if ($row['recycled_at'] === null) {
                    throw new ApiException(ErrorCode::MangaNotInRecycle);
                }
            }
        }

        $result  = $this->runBatchOnIds($targetIds, $ops, false);
        $matched = count($targetIds);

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
            throw new ApiException(ErrorCode::MangaBatchTargetInvalid);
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
            throw new ApiException(ErrorCode::MangaBatchTargetInvalid);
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
        /** @var MangaListFilter $filter */
        $filter = $ops['filter'];
        $query  = Db::name('manga');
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
            throw new ApiException(ErrorCode::MangaBatchTargetInvalid);
        }

        $ops = array_values(array_diff(array_intersect(self::ALLOWED_BATCH_KEYS, array_keys($data)), ['ids', 'filter']));
        if ($ops === []) {
            throw new ApiException(ErrorCode::MangaBatchOpRequired);
        }
        $exclusive = array_intersect(['recycle', 'restore', 'delete'], $ops);
        if (count($exclusive) > 1 || (count($exclusive) === 1 && count($ops) > 1)) {
            throw new ApiException(ErrorCode::MangaBatchOpConflict);
        }

        $setFields = array_key_exists('set', $data) ? $this->normalizeBatchSet($data['set']) : null;
        $parsed    = [
            'ids'       => null,
            'filter'    => null,
            'setFields' => $setFields,
            'tagIds'    => $setFields !== null && $setFields['tags'] !== null ? $this->tagService->resolveIds($setFields['tags']) : null,
            'replace'   => array_key_exists('replace', $data) ? $this->normalizeBatchReplace($data['replace']) : null,
            'recycle'   => $this->boolOpFlag($data, 'recycle'),
            'restore'   => $this->boolOpFlag($data, 'restore'),
            'delete'    => $this->boolOpFlag($data, 'delete'),
        ];

        if ($hasFilter) {
            if (!is_array($data['filter']) || ($data['filter'] !== [] && array_is_list($data['filter']))) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $parsed['filter'] = MangaListFilter::fromArray($data['filter']);
        } else {
            $parsed['ids'] = $this->normalizeBatchIds($data['ids']);
            if ($parsed['delete'] && count($parsed['ids']) > self::BATCH_MAX_DELETE) {
                throw new ApiException(ErrorCode::MangaBatchTooMany);
            }
        }

        return $parsed;
    }

    /**
     * @param array<int, int>      $targetIds
     * @param array<string, mixed> $ops
     *
     * @return array{updated: int, skippedIds: array<int, int>}
     */
    private function runBatchOnIds(array $targetIds, array $ops, bool $deleteAnyRecycle): array
    {
        $chunkResult = $this->batchChunkRunner->run(
            $targetIds,
            self::BATCH_CHUNK_SIZE,
            fn (array $chunkIds): array => $this->processBatchChunk($chunkIds, $ops['setFields'], $ops['tagIds'], $ops['replace'], (bool) $ops['recycle'], (bool) $ops['restore'], (bool) $ops['delete'], $deleteAnyRecycle),
        );

        foreach ($chunkResult['deletedRows'] as $row) {
            $this->deleteOwnDiskImages($row);
        }

        if ($chunkResult['updated'] > 0) {
            $this->cacheKey->bumpDomain('manga');
            $this->meiliSyncService->syncMany(MeiliMid::MANGA, $targetIds);
        }

        return ['updated' => $chunkResult['updated'], 'skippedIds' => $chunkResult['skippedIds']];
    }

    /**
     * @param array<int, int>                                                                     $chunkIds
     * @param ?array{columns: array<string, mixed>, hitsRandom: ?array{min: int, max: int}, tags: ?array<int, string>} $setFields
     * @param ?array<int, int>                                                                    $tagIds
     * @param ?array{field: string, search: string, replace: string}                               $replace
     *
     * @return array{updated: int, skipped: array<int, int>, deletedRows: array<int, array<string, mixed>>}
     */
    private function processBatchChunk(
        array $chunkIds,
        ?array $setFields,
        ?array $tagIds,
        ?array $replace,
        bool $doRecycle,
        bool $doRestore,
        bool $doDelete,
        bool $deleteAnyRecycle = false,
    ): array {
        /** @var array{updated: int, skipped: array<int, int>, deletedRows: array<int, array<string, mixed>>} $result */
        $result = DeadlockRetry::run(function () use ($chunkIds, $setFields, $tagIds, $replace, $doRecycle, $doRestore, $doDelete, $deleteAnyRecycle): array {
            return Db::transaction(function () use ($chunkIds, $setFields, $tagIds, $replace, $doRecycle, $doRestore, $doDelete, $deleteAnyRecycle): array {
                if ($doRecycle) {
                    $now        = date('Y-m-d H:i:s');
                    $matchedIds = array_map('intval', Db::name('manga')->whereIn('id', $chunkIds)->whereNull('recycled_at')->order('id', 'asc')->lock(true)->column('id'));
                    if ($matchedIds !== []) {
                        Db::name('manga')->whereIn('id', $matchedIds)->update(['recycled_at' => $now]);
                    }

                    return ['updated' => count($matchedIds), 'skipped' => array_values(array_diff($chunkIds, $matchedIds)), 'deletedRows' => []];
                }
                if ($doRestore) {
                    $matchedIds = array_map('intval', Db::name('manga')->whereIn('id', $chunkIds)->whereNotNull('recycled_at')->order('id', 'asc')->lock(true)->column('id'));
                    if ($matchedIds !== []) {
                        Db::name('manga')->whereIn('id', $matchedIds)->update(['recycled_at' => null]);
                    }

                    return ['updated' => count($matchedIds), 'skipped' => array_values(array_diff($chunkIds, $matchedIds)), 'deletedRows' => []];
                }
                if ($doDelete) {
                    return $this->deleteBatchChunk($chunkIds, $deleteAnyRecycle);
                }

                // 会写 content_tag 的块先按 id 升序锁主表行，防止与
                // MangaService::update() 的加锁顺序相反导致死锁（同 ArtService
                // 既有先例）。
                if ($tagIds !== null) {
                    Db::name('manga')->whereIn('id', $chunkIds)->order('id', 'asc')->lock(true)->select();
                }

                $guaranteed = $setFields !== null && ($setFields['columns'] !== [] || $setFields['hitsRandom'] !== null);

                if ($setFields !== null && $setFields['columns'] !== []) {
                    Db::name('manga')->whereIn('id', $chunkIds)->update($setFields['columns']);
                }
                if ($setFields !== null && $setFields['hitsRandom'] !== null) {
                    $min = $setFields['hitsRandom']['min'];
                    $max = $setFields['hitsRandom']['max'];
                    Db::name('manga')->whereIn('id', $chunkIds)->update([
                        'hits' => Db::raw('FLOOR(' . $min . ' + RAND() * (' . ($max - $min + 1) . '))'),
                    ]);
                }

                $updatedCount = 0;
                $skipped      = [];

                foreach ($chunkIds as $mangaId) {
                    $touched = $guaranteed;

                    if ($tagIds !== null) {
                        $this->tagService->attachIds(self::MID, $mangaId, $tagIds);
                        $touched = true;
                    }
                    if ($replace !== null && $this->applyReplaceToManga($mangaId, $replace)) {
                        $touched = true;
                    }

                    if ($touched) {
                        $updatedCount++;
                    } else {
                        $skipped[] = $mangaId;
                    }
                }

                return ['updated' => $updatedCount, 'skipped' => $skipped, 'deletedRows' => []];
            });
        });

        return $result;
    }

    /**
     * @param array<int, int> $chunkIds
     *
     * @return array{updated: int, skipped: array<int, int>, deletedRows: array<int, array<string, mixed>>}
     */
    private function deleteBatchChunk(array $chunkIds, bool $anyRecycle = false): array
    {
        // ：filter 模式彻底删除照 v10 `delData()` `_recycle=all`，命中的全部行都删（不要求在回收站）。
        $query = Db::name('manga')->whereIn('id', $chunkIds);
        if (!$anyRecycle) {
            $query->whereNotNull('recycled_at');
        }
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $query->order('id', 'asc')->lock(true)->select()->toArray();

        $matchedIds = array_map(static fn (array $row): int => (int) $row['id'], $rows);
        $skipped    = array_values(array_diff($chunkIds, $matchedIds));

        $rows = $this->attachChapterPageUrls($rows);

        foreach ($rows as $row) {
            $mangaId = (int) $row['id'];
            $this->deleteRelatedRows($mangaId);
            Db::name('manga')->where('id', $mangaId)->delete();
        }

        return ['updated' => count($rows), 'skipped' => $skipped, 'deletedRows' => $rows];
    }

    /**
     * @param array{field: string, search: string, replace: string} $replace
     */
    private function applyReplaceToManga(int $mangaId, array $replace): bool
    {
        $field       = $replace['field'];
        $search      = $replace['search'];
        $replacement = $replace['replace'];

        if ($field === 'content') {
            return $this->applyReplaceToContent($mangaId, $search, $replacement);
        }

        $current = (string) Db::name('manga')->where('id', $mangaId)->value($field);
        $new     = str_replace($search, $replacement, $current);

        $maxLength = self::REPLACE_FIELD_MAX_LENGTH[$field] ?? null;
        if ($maxLength === null) {
            throw new ApiException(ErrorCode::InternalError);
        }
        if (mb_strlen($new) > $maxLength || FormatCharGuard::hasDisallowedChar($new)) {
            return false;
        }

        Db::name('manga')->where('id', $mangaId)->update([$field => $new]);

        return true;
    }

    /**
     * `content` 是单篇正文（没有分页/`$$$` 拼接），替换后若净化器会改变
     * 替换结果，该行跳过（同 3A art 的稳定性检查，少了段数一致性这一层，
     * 因为 manga content 没有分页语义）。
     */
    private function applyReplaceToContent(int $mangaId, string $search, string $replacement): bool
    {
        $current = (string) Db::name('manga')->where('id', $mangaId)->value('content');
        $new     = str_replace($search, $replacement, $current);

        if (strlen($new) > self::MAX_CONTENT_BYTES) {
            return false;
        }

        $sanitized = HtmlSanitizer::purify($new);
        if ($sanitized !== $new) {
            return false;
        }

        Db::name('manga')->where('id', $mangaId)->update(['content' => $new]);

        return true;
    }

    /**
     * @return array{columns: array<string, mixed>, hitsRandom: ?array{min: int, max: int}, tags: ?array<int, string>}
     */
    private function normalizeBatchSet(mixed $raw): array
    {
        if (!is_array($raw) || array_is_list($raw)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $allowedKeys = ['level', 'is_locked', 'status', 'type_id', 'points', 'points_detail', 'hits_random', 'tags', 'is_vip', 'age_rating'];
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
        if (array_key_exists('points', $raw)) {
            $columns['points'] = $this->uintInRange($raw['points'], 0, 65535);
        }
        if (array_key_exists('points_detail', $raw)) {
            $columns['points_detail'] = $this->uintInRange($raw['points_detail'], 0, 65535);
        }
        if (array_key_exists('is_vip', $raw)) {
            $columns['is_vip'] = $this->uintInRange($raw['is_vip'], 0, 1);
        }
        if (array_key_exists('age_rating', $raw)) {
            $columns['age_rating'] = $this->uintInRange($raw['age_rating'], 0, 2);
        }
        if (array_key_exists('type_id', $raw)) {
            if (!$this->strictPosInt($raw['type_id'])) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $typeId = (int) $raw['type_id'];
            $type   = Db::name('type')->where('id', $typeId)->find();
            if ($type === null || (int) $type['mid'] !== self::MID) {
                throw new ApiException(ErrorCode::MangaTypeInvalid);
            }
            $columns['type_id']   = $typeId;
            $columns['type_id_1'] = (int) $type['pid'];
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

        $tags = null;
        if (array_key_exists('tags', $raw)) {
            $tags = $this->normalizeNameList($raw['tags'], self::MAX_TAGS);
        }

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
        if (!array_key_exists('field', $raw) || !array_key_exists('search', $raw) || !array_key_exists('replace', $raw)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $field = $raw['field'];
        if (!is_string($field) || !in_array($field, self::REPLACE_FIELDS, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $search = $raw['search'];
        if (!is_string($search) || $search === '' || mb_strlen($search) > 255) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $replace = $raw['replace'];
        if (!is_string($replace) || mb_strlen($replace) > 255) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return ['field' => $field, 'search' => $search, 'replace' => $replace];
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
}
