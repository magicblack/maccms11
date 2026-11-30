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
 * 演员/人物（阶段 4A「演员与角色后台」计划任务 4A-1）：保存（含 i18n/tag/
 * class）、详情、列表、回收站、物理删除、批量。照抄 `ArtService`（阶段 3A）
 * 的骨架与校验风格：Controller 只做「校验形状 → 调本 Service → ApiResponse」，
 * 未知键/`null`/类型混入/上限一律 422。
 *
 * 与 `ArtService` 的差异点（均按计划做法核实过）：
 * - 没有分页正文，`content` 是主表上的普通 HTML 文本字段。
 * - `actor`/`actor_i18n.content` 建表时未声明 `limit`，think-migration 对
 *   `text` 类型的默认列宽是 `TEXT`（65535 字节），不是 `art`/`vod`/`manga`
 *   那样显式声明的 `MEDIUMTEXT`（16777215）——本类的内容长度上限按此调整，
 *   不能照抄 `ArtService::MAX_COMBINED_CONTENT_BYTES`。
 * - `actor`/`role` 两张主表在 `20260910000007_create_actor_topic_website_
 *   live_tables.php` 落地时都没有 `recycled_at` 列（该文件注释明确写着
 *   「以后调整结构请新增 migration，不要改本文件」），阶段 4A 计划要求的
 *   回收站三段式端点（recycle/restore/物理 delete）离不开这一列，已通过
 *   新迁移 `20260912000001_add_recycled_at_to_actor_role.php` 补齐（与
 *   `art`/`vod`/`manga` 同名同语义列一致）。
 * - `tags`/`classes` 复用 `TagService`/`KlassService`，`mid=8`（迁移
 *   16 号「fix_mid_comments」与 `KlassService::ALLOWED_MID` 均已把 8 登记为
 *   演员模块）。
 * - 批量操作（`POST /admin/actors/batch`）范围小于 `ArtService::batch()`：
 *   只支持 `ids` + `set`（`status`/`is_locked`/`level`/`type_id`/
 *   `hits_random`），没有 `filter`/`replace`/`recycle`/`restore`/`delete`
 *   ——回收站三个状态已经各自有独立端点，计划文档「批量项」一节列的字段
 *   集合本身也只覆盖批量字段更新这一种场景，不重新发明 `ArtService` 那套
 *   `filter`+互斥操作的复杂形态。
 */
final class ActorService
{
    use ConcernsStrictIntegers;

    /** `mid=8`：演员模块（`type`/`content_tag`/`content_class` 共用）。 */
    private const MID = 8;

    /** `actor_i18n` 的可译字段白名单（阶段 4A-0，没有 `sub`； 补 v10 `mac_content_lang_fields('actor')` 的其余八项）。 */
    private const I18N_FIELDS = ['name', 'alias', 'blurb', 'content', 'area', 'birth_area', 'starsign', 'school', 'remarks', 'works', 'tag', 'class'];

    /** ：`actor_i18n.remarks` 是 varchar(255)，不是通用的 100。 */
    private const I18N_MAX_LENGTH_OVERRIDES = ['remarks' => 255];

    /** `actor`/`actor_i18n.content` 是 `TEXT`（65535 字节），不是 MEDIUMTEXT。 */
    private const CONTENT_MAX_BYTES = 65535;

    private const ALLOWED_TOP_LEVEL_KEYS = [
        'type_id', 'name', 'en', 'alias', 'sex', 'color', 'pic',
        'blurb', 'remarks', 'area', 'height', 'weight', 'birthday', 'birth_area',
        'blood', 'starsign', 'school', 'works', 'level', 'is_locked', 'letter',
        'tpl', 'jump_url', 'content', 'made_at', 'status', 'tags', 'classes', 'i18n',
    ];

    /** 单行文本字段：键 => 列宽。全部经 trim + `FormatCharGuard`。 */
    private const STRING_FIELDS = [
        'alias'  => 255, 'sex' => 1, 'color' => 6,
        'blurb'  => 255, 'remarks' => 100, 'area' => 20,
        'height' => 10, 'weight' => 10, 'birthday' => 10, 'birth_area' => 20,
        'blood'  => 10, 'starsign' => 10, 'school' => 20, 'works' => 255,
        'tpl'    => 30,
    ];

    /** 非负整数字段：键 => 上限（下限恒为 0）。 */
    private const UINT_FIELDS = ['level' => 9, 'is_locked' => 1];

    private const URL_OR_EMPTY = '/^($|https?:\/\/\S+$|\/(?!\/|\\\\)\S*$)/D';

    private const MAX_TAGS    = 50;
    private const MAX_CLASSES = 20;

    private const ALLOWED_BATCH_KEYS = ['ids', 'set'];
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

        $actorId = DeadlockRetry::run(function () use ($id, $data, $tagIds, $classIds, $uptime): int {
            return Db::transaction(function () use ($id, $data, $tagIds, $classIds, $uptime): int {
                return $this->persist($id, $data, $tagIds, $classIds, $uptime);
            });
        });

        $this->cacheKey->bumpDomain('actor');
        $this->meiliSyncService->syncOne(MeiliMid::ACTOR, $actorId);

        $detail = $this->detail($actorId);
        $this->pageCacheInvalidator->invalidateContent('actor', $actorId, (int) $detail['type_id']);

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
            $existing = Db::name('actor')->where('id', $id)->lock(true)->find();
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

        foreach (self::UINT_FIELDS as $key => $max) {
            $attributes[$key] = $this->mergeUint($data, $existing, $key, $max);
        }

        $attributes['jump_url'] = $this->mergeUrl($data, $existing, 'jump_url', 150);

        $name = $this->mergeGuardedString($data, $existing, 'name', 255);
        if (trim($name) === '') {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $attributes['name'] = $name;

        $attributes['en']      = $this->resolveEn($data, $existing, $name);
        $attributes['letter']  = $this->resolveLetter($data, $existing, $attributes['en']);
        $attributes['content'] = $this->mergeContent($data, $existing);
        $attributes['made_at'] = $this->mergeNullableDatetime($data, $existing, 'made_at');
        // ：照 v10 `Actor.php:438-439`，简介为空时取正文去标签后的前 100 字。
        if (trim($attributes['blurb']) === '') {
            $attributes['blurb'] = mb_substr(trim(strip_tags($attributes['content'])), 0, 100);
        }

        if (array_key_exists('status', $data)) {
            if (!$this->strictUint($data['status']) || (int) $data['status'] > 1) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $attributes['status'] = (int) $data['status'];
        } else {
            $attributes['status'] = $existing === null ? 0 : (int) ($existing['status'] ?? 0);
        }

        $i18n = array_key_exists('i18n', $data) ? $this->i18nRepository->normalize($data['i18n'], self::I18N_FIELDS, self::CONTENT_MAX_BYTES, self::I18N_MAX_LENGTH_OVERRIDES) : [];

        if ($isNew) {
            $attributes['created_at'] = $now;
            $attributes['updated_at'] = $now;
            $actorId                  = (int) Db::name('actor')->insertGetId($attributes);
        } else {
            if ($uptime) {
                $attributes['updated_at'] = $now;
            }
            Db::name('actor')->where('id', $id)->update($attributes);
            $actorId = (int) $id;
        }

        $this->tagService->attachIds(self::MID, $actorId, $tagIds);
        $this->klassService->attachIds(self::MID, $actorId, $classIds);

        $this->i18nRepository->write('actor_i18n', 'actor_id', $actorId, $i18n, $now, self::I18N_FIELDS);

        return $actorId;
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
            throw new ApiException(ErrorCode::ActorTypeInvalid);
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
     * `made_at` 可写（v10 语义为内容创建时间），`null` 表示清空；未提交时
     * 保留原值（新建默认 `null`）。
     *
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
        $row = Db::name('actor')->where('id', $id)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        $tags    = $this->taxonomyReader->tagNames(self::MID, $id);
        $classes = $this->taxonomyReader->classNames(self::MID, $id);

        $i18nRows = Db::name('actor_i18n')->where('actor_id', $id)->select()->toArray();

        return [
            'id'          => (int) $row['id'],
            'type_id'     => (int) $row['type_id'],
            'type_id_1'   => (int) $row['type_id_1'],
            'name'        => (string) $row['name'],
            'en'          => (string) $row['en'],
            'alias'       => (string) $row['alias'],
            'status'      => (int) $row['status'],
            'is_locked'   => (int) $row['is_locked'],
            'letter'      => (string) $row['letter'],
            'sex'         => (string) $row['sex'],
            'color'       => (string) $row['color'],
            'pic'         => (string) $row['pic'],
            'blurb'       => (string) $row['blurb'],
            'remarks'     => (string) $row['remarks'],
            'area'        => (string) $row['area'],
            'height'      => (string) $row['height'],
            'weight'      => (string) $row['weight'],
            'birthday'    => (string) $row['birthday'],
            'birth_area'  => (string) $row['birth_area'],
            'blood'       => (string) $row['blood'],
            'starsign'    => (string) $row['starsign'],
            'school'      => (string) $row['school'],
            'works'       => (string) $row['works'],
            'level'       => (int) $row['level'],
            'hits'        => (int) $row['hits'],
            'hits_day'    => (int) $row['hits_day'],
            'hits_week'   => (int) $row['hits_week'],
            'hits_month'  => (int) $row['hits_month'],
            'score'       => (float) $row['score'],
            'score_all'   => (int) $row['score_all'],
            'score_num'   => (int) $row['score_num'],
            'up'          => (int) $row['up'],
            'down'        => (int) $row['down'],
            'tpl'         => (string) $row['tpl'],
            'jump_url'    => (string) $row['jump_url'],
            'content'     => (string) $row['content'],
            'hits_at'     => $row['hits_at'],
            'made_at'     => $row['made_at'],
            'created_at'  => $row['created_at'],
            'updated_at'  => $row['updated_at'],
            'recycled_at' => $row['recycled_at'],
            'tags'        => $tags,
            'classes'     => $classes,
            'i18n'        => $this->i18nRepository->format($i18nRows, self::I18N_FIELDS),
        ];
    }

    /**
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function list(ActorListFilter $filter, int $page, int $perPage): array
    {
        $query = Db::name('actor');
        $this->applyFilter($query, $filter);

        $total = (clone $query)->count();

        $rows = $query->order('updated_at', 'desc')->order('id', 'desc')
            ->field(['id', 'type_id', 'type_id_1', 'name', 'en', 'status', 'level', 'is_locked', 'pic', 'hits', 'hits_day', 'hits_week', 'hits_month', 'updated_at', 'recycled_at'])
            ->page($page, $perPage)->select()->toArray();

        $items = array_map(static fn (array $row): array => [
            'id'          => (int) $row['id'],
            'type_id'     => (int) $row['type_id'],
            'type_id_1'   => (int) $row['type_id_1'],
            'name'        => (string) $row['name'],
            'en'          => (string) $row['en'],
            'status'      => (int) $row['status'],
            'level'       => (int) $row['level'],
            'is_locked'   => (int) $row['is_locked'],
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
    private function applyFilter(BaseQuery $query, ActorListFilter $filter): void
    {
        if ($filter->recycle) {
            $query->whereNotNull('recycled_at');
        } else {
            $query->whereNull('recycled_at');
        }

        if ($filter->typeId !== null) {
            $query->whereRaw('(type_id = ? OR type_id_1 = ?)', [$filter->typeId, $filter->typeId]);
        }
        if ($filter->status !== null) {
            $query->where('status', $filter->status);
        }
        if ($filter->level !== null) {
            $query->where('level', $filter->level);
        }
        if ($filter->pic !== null) {
            if ($filter->pic === 'empty') {
                $query->where('pic', '');
            } elseif ($filter->pic === 'sync_failed') {
                $table = $query->getTable();
                $query->whereRaw(
                    "EXISTS (SELECT 1 FROM `image_sync_failure` WHERE `image_sync_failure`.mid = ? AND `image_sync_failure`.rid = `{$table}`.id AND `image_sync_failure`.field = 'pic')",
                    [AnnexMid::Actor->value],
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
            [$wdSql, $wdBinds] = ChineseVariants::likeCondition(['name', 'en', 'alias'], $filter->wd);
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
        return $this->recycleBinService->recycle('actor', $ids, 'actor');
    }

    /**
     * @param array<int, int> $ids
     */
    public function restore(array $ids): int
    {
        return $this->recycleBinService->restore('actor', $ids, 'actor');
    }

    /**
     * 物理删除：只允许回收站内的演员，`ids` 中存在未回收的行即 422
     * `actor_not_in_recycle`（整批拒绝）；不存在的 id 忽略。`vod_person` 中
     * 该演员的关联行保留（只把 `actor_id` 置 0，`name` 原文不动），
     * `role.actor_id` 同样置 0（`actor_name` 原文不动）——两张表都不是
     * 「删除关联行」，是「解除关联，原始文本留痕」（计划做法第 4A-1 条）。
     *
     * @param array<int, int> $ids
     */
    public function delete(array $ids): int
    {
        $rows = DeadlockRetry::run(function () use ($ids): array {
            return Db::transaction(function () use ($ids): array {
                /** @var array<int, array<string, mixed>> $rows */
                $rows = Db::name('actor')->whereIn('id', $ids)->lock(true)->select()->toArray();

                foreach ($rows as $row) {
                    if ($row['recycled_at'] === null) {
                        throw new ApiException(ErrorCode::ActorNotInRecycle);
                    }
                }

                foreach ($rows as $row) {
                    $actorId = (int) $row['id'];
                    $this->deleteRelatedRows($actorId);
                    Db::name('actor')->where('id', $actorId)->delete();
                }

                return $rows;
            });
        });

        if ($rows !== []) {
            $this->cacheKey->bumpDomain('actor');
            $this->meiliSyncService->syncMany(MeiliMid::ACTOR, array_map(static fn (array $row): int => (int) $row['id'], $rows));
            $this->pageCacheInvalidator->invalidateContentMany('actor', array_map(
                static fn (array $row): array => ['id' => (int) $row['id'], 'category_id' => (int) $row['type_id']],
                $rows,
            ));
        }

        foreach ($rows as $row) {
            $this->diskImageCleaner->deleteOwnDiskImages([(string) $row['pic']]);
        }

        return count($rows);
    }

    private function deleteRelatedRows(int $actorId): void
    {
        Db::name('actor_i18n')->where('actor_id', $actorId)->delete();
        Db::name('content_tag')->where('mid', self::MID)->where('rid', $actorId)->delete();
        Db::name('content_class')->where('mid', self::MID)->where('rid', $actorId)->delete();
        Db::name('vod_person')->where('actor_id', $actorId)->update(['actor_id' => 0]);
        Db::name('role')->where('actor_id', $actorId)->update(['actor_id' => 0]);
    }

    // ==================================================================
    // 阶段 4A「演员与角色后台」计划：POST /admin/actors/batch。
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
            $this->cacheKey->bumpDomain('actor');
            $this->meiliSyncService->syncMany(MeiliMid::ACTOR, $targetIds);
        }

        return [
            'matched'     => $matched,
            'updated'     => $chunkResult['updated'],
            'skipped'     => $matched - $chunkResult['updated'],
            'skipped_ids' => $chunkResult['skippedIds'],
        ];
    }

    /**
     * @param array<int, int>                                                                     $chunkIds
     * @param array{columns: array<string, mixed>, hitsRandom: ?array{min: int, max: int}}          $setFields
     *
     * @return array{updated: int, skipped: array<int, int>, deletedRows: array<int, array<string, mixed>>}
     */
    private function processBatchChunk(array $chunkIds, array $setFields): array
    {
        /** @var array{updated: int, skipped: array<int, int>, deletedRows: array<int, array<string, mixed>>} $result */
        $result = DeadlockRetry::run(function () use ($chunkIds, $setFields): array {
            return Db::transaction(function () use ($chunkIds, $setFields): array {
                if ($setFields['columns'] !== []) {
                    Db::name('actor')->whereIn('id', $chunkIds)->update($setFields['columns']);
                }
                if ($setFields['hitsRandom'] !== null) {
                    $min = $setFields['hitsRandom']['min'];
                    $max = $setFields['hitsRandom']['max'];
                    Db::name('actor')->whereIn('id', $chunkIds)->update([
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

        // `$raw` 已经在上面排除了空数组的情况——`array_is_list([])` 恒真，
        // 空数组会被上面那行拒绝，走到这里 `$raw` 必然非空，不用再判一次。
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
                throw new ApiException(ErrorCode::ActorTypeInvalid);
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
