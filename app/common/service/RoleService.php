<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\AnnexMid;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\content\BatchChunkRunner;
use app\common\service\content\ContentI18nRepository;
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
 * 影视角色（阶段 4A「演员与角色后台」计划任务 4A-2，注意不是后台权限角色）：
 * 保存（含 i18n）、详情、列表、回收站、物理删除、批量。骨架与校验风格照抄
 * `ActorService`/`ArtService`，与 `ActorService` 的差异点：
 *
 * - 没有分类/标签/扩展分类（v10 本来没有），`type_id`/`tags`/`classes` 不在
 *   允许键集合内，传入即 422（未知键）。
 * - `vod_id` 必填且所属影片必须存在；`actor_id` 可空（`0`=仅有姓名），传了
 *   非空值必须命中 `actor` 表；`actor_name` 是独立保存的自由文本
 *   （v10 `role_actor` 原文），与 `actor_id` 不互相覆盖、不互相派生。
 * - `sort` 是同一影片内的展示序号，纯粹的可写整数字段（不像播放/下载线路
 *   那样需要 `SequenceNumberAllocator` 去重占位——`role.sort` 没有唯一索引
 *   约束，多条角色允许同值，站长自己维护顺序）。
 * - `role`/`role_i18n.content` 同 `actor`：建表时未声明 `limit`，是
 *   `TEXT`（65535 字节），不是 `MEDIUMTEXT`。
 * - `role` 表落地时同样缺 `recycled_at`，随 `ActorService` 同一条新迁移
 *   `20260912000001_add_recycled_at_to_actor_role.php` 一并补齐。
 */
final class RoleService
{
    use ConcernsStrictIntegers;

    /** `role_i18n` 的可译字段白名单（阶段 4A-0，没有 `sub`/`blurb`/`alias`）。 */
    private const I18N_FIELDS = ['name', 'remarks', 'content'];

    /** `role`/`role_i18n.content` 是 `TEXT`（65535 字节），不是 MEDIUMTEXT。 */
    private const CONTENT_MAX_BYTES = 65535;

    private const ALLOWED_TOP_LEVEL_KEYS = [
        'vod_id', 'actor_id', 'actor_name', 'name', 'en', 'letter', 'color',
        'remarks', 'pic', 'sort', 'level', 'is_locked', 'tpl', 'jump_url',
        'content', 'made_at', 'status', 'i18n',
    ];

    /** 单行文本字段：键 => 列宽。全部经 trim + `FormatCharGuard`。 */
    private const STRING_FIELDS = [
        'actor_name' => 255, 'color' => 6, 'remarks' => 100, 'tpl' => 30,
    ];

    /** 非负整数字段：键 => 上限（下限恒为 0）。`sort`/`level` 上限见各自列宽。 */
    private const UINT_FIELDS = ['level' => 9, 'is_locked' => 1, 'sort' => 65535];

    private const URL_OR_EMPTY = '/^($|https?:\/\/\S+$|\/(?!\/|\\\\)\S*$)/D';

    private const ALLOWED_BATCH_KEYS = ['ids', 'set'];

    /** v10 `Role.php` `field()`：随机人气的 end 为空时取 9999。 */
    private const HITS_RANDOM_DEFAULT_MAX = 9999;
    private const BATCH_CHUNK_SIZE        = 1000;

    public function __construct(
        private readonly CacheKey $cacheKey,
        private readonly ContentI18nRepository $i18nRepository,
        private readonly RecycleBinService $recycleBinService,
        private readonly DiskImageCleaner $diskImageCleaner,
        private readonly BatchChunkRunner $batchChunkRunner,
        private readonly MeiliSyncService $meiliSyncService,
        private readonly PageCacheInvalidator $pageCacheInvalidator,
        private readonly ConfigService $configService,
        private readonly VodAdminLinks $vodAdminLinks,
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

        $roleId = DeadlockRetry::run(function () use ($id, $data, $uptime): int {
            return Db::transaction(function () use ($id, $data, $uptime): int {
                return $this->persist($id, $data, $uptime);
            });
        });

        $this->cacheKey->bumpDomain('role');
        $this->meiliSyncService->syncOne(MeiliMid::ROLE, $roleId);

        $this->pageCacheInvalidator->invalidateContent('role', $roleId, null);

        return $this->detail($roleId);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function persist(?int $id, array $data, bool $uptime = true): int
    {
        $isNew = $id === null;
        $now   = date('Y-m-d H:i:s');

        $existing = null;
        if (!$isNew) {
            $existing = Db::name('role')->where('id', $id)->lock(true)->find();
            if ($existing === null || $existing['recycled_at'] !== null) {
                throw new ApiException(ErrorCode::NotFound);
            }
        }

        $attributes             = ['vod_id' => $this->resolveVodId($data, $existing, $isNew)];
        $attributes['actor_id'] = $this->resolveActorId($data, $existing, $isNew);

        foreach (self::STRING_FIELDS as $key => $maxLength) {
            $attributes[$key] = $this->mergeGuardedString($data, $existing, $key, $maxLength, $key !== 'actor_name');
        }

        $attributes['pic'] = $this->mergeGuardedString($data, $existing, 'pic', 1024);
        if (array_key_exists('pic', $data) && $attributes['pic'] !== '' && !UrlSchemeGuard::isAllowedScheme($attributes['pic'], UrlSchemeGuard::IMAGE_URL_SCHEMES)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        foreach (self::UINT_FIELDS as $key => $max) {
            $attributes[$key] = $this->mergeUint($data, $existing, $key, $max);
        }

        $attributes['jump_url'] = $this->mergeUrl($data, $existing, 'jump_url', 150);

        $name = $this->mergeGuardedString($data, $existing, 'name', 255, false);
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

        $i18n = array_key_exists('i18n', $data) ? $this->i18nRepository->normalize($data['i18n'], self::I18N_FIELDS, self::CONTENT_MAX_BYTES) : [];

        if ($isNew) {
            $attributes['created_at'] = $now;
            $attributes['updated_at'] = $now;
            $roleId                   = (int) Db::name('role')->insertGetId($attributes);
        } else {
            if ($uptime) {
                $attributes['updated_at'] = $now;
            }
            Db::name('role')->where('id', $id)->update($attributes);
            $roleId = (int) $id;
        }

        $this->i18nRepository->write('role_i18n', 'role_id', $roleId, $i18n, $now, self::I18N_FIELDS);

        return $roleId;
    }

    /**
     * `vod_id` 必填（新建）且必须命中 `vod` 表；更新时未提交则保留原值，
     * 提交了同样要校验存在。
     *
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $existing
     */
    private function resolveVodId(array $data, ?array $existing, bool $isNew): int
    {
        if (array_key_exists('vod_id', $data)) {
            if (!$this->strictPosInt($data['vod_id'])) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $vodId = (int) $data['vod_id'];
        } elseif ($isNew) {
            throw new ApiException(ErrorCode::ValidationFailed);
        } else {
            /** @var array<string, mixed> $existing */
            return (int) $existing['vod_id'];
        }

        if (Db::name('vod')->where('id', $vodId)->find() === null) {
            throw new ApiException(ErrorCode::RoleVodInvalid);
        }

        return $vodId;
    }

    /**
     * `actor_id` 可空：显式 `null` 或未提交（新建）落 0（“仅有姓名”）；
     * 提交非空值必须命中 `actor` 表。未提交（更新）保留原值。
     *
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $existing
     */
    private function resolveActorId(array $data, ?array $existing, bool $isNew): int
    {
        if (!array_key_exists('actor_id', $data)) {
            return $isNew || $existing === null ? 0 : (int) $existing['actor_id'];
        }

        if ($data['actor_id'] === null) {
            return 0;
        }

        if (!$this->strictPosInt($data['actor_id'])) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $actorId = (int) $data['actor_id'];

        if (Db::name('actor')->where('id', $actorId)->find() === null) {
            throw new ApiException(ErrorCode::RoleActorInvalid);
        }

        return $actorId;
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
    private function mergeGuardedString(array $data, ?array $existing, string $key, int $maxLength, bool $trim = true): string
    {
        if (!array_key_exists($key, $data)) {
            return (string) ($existing[$key] ?? '');
        }

        return $this->assertGuardedString($data[$key], $maxLength, $trim);
    }

    private function assertGuardedString(mixed $value, int $maxLength, bool $trim = true): string
    {
        if (!is_string($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $value = $trim ? trim($value) : $value;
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
        $row = Db::name('role')->where('id', $id)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        $i18nRows = Db::name('role_i18n')->where('role_id', $id)->select()->toArray();
        $vod      = $this->vodAdminLinks->forIds([(int) $row['vod_id']])[(int) $row['vod_id']] ?? null;

        return [
            'id'          => (int) $row['id'],
            'vod_id'      => (int) $row['vod_id'],
            'vod_name'    => $vod['name'] ?? '',
            'vod_link'    => $vod['link'] ?? null,
            'actor_id'    => (int) $row['actor_id'],
            'actor_name'  => (string) $row['actor_name'],
            'name'        => (string) $row['name'],
            'en'          => (string) $row['en'],
            'status'      => (int) $row['status'],
            'is_locked'   => (int) $row['is_locked'],
            'letter'      => (string) $row['letter'],
            'color'       => (string) $row['color'],
            'remarks'     => (string) $row['remarks'],
            'pic'         => (string) $row['pic'],
            'sort'        => (int) $row['sort'],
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
            'i18n'        => $this->i18nRepository->format($i18nRows, self::I18N_FIELDS),
        ];
    }

    /**
     * `vod_id` 提供时按 `sort ASC, id ASC` 排序（同一影片内的展示序号）；
     * 未提供时按 `updated_at DESC, id DESC`（与其它内容列表默认序一致）。
     *
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function list(?int $vodId, RoleListFilter $filter, int $page, int $perPage): array
    {
        $query = Db::name('role');
        $this->applyFilter($query, $filter);
        if ($vodId !== null) {
            $query->where('vod_id', $vodId);
        }

        $total = (clone $query)->count();

        if ($vodId !== null) {
            $query->order('sort', 'asc')->order('id', 'asc');
        } else {
            $query->order('updated_at', 'desc')->order('id', 'desc');
        }

        $rows = $query
            ->field(['id', 'vod_id', 'actor_id', 'actor_name', 'name', 'en', 'status', 'is_locked', 'pic', 'sort', 'level', 'hits', 'updated_at', 'recycled_at'])
            ->page($page, $perPage)->select()->toArray();

        // ：照 v10 `Role::index()` 每行带所属影片名与前台详情链接，一页的影片一次查出。
        $vods = $this->vodAdminLinks->forIds(array_map(static fn (array $row): int => (int) $row['vod_id'], $rows));

        $items = array_map(static fn (array $row): array => [
            'id'          => (int) $row['id'],
            'vod_id'      => (int) $row['vod_id'],
            'vod_name'    => $vods[(int) $row['vod_id']]['name'] ?? '',
            'vod_link'    => $vods[(int) $row['vod_id']]['link'] ?? null,
            'actor_id'    => (int) $row['actor_id'],
            'actor_name'  => (string) $row['actor_name'],
            'name'        => (string) $row['name'],
            'en'          => (string) $row['en'],
            'status'      => (int) $row['status'],
            'is_locked'   => (int) $row['is_locked'],
            'pic'         => (string) $row['pic'],
            'sort'        => (int) $row['sort'],
            'level'       => (int) $row['level'],
            'hits'        => (int) $row['hits'],
            'updated_at'  => $row['updated_at'],
            'recycled_at' => $row['recycled_at'],
        ], $rows);

        return ['items' => $items, 'total' => $total];
    }

    /**
     * 筛选条件构建的唯一实现（阶段 18R「列表筛选参数与批量操作」计划）。
     * 只构建 WHERE 条件；排序是列表独有的展示关注点，不在这里处理。
     */
    private function applyFilter(BaseQuery $query, RoleListFilter $filter): void
    {
        if ($filter->recycle) {
            $query->whereNotNull('recycled_at');
        } else {
            $query->whereNull('recycled_at');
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
                    [AnnexMid::Role->value],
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
            [$wdSql, $wdBinds] = ChineseVariants::likeCondition(['name', 'en'], $filter->wd);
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
        return $this->recycleBinService->recycle('role', $ids, 'role');
    }

    /**
     * @param array<int, int> $ids
     */
    public function restore(array $ids): int
    {
        return $this->recycleBinService->restore('role', $ids, 'role');
    }

    /**
     * 物理删除：只允许回收站内的角色，`ids` 中存在未回收的行即 422
     * `role_not_in_recycle`（整批拒绝）；不存在的 id 忽略。
     *
     * @param array<int, int> $ids
     */
    public function delete(array $ids): int
    {
        $rows = DeadlockRetry::run(function () use ($ids): array {
            return Db::transaction(function () use ($ids): array {
                /** @var array<int, array<string, mixed>> $rows */
                $rows = Db::name('role')->whereIn('id', $ids)->lock(true)->select()->toArray();

                foreach ($rows as $row) {
                    if ($row['recycled_at'] === null) {
                        throw new ApiException(ErrorCode::RoleNotInRecycle);
                    }
                }

                foreach ($rows as $row) {
                    $roleId = (int) $row['id'];
                    Db::name('role_i18n')->where('role_id', $roleId)->delete();
                    Db::name('role')->where('id', $roleId)->delete();
                }

                return $rows;
            });
        });

        if ($rows !== []) {
            $this->cacheKey->bumpDomain('role');
            $this->meiliSyncService->syncMany(MeiliMid::ROLE, array_map(static fn (array $row): int => (int) $row['id'], $rows));
            $this->pageCacheInvalidator->invalidateContentMany('role', array_map(
                static fn (array $row): array => ['id' => (int) $row['id'], 'category_id' => null],
                $rows,
            ));
        }

        foreach ($rows as $row) {
            $this->diskImageCleaner->deleteOwnDiskImages([(string) $row['pic']]);
        }

        return count($rows);
    }

    // ==================================================================
    // 阶段 4A「演员与角色后台」计划：POST /admin/roles/batch。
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
            $this->cacheKey->bumpDomain('role');
            $this->meiliSyncService->syncMany(MeiliMid::ROLE, $targetIds);
        }

        return [
            'matched'     => $matched,
            'updated'     => $chunkResult['updated'],
            'skipped'     => $matched - $chunkResult['updated'],
            'skipped_ids' => $chunkResult['skippedIds'],
        ];
    }

    /**
     * @param array<int, int>                                                              $chunkIds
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
                    Db::name('role')->whereIn('id', $chunkIds)->update($setFields['columns']);
                }
                if ($setFields['hitsRandom'] !== null) {
                    // 每行独立取随机值（v10 逐条 rand($start, $end)），同 ActorService。
                    $min = $setFields['hitsRandom']['min'];
                    $max = $setFields['hitsRandom']['max'];
                    Db::name('role')->whereIn('id', $chunkIds)->update([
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
        $allowedKeys = ['level', 'is_locked', 'status', 'sort', 'hits', 'hits_random'];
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
        if (array_key_exists('sort', $raw)) {
            $columns['sort'] = $this->uintInRange($raw['sort'], 0, 65535);
        }
        if (array_key_exists('hits', $raw)) {
            $columns['hits'] = $this->uintInRange($raw['hits'], 0, 4294967295);
        }

        // ：人气随机区间，照 v10 `Role.php:116-142`——`max`（v10 的 end）省略取 9999。
        $hitsRandom = null;
        if (array_key_exists('hits_random', $raw)) {
            $hr = $raw['hits_random'];
            if (!is_array($hr) || array_is_list($hr) || !array_key_exists('min', $hr) || array_diff(array_keys($hr), ['min', 'max']) !== []) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $min = $this->uintInRange($hr['min'], 0, 4294967295);
            $max = array_key_exists('max', $hr) ? $this->uintInRange($hr['max'], 0, 4294967295) : self::HITS_RANDOM_DEFAULT_MAX;
            if ($min > $max) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $hitsRandom = ['min' => $min, 'max' => $max];
        }
        if (array_key_exists('hits', $columns) && $hitsRandom !== null) {
            throw new ApiException(ErrorCode::ValidationFailed);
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
