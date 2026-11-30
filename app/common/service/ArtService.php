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
use app\common\service\contentbatch\FilterBatchable;
use app\common\service\search\MeiliMid;
use app\common\service\search\MeiliSyncService;
use app\common\util\CacheKey;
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
use think\db\BaseQuery;
use think\facade\Db;

/**
 * 文章/小说核心（阶段 3A「文章核心」计划）：保存（含分页正文、i18n）、
 * 详情、列表、回收站、物理删除、批量。
 *
 * Controller 只做「校验形状 → 调本 Service → ApiResponse」；本类负责全部
 * 业务规则：严格入参校验（未知键/`null`/类型混入/上限一律 422）、派生字段
 * （`en`/`letter`/`blurb`/`type_id_1`）、单事务内主表落库（分页正文按
 * `$$$` 拼接进 `title`/`note`/`content` 三列）、回收站限制、物理删除时清理
 * 关联数据与本站图片。
 *
 * art 没有审核规则与定时发布（v10 art 只有回收站，`status` 只是 0/1 的
 * 开关），批量分块循环与字段替换校验比 `VodService` 简单得多（没有
 * `remove_play_flag`/`remove_down_flag`/url 替换），按阶段 3A 计划做法
 * 第 0 节的决定，这部分不复用 `VodService::processBatchChunk()`/
 * `applyReplaceToVod()`，自行实现一份更简单的等价逻辑。
 */
final class ArtService implements FilterBatchable
{
    use ConcernsStrictIntegers;

    /** `art_i18n` 的可译字段。 */
    private const I18N_FIELDS = ['name', 'sub', 'blurb', 'remarks', 'content', 'tag', 'class'];

    /** `art_i18n` 落库列：另加  按页的 title/note（只经 `i18n.<lang>.pages` 写入，不能单独提交）。 */
    private const I18N_STORED_FIELDS = [...self::I18N_FIELDS, 'title', 'note'];

    /** `mid=2`：文章模块（`type`/`content_tag`/`content_class` 共用）。 */
    private const MID = 2;

    /** `PUT`/`POST` 顶层允许的键——统计字段（hits/up/down/score 等）与服务端
     * 派生字段（`type_id_1`/`recycled_at`/`created_at`/`updated_at`）不在
     * 其中，出现即 422（未知键）。 */
    private const ALLOWED_TOP_LEVEL_KEYS = [
        'type_id', 'group_id', 'name', 'sub', 'en', 'letter', 'color',
        'source_name', 'author', 'pic', 'pic_thumb', 'pic_slide', 'pic_screenshot',
        'blurb', 'remarks', 'jump_url', 'tpl', 'level', 'is_locked',
        'points', 'points_detail', 'pwd', 'pwd_url', 'status',
        'pages', 'tags', 'classes', 'i18n',
        // ：关联内容（v10 `*_rel_*`），见 ContentRelationService。
        'relations',
    ];

    /** 单行文本字段：键 => 列宽。全部经 trim + `FormatCharGuard`。 */
    private const STRING_FIELDS = [
        'sub'     => 255, 'color' => 6, 'source_name' => 30, 'author' => 30,
        'pic'     => 1024, 'pic_thumb' => 1024, 'pic_slide' => 1024,
        'remarks' => 100, 'tpl' => 30, 'pwd' => 10, 'pwd_url' => 255,
    ];

    /** 非负整数字段：键 => 上限（下限恒为 0）。 */
    private const UINT_FIELDS = [
        'group_id' => 65535, 'level' => 9, 'is_locked' => 1,
        'points'   => 65535, 'points_detail' => 65535,
    ];

    private const URL_OR_EMPTY = '/^($|https?:\/\/\S+$|\/(?!\/|\\\\)\S*$)/D';

    /**
     * `pic`/`pic_thumb`/`pic_slide`/`pwd_url` 非空时过协议白名单（只允许
     * `http`/`https`，或不带协议头的相对/协议相对地址），拦截
     * `javascript:` 等危险协议——只在本次请求显式提交了这个键时才校验
     * （未提交时沿用库里原值，不重新校验，同 `VodService` 既有先例）。
     *
     * @var array<int, string>
     */
    private const GENERIC_URL_KEYS = ['pic', 'pic_thumb', 'pic_slide', 'pwd_url'];

    private const MAX_TAGS        = 50;
    private const MAX_CLASSES     = 20;
    private const MAX_SCREENSHOTS = 50;

    private const MAX_PAGES                  = 500;
    private const MAX_PAGE_TITLE_LENGTH      = 255;
    private const MAX_PAGE_NOTE_LENGTH       = 1000;
    private const MAX_PAGE_CONTENT_BYTES     = 1048576; // 单页 ≤ 1MB（净化前原始字节）
    private const MAX_COMBINED_CONTENT_BYTES = 16777215; // MEDIUMTEXT 上限

    private const ALLOWED_BATCH_KEYS = ['ids', 'filter', 'set', 'replace', 'recycle', 'restore', 'delete'];

    private const BATCH_CHUNK_SIZE = 1000;
    private const BATCH_MAX_DELETE = 1000;

    /** `replace` 操作允许的字段白名单（主表列 + `content` 虚拟字段，作用于分页正文的 content 列）。 */
    private const REPLACE_FIELDS = [
        'name', 'sub', 'en', 'remarks', 'blurb', 'author', 'source_name',
        'pic', 'pic_thumb', 'pic_slide', 'jump_url', 'content',
    ];

    /** `replace` 操作的主表列字段 => 列宽（`content` 不是普通主表列，单独处理）。 */
    private const REPLACE_FIELD_MAX_LENGTH = [
        'name'   => 255, 'sub' => 255, 'en' => 255, 'remarks' => 100, 'blurb' => 255,
        'author' => 30, 'source_name' => 30,
        'pic'    => 1024, 'pic_thumb' => 1024, 'pic_slide' => 1024, 'jump_url' => 150,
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
        $relations = array_key_exists('relations', $data) ? $this->contentRelationService->normalize($data['relations'], [1, 2]) : null;
        unset($data['relations']);

        $artId = DeadlockRetry::run(function () use ($id, $data, $tagIds, $classIds, $uptime, $relations): int {
            return Db::transaction(function () use ($id, $data, $tagIds, $classIds, $uptime, $relations): int {
                $artId = $this->persist($id, $data, $tagIds, $classIds, $uptime);
                if ($relations !== null) {
                    $this->contentRelationService->write(self::MID, $artId, $relations);
                }

                return $artId;
            });
        });

        $this->cacheKey->bumpDomain('art');
        $this->meiliSyncService->syncOne(MeiliMid::ART, $artId);

        $detail = $this->detail($artId);
        $this->pageCacheInvalidator->invalidateContent('art', $artId, (int) $detail['type_id']);

        return $detail;
    }

    /**
     * 单事务内完成：锁主表行 → 合并/校验全部字段 → 写主表 → 写
     * `content_tag`/`content_class` → upsert/删除 `art_i18n`。
     *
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
            $existing = Db::name('art')->where('id', $id)->lock(true)->find();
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
            throw new ApiException(ErrorCode::ValidationFailed, field: 'name');
        }
        $attributes['name'] = $name;

        // ：PUT 是整体替换，`pages` 必填（至少 1 页）；缺省 / 为空时带 `field=pages`。
        // 超过 MAX_PAGES 由 normalizePages() 在展开前拒绝，同样带 `field=pages`。
        $pages = array_key_exists('pages', $data) ? $this->normalizePages($data['pages']) : [];
        if (count($pages) < 1) {
            throw new ApiException(ErrorCode::ValidationFailed, field: 'pages');
        }

        $titleJoined   = implode('$$$', array_column($pages, 'title'));
        $noteJoined    = implode('$$$', array_column($pages, 'note'));
        $contentJoined = implode('$$$', array_column($pages, 'content'));

        if (strlen($titleJoined) + strlen($noteJoined) + strlen($contentJoined) > self::MAX_COMBINED_CONTENT_BYTES) {
            throw new ApiException(ErrorCode::ArtContentTooLarge);
        }

        $attributes['title']   = $titleJoined;
        $attributes['note']    = $noteJoined;
        $attributes['content'] = $contentJoined;

        $attributes['en']     = $this->resolveEn($data, $existing, $name);
        $attributes['letter'] = $this->resolveLetter($data, $existing, $attributes['en']);
        $attributes['blurb']  = $this->resolveBlurb($data, $existing, array_column($pages, 'content'));

        if (array_key_exists('status', $data)) {
            if (!$this->strictUint($data['status']) || (int) $data['status'] > 1) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $attributes['status'] = (int) $data['status'];
        } else {
            $attributes['status'] = $existing === null ? 0 : (int) ($existing['status'] ?? 0);
        }

        $i18n = array_key_exists('i18n', $data) ? $this->normalizeI18n($data['i18n']) : [];

        if ($isNew) {
            $attributes['created_at'] = $now;
            $attributes['updated_at'] = $now;
            $artId                    = (int) Db::name('art')->insertGetId($attributes);
        } else {
            if ($uptime) {
                $attributes['updated_at'] = $now;
            }
            Db::name('art')->where('id', $id)->update($attributes);
            $artId = (int) $id;
        }

        $this->tagService->attachIds(self::MID, $artId, $tagIds);
        $this->klassService->attachIds(self::MID, $artId, $classIds);

        $this->i18nRepository->write('art_i18n', 'art_id', $artId, $i18n, $now, self::I18N_STORED_FIELDS);

        return $artId;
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
            throw new ApiException(ErrorCode::ArtTypeInvalid);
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
     * @param array<int, string>        $pageContents 已净化的各页 `content`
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
     * @return array<int, array{title: string, note: string, content: string}>
     */
    private function normalizePages(mixed $raw): array
    {
        // ：所有 pages 相关的校验失败都带 `field=pages`，调用方不必逐个字段试。
        if (!is_array($raw) || !array_is_list($raw)) {
            throw new ApiException(ErrorCode::ValidationFailed, field: 'pages');
        }
        if (count($raw) > self::MAX_PAGES) {
            throw new ApiException(ErrorCode::ValidationFailed, field: 'pages');
        }

        // 两遍处理：第一遍只做结构/长度校验并累加"净化前"的原始字节数——命中
        // 组合上限（16777215 字节）时在这一遍就直接拒绝，不对任何一页调用
        // HtmlSanitizer::purify()。净化只会剥标签、不会显著增大字节数，所以
        // 用净化前的原始字节数做上限判定是安全的保守估计；这样处理一次刻意
        // 构造的超限提交（比如 16 页每页 1MB）时不需要真的把将近 16MB 的 HTML
        // 都跑一遍 HTMLPurifier（每次 new HTMLPurifier() 都要建一份完整的
        // doctype/属性定义，比原始字符串本身占用大得多），只有真正在组合
        // 上限之内的提交才会进入第二遍净化。
        $normalized  = [];
        $combinedRaw = 0;
        foreach ($raw as $entry) {
            if (!is_array($entry) || array_is_list($entry)) {
                throw new ApiException(ErrorCode::ValidationFailed, field: 'pages');
            }
            foreach (array_keys($entry) as $key) {
                if (!in_array($key, ['title', 'note', 'content'], true)) {
                    throw new ApiException(ErrorCode::ValidationFailed, field: 'pages');
                }
            }
            foreach (['title', 'note', 'content'] as $key) {
                if (!array_key_exists($key, $entry) || !is_string($entry[$key])) {
                    throw new ApiException(ErrorCode::ValidationFailed, field: 'pages');
                }
                if (str_contains($entry[$key], '$$$')) {
                    throw new ApiException(ErrorCode::ValidationFailed, field: 'pages');
                }
            }

            $title = trim($entry['title']);
            if (mb_strlen($title) > self::MAX_PAGE_TITLE_LENGTH || FormatCharGuard::hasDisallowedChar($title)) {
                throw new ApiException(ErrorCode::ValidationFailed, field: 'pages');
            }

            $note = trim($entry['note']);
            if (mb_strlen($note) > self::MAX_PAGE_NOTE_LENGTH || FormatCharGuard::hasDisallowedChar($note)) {
                throw new ApiException(ErrorCode::ValidationFailed, field: 'pages');
            }

            $content = $entry['content'];
            if (strlen($content) > self::MAX_PAGE_CONTENT_BYTES) {
                throw new ApiException(ErrorCode::ValidationFailed, field: 'pages');
            }

            $combinedRaw += strlen($title) + strlen($note) + strlen($content);
            if ($combinedRaw > self::MAX_COMBINED_CONTENT_BYTES) {
                throw new ApiException(ErrorCode::ArtContentTooLarge);
            }

            $normalized[] = ['title' => $title, 'note' => $note, 'content' => $content];
        }

        $pages = [];
        foreach ($normalized as $entry) {
            $pages[] = [
                'title' => $entry['title'],
                'note'  => $entry['note'],
                // ：正文图片 `<upload.protocol>:` 存为 `mac:`（v10 `Art.php:537`，逐页做，结果同对拼好的整串做）
                'content' => ContentProtocol::imgSrcToMac(HtmlSanitizer::purify($entry['content']), ImageProtocol::fromConfig($this->configService)),
            ];
        }

        return $pages;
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
     * 详情：含分页正文与 i18n；回收站内也可读（GET）。
     *
     * @return array<string, mixed>
     */
    public function detail(int $id): array
    {
        $row = Db::name('art')->where('id', $id)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        $tags    = $this->taxonomyReader->tagNames(self::MID, $id);
        $classes = $this->taxonomyReader->classNames(self::MID, $id);

        $i18nRows = Db::name('art_i18n')->where('art_id', $id)->select()->toArray();

        return [
            'id'             => (int) $row['id'],
            'type_id'        => (int) $row['type_id'],
            'type_id_1'      => (int) $row['type_id_1'],
            'group_id'       => (int) $row['group_id'],
            'name'           => (string) $row['name'],
            'sub'            => (string) $row['sub'],
            'en'             => (string) $row['en'],
            'status'         => (int) $row['status'],
            'letter'         => (string) $row['letter'],
            'color'          => (string) $row['color'],
            'source_name'    => (string) $row['source_name'],
            'author'         => (string) $row['author'],
            'pic'            => (string) $row['pic'],
            'pic_thumb'      => (string) $row['pic_thumb'],
            'pic_slide'      => (string) $row['pic_slide'],
            'pic_screenshot' => PlayListCodec::screenshotItems($row['pic_screenshot']),
            'blurb'          => (string) $row['blurb'],
            'remarks'        => (string) $row['remarks'],
            'jump_url'       => (string) $row['jump_url'],
            'tpl'            => (string) $row['tpl'],
            'level'          => (int) $row['level'],
            'is_locked'      => (int) $row['is_locked'],
            'points'         => (int) $row['points'],
            'points_detail'  => (int) $row['points_detail'],
            'pwd'            => (string) $row['pwd'],
            'pwd_url'        => (string) $row['pwd_url'],
            'recycled_at'    => $row['recycled_at'],
            'created_at'     => $row['created_at'],
            'updated_at'     => $row['updated_at'],
            'pages'          => self::splitPages((string) $row['title'], (string) $row['note'], (string) $row['content']),
            'tags'           => $tags,
            'classes'        => $classes,
            'relations'      => $this->contentRelationService->read(self::MID, $id),
            'i18n'           => $this->formatI18n($i18nRows),
        ];
    }

    /**
     * 译文入参：`i18n.<lang>.pages` 是按页的 `{title, note, content}`，校验同主表 `pages`，落库时三者各自
     * `$$$` 拼接（v10 `admin/controller/Art.php:294-298`）；与单页写法 `content` 互斥。不带 `pages` 时 `content` 是单页、
     * 不得含 `$$$`，title/note 置空（整条语言译文替换，同 `ContentI18nRepository::write()`）。
     *
     * @return array<string, array<string, string>|null>
     */
    private function normalizeI18n(mixed $raw): array
    {
        $pagesByLang = [];
        if (is_array($raw) && !array_is_list($raw)) {
            foreach ($raw as $lang => $entry) {
                if (!is_array($entry) || !array_key_exists('pages', $entry)) {
                    continue;
                }
                if (array_key_exists('content', $entry)) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }
                $pages = $this->normalizePages($entry['pages']);
                if ($pages === []) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }
                $pagesByLang[$lang] = $pages;
                unset($raw[$lang]['pages']);
                // 只提交了 pages 时去掉后是空数组，`normalize()` 会把 `[]` 当成列表拒掉；content 下面会被各页正文拼接串覆盖。
                if ($raw[$lang] === []) {
                    $raw[$lang] = ['content' => ''];
                }
            }
        }

        $i18n = $this->i18nRepository->normalize($raw, self::I18N_FIELDS);
        foreach ($i18n as $lang => $fields) {
            // ：语言值为 null 是显式删除。
            if ($fields === null) {
                continue;
            }
            $pages = $pagesByLang[$lang] ?? null;
            if ($pages === null) {
                if (str_contains($fields['content'], '$$$')) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }
                $i18n[$lang] = [...$fields, 'title' => '', 'note' => ''];

                continue;
            }
            $i18n[$lang] = [
                ...$fields,
                'title'   => implode('$$$', array_column($pages, 'title')),
                'note'    => implode('$$$', array_column($pages, 'note')),
                'content' => implode('$$$', array_column($pages, 'content')),
            ];
        }

        return $i18n;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<string, array<string, mixed>>
     */
    private function formatI18n(array $rows): array
    {
        $result = [];
        foreach ($this->i18nRepository->format($rows, self::I18N_STORED_FIELDS) as $lang => $entry) {
            $entry['pages'] = self::splitPages($entry['title'], $entry['note'], $entry['content']);
            unset($entry['title'], $entry['note']);
            $result[$lang] = $entry;
        }

        return $result;
    }

    /**
     * @return array<int, array{title: string, note: string, content: string}>
     */
    private static function splitPages(string $title, string $note, string $content): array
    {
        $titles   = $title   === '' ? [] : explode('$$$', $title);
        $notes    = $note    === '' ? [] : explode('$$$', $note);
        $contents = $content === '' ? [] : explode('$$$', $content);

        $count = max(count($titles), count($notes), count($contents));

        $pages = [];
        for ($i = 0; $i < $count; $i++) {
            $pages[] = [
                'title'   => $titles[$i]   ?? '',
                'note'    => $notes[$i]    ?? '',
                'content' => $contents[$i] ?? '',
            ];
        }

        return $pages;
    }

    /**
     * 批量导出取数：与 `list()` / 批量操作共用同一份 {@see self::applyFilter()}，按 id 倒序（v10 `base_export` 按 `<表>_id desc`），
     * 用 id 游标分块（`$beforeId` 为上一块最后一个 id，`null` 从头取），导出端分块读、分块写，不把全部行读进内存。
     * 返回 v11 主表行（含全部列），v10 列名换算由 `LegacyContentRows` 负责。
     *
     * @return array<int, array<string, mixed>>
     */
    public function exportRows(ArtListFilter $filter, ?int $beforeId, int $limit): array
    {
        $query = Db::name('art');
        $this->applyFilter($query, $filter);
        if ($beforeId !== null) {
            $query->where('id', '<', $beforeId);
        }

        return $query->order('id', 'desc')->limit($limit)->select()->toArray();
    }

    /**
     * 文章列表：筛选（`$filter`）+ 排序（`$order`/`$repeat`）+ 分页。筛选条件
     * 构建复用 `applyFilter()`（与 `batch()` 共用）。列表不取出 `content`
     * 全文，`page_count` 由 SQL 端按 `$$$` 段数计算（无 N+1）。
     *
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function list(ArtListFilter $filter, int $page, int $perPage, string $order, bool $repeat): array
    {
        $query = Db::name('art');
        $this->applyFilter($query, $filter);

        if ($repeat) {
            $artTable = $query->getTable();
            $query->whereRaw("name IN (SELECT name FROM `{$artTable}` WHERE recycled_at IS NULL GROUP BY name HAVING COUNT(*) > 1)");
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

        $pageCountExpr = "CASE WHEN content IS NULL OR content = '' THEN 0 ELSE (CHAR_LENGTH(content) - CHAR_LENGTH(REPLACE(content, '\$\$\$', ''))) / 3 + 1 END AS page_count";

        // Db::name() 的声明返回类型是 think\db\BaseQuery（无 fieldRaw()），实际运行时
        // 是 think\db\Query；同 TagService::recount() 的处理，用 @var 显式标注给
        // PHPStan，不改变运行时行为。
        // ：先按排序取当前页 id 再取行，`page_count` 对 `content` 的 REPLACE 只算这一页（原先在排序前对全部命中行都算一遍）。
        $rows = DeferredPage::rows($query, $page, $perPage, static function (array $ids) use ($pageCountExpr): array {
            /** @var \think\db\Query $byId */
            $byId = Db::name('art');

            return $byId->field([
                'id', 'type_id', 'type_id_1', 'name', 'sub', 'status', 'level', 'is_locked',
                'pic', 'author', 'hits', 'hits_day', 'hits_week', 'hits_month', 'score', 'updated_at', 'recycled_at',
                'check_state', 'check_reason', 'check_time',
            ])->fieldRaw($pageCountExpr)->whereIn('id', $ids)->select()->toArray();
        });

        // ：照 v10 `Art.php:72` 列表每行附 AI SEO 状态（当前页一次查询）。
        $seoStatus = SeoAiStatusReader::forIds(2, array_map(static fn (array $row): int => (int) $row['id'], $rows));

        $items = array_map(static fn (array $row): array => [
            'id'            => (int) $row['id'],
            'type_id'       => (int) $row['type_id'],
            'type_id_1'     => (int) $row['type_id_1'],
            'name'          => (string) $row['name'],
            'sub'           => (string) $row['sub'],
            'status'        => (int) $row['status'],
            'level'         => (int) $row['level'],
            'is_locked'     => (int) $row['is_locked'],
            'pic'           => (string) $row['pic'],
            'author'        => (string) $row['author'],
            'hits'          => (int) $row['hits'],
            'hits_day'      => (int) $row['hits_day'],
            'hits_week'     => (int) $row['hits_week'],
            'hits_month'    => (int) $row['hits_month'],
            'score'         => (float) $row['score'],
            'page_count'    => (int) $row['page_count'],
            'updated_at'    => $row['updated_at'],
            'recycled_at'   => $row['recycled_at'],
            'seo_ai_status' => $seoStatus[(int) $row['id']] ?? SeoAiStatusReader::STATUS_NONE,
            'check_state'   => (int) ($row['check_state'] ?? 0),
            'check_reason'  => (string) ($row['check_reason'] ?? ''),
            'check_time'    => (int) ($row['check_time'] ?? 0),
        ], $rows);

        return ['items' => $items, 'total' => $total];
    }

    /**
     * 筛选条件构建的唯一实现：`list()` 与 `batch()` 都调用这一个方法。只构建
     * WHERE 条件；排序（`order`/`repeat`）是列表独有的展示关注点，不在这里
     * 处理。
     */
    /**
     * @param bool $batchScope     批量口径：分类只按 `type_id` 精确匹配（v10 batch 筛选），列表页仍含子分类
     * @param bool $ignoreRecycle 彻底删除命中全部行（v10 `delData()` `_recycle=all`）
     */
    private function applyFilter(BaseQuery $query, ArtListFilter $filter, bool $batchScope = false, bool $ignoreRecycle = false): void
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
        if ($filter->pic !== null) {
            if ($filter->pic === 'empty') {
                $query->where('pic', '');
            } elseif ($filter->pic === 'sync_failed') {
                $table = $query->getTable();
                $query->whereRaw(
                    "EXISTS (SELECT 1 FROM `image_sync_failure` WHERE `image_sync_failure`.mid = ? AND `image_sync_failure`.rid = `{$table}`.id AND `image_sync_failure`.field = 'pic')",
                    [AnnexMid::Art->value],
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
            $like = '%' . self::escapeLike($filter->wd) . '%';
            $query->whereRaw('(name LIKE ? OR sub LIKE ? OR author LIKE ?)', [$like, $like, $like]);
        }
    }

    /**
     * `LIKE` 通配符转义（`\`/`%`/`_`），配合 MySQL 默认转义字符 `\`（不需要
     * 显式 `ESCAPE` 子句）。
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
        return $this->recycleBinService->recycle('art', $ids, 'art');
    }

    /**
     * @param array<int, int> $ids
     */
    public function restore(array $ids): int
    {
        return $this->recycleBinService->restore('art', $ids, 'art');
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
            'art',
            $retain,
            fn (array $ids): int => $this->recycle($ids),
            fn (array $ids): int => $this->delete($ids),
        );
    }

    /**
     * 物理删除：只允许回收站内的文章，`ids` 中存在未回收的行即 422
     * `art_not_in_recycle`（整批拒绝，不做"能删的先删"）；不存在的 id 忽略。
     * 提交后对本站默认磁盘图片调用 `Filesystem::delete()`（失败只记
     * warning，不回滚）。
     *
     * @param array<int, int> $ids
     */
    public function delete(array $ids): int
    {
        $rows = DeadlockRetry::run(function () use ($ids): array {
            return Db::transaction(function () use ($ids): array {
                /** @var array<int, array<string, mixed>> $rows */
                $rows = Db::name('art')->whereIn('id', $ids)->lock(true)->select()->toArray();

                foreach ($rows as $row) {
                    if ($row['recycled_at'] === null) {
                        throw new ApiException(ErrorCode::ArtNotInRecycle);
                    }
                }

                foreach ($rows as $row) {
                    $artId = (int) $row['id'];
                    $this->deleteRelatedRows($artId);
                    Db::name('art')->where('id', $artId)->delete();
                }

                return $rows;
            });
        });

        if ($rows !== []) {
            $this->cacheKey->bumpDomain('art');
            $this->meiliSyncService->syncMany(MeiliMid::ART, array_map(static fn (array $row): int => (int) $row['id'], $rows));
            $this->pageCacheInvalidator->invalidateContentMany('art', array_map(
                static fn (array $row): array => ['id' => (int) $row['id'], 'category_id' => (int) $row['type_id']],
                $rows,
            ));
        }

        foreach ($rows as $row) {
            $this->deleteOwnDiskImages($row);
        }

        return count($rows);
    }

    private function deleteRelatedRows(int $artId): void
    {
        Db::name('art_i18n')->where('art_id', $artId)->delete();
        Db::name('content_tag')->where('mid', self::MID)->where('rid', $artId)->delete();
        Db::name('content_class')->where('mid', self::MID)->where('rid', $artId)->delete();
        Db::name('content_relation')->where('src_mid', self::MID)->where('src_id', $artId)->delete();
        Db::name('content_relation')->where('dst_mid', self::MID)->where('dst_id', $artId)->delete();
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
        ];
        if ($row['pic_screenshot'] !== null) {
            $urls = [...$urls, ...PlayListCodec::screenshotUrls(PlayListCodec::screenshotItems($row['pic_screenshot']))];
        }

        $this->diskImageCleaner->deleteOwnDiskImages(array_unique($urls));
    }

    // ==================================================================
    // 阶段 3A「文章核心」计划：POST /admin/arts/batch。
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
            $rows = Db::name('art')->whereIn('id', $targetIds)->field(['id', 'recycled_at'])->select()->toArray();
            foreach ($rows as $row) {
                if ($row['recycled_at'] === null) {
                    throw new ApiException(ErrorCode::ArtNotInRecycle);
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
            throw new ApiException(ErrorCode::ArtBatchTargetInvalid);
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
            throw new ApiException(ErrorCode::ArtBatchTargetInvalid);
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
        /** @var ArtListFilter $filter */
        $filter = $ops['filter'];
        $query  = Db::name('art');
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
            throw new ApiException(ErrorCode::ArtBatchTargetInvalid);
        }

        $ops = array_values(array_diff(array_intersect(self::ALLOWED_BATCH_KEYS, array_keys($data)), ['ids', 'filter']));
        if ($ops === []) {
            throw new ApiException(ErrorCode::ArtBatchOpRequired);
        }
        $exclusive = array_intersect(['recycle', 'restore', 'delete'], $ops);
        if (count($exclusive) > 1 || (count($exclusive) === 1 && count($ops) > 1)) {
            throw new ApiException(ErrorCode::ArtBatchOpConflict);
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
            $parsed['filter'] = ArtListFilter::fromArray($data['filter']);
        } else {
            $parsed['ids'] = $this->normalizeBatchIds($data['ids']);
            if ($parsed['delete'] && count($parsed['ids']) > self::BATCH_MAX_DELETE) {
                throw new ApiException(ErrorCode::ArtBatchTooMany);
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
            $this->cacheKey->bumpDomain('art');
            $this->meiliSyncService->syncMany(MeiliMid::ART, $targetIds);
        }

        return ['updated' => $chunkResult['updated'], 'skippedIds' => $chunkResult['skippedIds']];
    }

    /**
     * @param array<int, int>                                                                    $chunkIds
     * @param ?array{columns: array<string, mixed>, hitsRandom: ?array{min: int, max: int}, tags: ?array<int, string>} $setFields
     * @param ?array<int, int>                                                                   $tagIds
     * @param ?array{field: string, search: string, replace: string}                              $replace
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
                    $matchedIds = array_map('intval', Db::name('art')->whereIn('id', $chunkIds)->whereNull('recycled_at')->order('id', 'asc')->lock(true)->column('id'));
                    if ($matchedIds !== []) {
                        Db::name('art')->whereIn('id', $matchedIds)->update(['recycled_at' => $now]);
                    }

                    return ['updated' => count($matchedIds), 'skipped' => array_values(array_diff($chunkIds, $matchedIds)), 'deletedRows' => []];
                }
                if ($doRestore) {
                    $matchedIds = array_map('intval', Db::name('art')->whereIn('id', $chunkIds)->whereNotNull('recycled_at')->order('id', 'asc')->lock(true)->column('id'));
                    if ($matchedIds !== []) {
                        Db::name('art')->whereIn('id', $matchedIds)->update(['recycled_at' => null]);
                    }

                    return ['updated' => count($matchedIds), 'skipped' => array_values(array_diff($chunkIds, $matchedIds)), 'deletedRows' => []];
                }
                if ($doDelete) {
                    return $this->deleteBatchChunk($chunkIds, $deleteAnyRecycle);
                }

                // 会写 content_tag 的块先按 id 升序锁主表行，防止与
                // ArtService::update() 的加锁顺序相反导致死锁（同 VodService
                // 既有先例）。
                if ($tagIds !== null) {
                    Db::name('art')->whereIn('id', $chunkIds)->order('id', 'asc')->lock(true)->select();
                }

                $guaranteed = $setFields !== null && ($setFields['columns'] !== [] || $setFields['hitsRandom'] !== null);

                if ($setFields !== null && $setFields['columns'] !== []) {
                    Db::name('art')->whereIn('id', $chunkIds)->update($setFields['columns']);
                }
                if ($setFields !== null && $setFields['hitsRandom'] !== null) {
                    $min = $setFields['hitsRandom']['min'];
                    $max = $setFields['hitsRandom']['max'];
                    Db::name('art')->whereIn('id', $chunkIds)->update([
                        'hits' => Db::raw('FLOOR(' . $min . ' + RAND() * (' . ($max - $min + 1) . '))'),
                    ]);
                }

                $updatedCount = 0;
                $skipped      = [];

                foreach ($chunkIds as $artId) {
                    $touched = $guaranteed;

                    if ($tagIds !== null) {
                        $this->tagService->attachIds(self::MID, $artId, $tagIds);
                        $touched = true;
                    }
                    if ($replace !== null && $this->applyReplaceToArt($artId, $replace)) {
                        $touched = true;
                    }

                    if ($touched) {
                        $updatedCount++;
                    } else {
                        $skipped[] = $artId;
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
        $query = Db::name('art')->whereIn('id', $chunkIds);
        if (!$anyRecycle) {
            $query->whereNotNull('recycled_at');
        }
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $query->order('id', 'asc')->lock(true)->select()->toArray();

        $matchedIds = array_map(static fn (array $row): int => (int) $row['id'], $rows);
        $skipped    = array_values(array_diff($chunkIds, $matchedIds));

        foreach ($rows as $row) {
            $artId = (int) $row['id'];
            $this->deleteRelatedRows($artId);
            Db::name('art')->where('id', $artId)->delete();
        }

        return ['updated' => count($rows), 'skipped' => $skipped, 'deletedRows' => $rows];
    }

    /**
     * @param array{field: string, search: string, replace: string} $replace
     */
    private function applyReplaceToArt(int $artId, array $replace): bool
    {
        $field       = $replace['field'];
        $search      = $replace['search'];
        $replacement = $replace['replace'];

        if ($field === 'content') {
            return $this->applyReplaceToContent($artId, $search, $replacement);
        }

        $current = (string) Db::name('art')->where('id', $artId)->value($field);
        $new     = str_replace($search, $replacement, $current);

        $maxLength = self::REPLACE_FIELD_MAX_LENGTH[$field] ?? null;
        if ($maxLength === null) {
            throw new ApiException(ErrorCode::InternalError);
        }
        if (mb_strlen($new) > $maxLength || FormatCharGuard::hasDisallowedChar($new)) {
            return false;
        }

        // 独立审核决议同 VodService：name 被替换后 en/letter 不重新派生。
        Db::name('art')->where('id', $artId)->update([$field => $new]);

        return true;
    }

    /**
     * `content` 作用于分页正文三列中的 content 那一列整体：替换后若段数
     * （`$$$` 个数）发生变化，或按页重新过 `HtmlSanitizer` 后结果与替换结果
     * 不同，本次替换跳过（阶段 3A 计划做法第 4 条）。
     */
    private function applyReplaceToContent(int $artId, string $search, string $replacement): bool
    {
        $current = (string) Db::name('art')->where('id', $artId)->value('content');
        $new     = str_replace($search, $replacement, $current);

        if (strlen($new) > self::MAX_COMBINED_CONTENT_BYTES) {
            return false;
        }

        $oldSegments = $current === '' ? [] : explode('$$$', $current);
        $newSegments = $new     === '' ? [] : explode('$$$', $new);
        if (count($oldSegments) !== count($newSegments)) {
            return false;
        }

        $sanitizedSegments = array_map(static fn (string $segment): string => HtmlSanitizer::purify($segment), $newSegments);
        $sanitized         = implode('$$$', $sanitizedSegments);
        if ($sanitized !== $new) {
            return false;
        }

        Db::name('art')->where('id', $artId)->update(['content' => $new]);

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

        $allowedKeys = ['level', 'is_locked', 'status', 'type_id', 'points', 'points_detail', 'hits_random', 'tags'];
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
        if (array_key_exists('type_id', $raw)) {
            if (!$this->strictPosInt($raw['type_id'])) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $typeId = (int) $raw['type_id'];
            $type   = Db::name('type')->where('id', $typeId)->find();
            if ($type === null || (int) $type['mid'] !== self::MID) {
                throw new ApiException(ErrorCode::ArtTypeInvalid);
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
