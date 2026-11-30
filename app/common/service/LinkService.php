<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\content\ContentI18nRepository;
use app\common\util\CacheKey;
use app\common\util\FormatCharGuard;
use app\common\util\UrlSchemeGuard;
use app\common\validate\ConcernsStrictIntegers;
use think\facade\Db;

/**
 * 友情链接字典 CRUD（阶段 12「后台管理全集」计划任务包 12C）：`link` 表，
 * 与 `app\common\service\VodAuditRuleService` 同一模式——控制器只做入参
 * 校验的编排，字段级校验、默认值、缓存失效都在本类。
 *
 * 前台取用（`GET /api/links`，`docs/contracts/theme-data.md`「友情链接」
 * 一节）只读已启用（`status=1`）的行，走缓存，域 `link`；写路径（create/
 * update/delete）统一 `bumpDomain('link')` 使其立即失效，不等 TTL 自然
 * 过期（同 `player.js` 的既定口径）。
 *
 * 阶段 19「内容多语言」计划任务包 19J-1：`link` 只有一个可译字段 `name`，
 * 读写全部走共用仓储 `ContentI18nRepository`（不新开专用类，同
 * `link_i18n` 迁移文件头部注释）。`i18n` 只出现在 `detail()`/`create()`/
 * `update()` 的响应里（三者都经 `findOrFail()`），不出现在 `list()`
 * 里——同 `WebsiteService::list()`/`detail()` 既定分工（管理列表不带 i18n，
 * 避免逐行 N+1 查询）。`updateMany()`（批量整行编辑）未扩展 i18n 支持：
 * 设计文档 §4.2 字面范围只提到 `store()`/`update()`，不含批量端点。
 * `publicList()`/`deleteMany()` 属于既有单数端点的复数形态，仍按 i18n
 * 语境接线（前者补 `$lang` 回退、后者级联删 `link_i18n`）。
 */
final class LinkService
{
    use ConcernsStrictIntegers;

    private const ALLOWED_KEYS = ['type', 'name', 'sort', 'url', 'logo', 'status', 'i18n'];

    /** `link` 唯一的可译字段。 */
    private const I18N_FIELDS = ['name'];

    /** `link_i18n.name` 列宽 60（与主表 `link.name` 一致），覆盖仓储默认的 255。 */
    private const I18N_MAX_LENGTH_OVERRIDES = ['name' => 60];

    /** `link.sort` 是有符号 SMALLINT（迁移未声明 `signed=>false`）。 */
    private const SORT_MIN = -32768;
    private const SORT_MAX = 32767;

    public function __construct(
        private readonly CacheKey $cacheKey,
        private readonly DataCache $dataCache,
        private readonly ContentI18nRepository $i18nRepository,
        private readonly ConfigService $configService,
        private readonly PageCacheInvalidator $pageCacheInvalidator,
    ) {
    }

    /**
     * 写入成功后：`bumpDomain('link')` 让 `publicList()` 立即失效；首页页面缓存一并失效（：
     * kanju 首页服务端输出友情链接，不失效就要等首页页面缓存 TTL 才在前台出现）。
     */
    private function afterWrite(): void
    {
        $this->cacheKey->bumpDomain('link');
        $this->pageCacheInvalidator->invalidateHome();
    }

    /**
     * 阶段 18R「列表筛选参数与批量操作」计划新增 `status`/`wd` 筛选，写法
     * 照抄 `PaymentAdminService::adminListOrders()`。
     *
     * @param array<string, mixed> $filters 已经过 `LinkListValidate` 校验
     *
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function list(array $filters, int $page, int $perPage): array
    {
        $query = Db::name('link')->order('sort', 'asc')->order('id', 'asc');

        if (array_key_exists('status', $filters)) {
            $query->where('status', (int) $filters['status']);
        }
        if (array_key_exists('wd', $filters) && (string) $filters['wd'] !== '') {
            $like = '%' . self::escapeLike((string) $filters['wd']) . '%';
            $query->whereRaw('(name LIKE ? OR url LIKE ?)', [$like, $like]);
        }

        $total = (clone $query)->count();
        $rows  = $query->page($page, $perPage)->select()->toArray();

        return ['items' => array_map($this->format(...), $rows), 'total' => $total];
    }

    /**
     * @return array<string, mixed>
     */
    public function detail(int $id): array
    {
        return $this->findOrFail($id);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function create(array $data): array
    {
        $attributes               = $this->buildAttributes($data, null);
        $attributes['created_at'] = date('Y-m-d H:i:s');
        $attributes['updated_at'] = date('Y-m-d H:i:s');

        $i18n = array_key_exists('i18n', $data)
            ? $this->i18nRepository->normalize($data['i18n'], self::I18N_FIELDS, maxLengthOverrides: self::I18N_MAX_LENGTH_OVERRIDES)
            : [];

        $id = Db::name('link')->insertGetId($attributes);
        $this->i18nRepository->write('link_i18n', 'link_id', (int) $id, $i18n, $attributes['updated_at'], self::I18N_FIELDS);
        $this->afterWrite();

        return $this->findOrFail((int) $id);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function update(int $id, array $data): array
    {
        $existing = Db::name('link')->where('id', $id)->find();
        if ($existing === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        $attributes               = $this->buildAttributes($data, $existing);
        $attributes['updated_at'] = date('Y-m-d H:i:s');

        $i18n = array_key_exists('i18n', $data)
            ? $this->i18nRepository->normalize($data['i18n'], self::I18N_FIELDS, maxLengthOverrides: self::I18N_MAX_LENGTH_OVERRIDES)
            : [];

        Db::name('link')->where('id', $id)->update($attributes);
        $this->i18nRepository->write('link_i18n', 'link_id', $id, $i18n, $attributes['updated_at'], self::I18N_FIELDS);
        $this->afterWrite();

        return $this->findOrFail($id);
    }

    public function delete(int $id): void
    {
        $this->findOrFail($id);

        Db::name('link_i18n')->where('link_id', $id)->delete();
        Db::name('link')->where('id', $id)->delete();
        $this->afterWrite();
    }

    /**
     * `PUT /admin/links/batch`（阶段 19W「后台运营补齐（二）」计划，照抄
     * v10 `Link::batch()` 的表格式整行提交语义）：每一项走与单条
     * `update()` 完全相同的 `buildAttributes()` 校验/落库路径，整批包在
     * 一个事务里——任意一项校验失败（未知键、不存在的 id、字段不合法）
     * 整批回滚，不做"能改的先改"的部分成功语义，与本仓库其它批量端点的
     * 严格校验既定口径一致。全部成功后统一 `bumpDomain('link')` 一次
     * （不在循环内逐项 bump，减少一次批量操作里对 Valkey 的重复写）。
     *
     * @param array<int, array<string, mixed>> $items 每项含 `id` 与
     *                                                 `LinkService::ALLOWED_KEYS`
     *                                                 的任意子集，形状已经过
     *                                                 `LinkBatchUpdateValidate` 校验
     *
     * @return int 实际更新的行数（等于 `count($items)`，全部成功时）
     *
     * @throws ApiException not_found / validation_failed
     */
    public function updateMany(array $items): int
    {
        $count = Db::transaction(function () use ($items): int {
            foreach ($items as $item) {
                $id = (int) $item['id'];
                unset($item['id']);

                $existing = Db::name('link')->where('id', $id)->find();
                if ($existing === null) {
                    throw new ApiException(ErrorCode::NotFound);
                }

                $attributes               = $this->buildAttributes($item, $existing);
                $attributes['updated_at'] = date('Y-m-d H:i:s');

                Db::name('link')->where('id', $id)->update($attributes);
            }

            return count($items);
        });

        $this->afterWrite();

        return $count;
    }

    /**
     * `DELETE /admin/links`（阶段 18R「列表筛选参数与批量操作」计划 #20
     * 节）：批量物理删除，走同一段业务规则（写完立即 `bumpDomain('link')`
     * 使前台缓存失效），不绕过 Service 直接 `delete()`。不存在的 id 忽略，
     * 只对实际存在的行生效，返回实际影响的行数。
     *
     * @param array<int, int> $ids
     */
    public function deleteMany(array $ids): int
    {
        $uniqueIds = array_values(array_unique(array_map('intval', $ids)));
        if ($uniqueIds === []) {
            return 0;
        }

        /** @var array<int, int> $existingIds */
        $existingIds = array_map('intval', Db::name('link')->whereIn('id', $uniqueIds)->column('id'));
        if ($existingIds === []) {
            return 0;
        }

        Db::name('link_i18n')->whereIn('link_id', $existingIds)->delete();
        Db::name('link')->whereIn('id', $existingIds)->delete();
        $this->afterWrite();

        return count($existingIds);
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
     * `GET /api/links`：只读已启用的行，按 `type`（0=文字链接 1=图片链接）可选过滤，
     * 按 `sort ASC, id ASC` 排好序。5 分钟 TTL，写路径 `bumpDomain()` 立即
     * 失效（同 `enabledRules()`/`player.js` 既定口径）。
     *
     * 阶段 19「内容多语言」计划任务包 19J-1：按 `$lang` 返回 `name`，当前
     * 语言缺译文时回退默认语言原文并置 `name_fallback=true`（同
     * `WebsitePublicService::pick()` 契约）；缓存 key 按语言区分（原先的
     * `'_'` 占位替换为真实 `$lang`）。
     *
     * @return array<int, array<string, mixed>>
     */
    public function publicList(?int $type, string $lang): array
    {
        $key    = $this->cacheKey->make('link', $lang, 'public:' . ($type ?? 'all'));
        $cached = $this->dataCache->get($key);
        if ($cached !== null) {
            /** @var array<int, array<string, mixed>> $cached */
            return $cached;
        }

        $query = Db::name('link')->where('status', 1);
        if ($type !== null) {
            $query->where('type', $type);
        }

        $rows = $query->order('sort', 'asc')->order('id', 'asc')->select()->toArray();

        $defaultLang  = $this->defaultLang();
        $ids          = array_map(static fn (array $row): int => (int) $row['id'], $rows);
        $translations = $ids === [] || $lang === $defaultLang ? [] : $this->i18nForIds($ids, $lang);

        $result = array_map(
            fn (array $row): array => $this->formatPublicItem($row, $lang, $defaultLang, $translations[(int) $row['id']] ?? null),
            $rows,
        );

        $this->dataCache->put($key, $result);

        return $result;
    }

    private function defaultLang(): string
    {
        return (string) $this->configService->get('lang')['default'];
    }

    /**
     * @param array<int, int> $ids
     *
     * @return array<int, array<string, mixed>>
     */
    private function i18nForIds(array $ids, string $lang): array
    {
        $rows = Db::name('link_i18n')->whereIn('link_id', $ids)->where('lang', $lang)->select()->toArray();

        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row['link_id']] = $row;
        }

        return $result;
    }

    /**
     * @param array<string, mixed>      $row
     * @param array<string, mixed>|null $tr
     *
     * @return array<string, mixed>
     */
    private function formatPublicItem(array $row, string $lang, string $defaultLang, ?array $tr): array
    {
        [$name, $nameFallback] = $this->pick($lang === $defaultLang, (string) $row['name'], $tr['name'] ?? null);

        return [
            'id'            => (int) $row['id'],
            'type'          => (int) $row['type'],
            'name'          => $name,
            'name_fallback' => $nameFallback,
            'url'           => (string) $row['url'],
            'logo'          => (string) $row['logo'],
            'sort'          => (int) $row['sort'],
        ];
    }

    /**
     * @return array{0: string, 1: bool}
     */
    private function pick(bool $useDefault, string $defaultValue, ?string $translated): array
    {
        if ($useDefault || $translated === null || $translated === '') {
            return [$defaultValue, !$useDefault];
        }

        return [$translated, false];
    }

    /**
     * `$existing` 为 `null`（新建）时未提交的键落到硬编码默认值；非 `null`
     * （编辑）时未提交的键沿用库里原值（同 `VodAuditRuleService` 既定写法）。
     * 键存在但显式传 `null` 一律 422。
     *
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $existing
     *
     * @return array<string, mixed>
     */
    private function buildAttributes(array $data, ?array $existing): array
    {
        foreach (array_keys($data) as $key) {
            if (!in_array($key, self::ALLOWED_KEYS, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            if ($data[$key] === null) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        $type = $this->assertEnumInt($this->fieldOrDefault($data, $existing, 'type', 0), [0, 1]);

        $name = trim((string) $this->fieldOrDefault($data, $existing, 'name', ''));
        if ($name === '' || mb_strlen($name) > 60 || FormatCharGuard::hasDisallowedChar($name)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $url = trim((string) $this->fieldOrDefault($data, $existing, 'url', ''));
        if ($url === '' || mb_strlen($url) > 255 || FormatCharGuard::hasDisallowedChar($url)
                        || !UrlSchemeGuard::isAllowedScheme($url, UrlSchemeGuard::GENERIC_URL_SCHEMES)
        ) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $logo = trim((string) $this->fieldOrDefault($data, $existing, 'logo', ''));
        if (mb_strlen($logo) > 255 || FormatCharGuard::hasDisallowedChar($logo)
                                   || ($logo !== '' && !UrlSchemeGuard::isAllowedScheme($logo, UrlSchemeGuard::GENERIC_URL_SCHEMES))
        ) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $sort   = $this->assertSort($this->fieldOrDefault($data, $existing, 'sort', 0));
        $status = $this->assertEnumInt($this->fieldOrDefault($data, $existing, 'status', 1), [0, 1]);

        return [
            'type'   => $type,
            'name'   => $name,
            'url'    => $url,
            'logo'   => $logo,
            'sort'   => $sort,
            'status' => $status,
        ];
    }

    /**
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $existing
     */
    private function fieldOrDefault(array $data, ?array $existing, string $key, mixed $default): mixed
    {
        if (array_key_exists($key, $data)) {
            return $data[$key];
        }

        return $existing[$key] ?? $default;
    }

    /**
     * @param array<int, int> $allowed
     */
    private function assertEnumInt(mixed $value, array $allowed): int
    {
        if (!$this->strictUint($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $int = (int) $value;

        if (!in_array($int, $allowed, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $int;
    }

    private function assertSort(mixed $value): int
    {
        if (is_int($value)) {
            $int = $value;
        } elseif (is_string($value) && preg_match('/^-?(0|[1-9]\d*)$/', $value) === 1) {
            $int = (int) $value;
        } else {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if ($int < self::SORT_MIN || $int > self::SORT_MAX) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $int;
    }

    /**
     * @return array<string, mixed>
     */
    private function findOrFail(int $id): array
    {
        $row = Db::name('link')->where('id', $id)->find();

        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        $i18nRows = Db::name('link_i18n')->where('link_id', $id)->select()->toArray();

        return array_merge($this->format($row), [
            'i18n' => $this->i18nRepository->format($i18nRows, self::I18N_FIELDS),
        ]);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function format(array $row): array
    {
        return [
            'id'     => (int) $row['id'],
            'type'   => (int) $row['type'],
            'name'   => (string) $row['name'],
            'url'    => (string) $row['url'],
            'logo'   => (string) $row['logo'],
            'sort'   => (int) $row['sort'],
            'status' => (int) $row['status'],
        ];
    }
}
