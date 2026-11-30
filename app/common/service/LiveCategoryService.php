<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\content\DiskImageCleaner;
use app\common\util\CacheKey;
use app\common\util\DeadlockRetry;
use app\common\util\FormatCharGuard;
use app\common\util\Pinyin;
use app\common\util\UrlSchemeGuard;
use app\common\validate\ConcernsStrictIntegers;
use think\facade\Db;

/**
 * 直播分类（阶段 4C「直播后台」计划任务 4C-1）：`live_category` 表，简单
 * CRUD + 排序，骨架照抄 `WebsiteService`（阶段 4B）但大幅裁剪——与其差异点：
 *
 * - **不是 `type` 树**：`live_category` 没有 `pid`/`mid` 列，不走
 *   `ContentTaxonomyReader`/`TypeService`；请求体出现 `pid`/`mid` 按未知键
 *   422（不在 `ALLOWED_TOP_LEVEL_KEYS` 里，自动生效，不需要特判）。
 * - **无回收站**（v10 也没有）：`live_category` 没有 `recycled_at` 列，
 *   `delete()` 直接物理删除单行，路由是 `DELETE /admin/live-categories/{id}`
 *   （按路径单个删除，不是 Actor/Website 那种 body `ids` 批量）。
 * - **删除时频道转到无分类**：
 *   同一事务内把该分类下 `live.cate_id` 置 0 再删分类，返回转移的频道数；
 *   此前「分类下仍有频道则 422」的保护已取消。
 * - 无 i18n（迁移无 `live_category_i18n` 表）、无 tags/classes、无批量端点
 *   （4C-1 计划正文只列 5 个端点，没有 `POST /admin/live-categories/batch`）。
 * - `live_category.sort` 是 `smallint unsigned`，上限 65535（同
 *   `topic.sort`）；列表按 `sort ASC, id ASC` 排序（4C-1 标题即「简单 CRUD +
 *   排序」，与 Website/Topic 按 `updated_at DESC` 的详情类列表不同）。
 */
final class LiveCategoryService
{
    use ConcernsStrictIntegers;

    private const ALLOWED_TOP_LEVEL_KEYS = ['name', 'en', 'pic', 'sort', 'status'];

    private const NAME_MAX_LENGTH = 100;
    private const EN_MAX_LENGTH   = 100;
    private const PIC_MAX_LENGTH  = 1024;

    /** 非负整数字段：键 => 上限（下限恒为 0）。`sort` 是 `smallint unsigned`。 */
    private const UINT_FIELDS = ['sort' => 65535];

    public function __construct(
        private readonly CacheKey $cacheKey,
        private readonly DiskImageCleaner $diskImageCleaner,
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

        $categoryId = DeadlockRetry::run(function () use ($id, $data): int {
            return Db::transaction(function () use ($id, $data): int {
                return $this->persist($id, $data);
            });
        });

        $this->cacheKey->bumpDomain('live_category');

        return $this->detail($categoryId);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function persist(?int $id, array $data): int
    {
        $isNew = $id === null;
        $now   = date('Y-m-d H:i:s');

        $existing = null;
        if (!$isNew) {
            $existing = Db::name('live_category')->where('id', $id)->lock(true)->find();
            if ($existing === null) {
                throw new ApiException(ErrorCode::NotFound);
            }
        }

        $name = $this->mergeGuardedString($data, $existing, 'name', self::NAME_MAX_LENGTH);
        if (trim($name) === '') {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $attributes = ['name' => $name];

        $attributes['en'] = $this->resolveEn($data, $existing, $name);

        $attributes['pic'] = $this->mergeGuardedString($data, $existing, 'pic', self::PIC_MAX_LENGTH);
        if (array_key_exists('pic', $data) && $attributes['pic'] !== '' && !UrlSchemeGuard::isAllowedScheme($attributes['pic'], UrlSchemeGuard::IMAGE_URL_SCHEMES)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        foreach (self::UINT_FIELDS as $key => $max) {
            $attributes[$key] = $this->mergeUint($data, $existing, $key, $max);
        }

        if (array_key_exists('status', $data)) {
            if (!$this->strictUint($data['status']) || (int) $data['status'] > 1) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $attributes['status'] = (int) $data['status'];
        } else {
            $attributes['status'] = $existing === null ? 1 : (int) ($existing['status'] ?? 1);
        }

        if ($isNew) {
            $attributes['created_at'] = $now;
            $attributes['updated_at'] = $now;

            return (int) Db::name('live_category')->insertGetId($attributes);
        }

        $attributes['updated_at'] = $now;
        Db::name('live_category')->where('id', $id)->update($attributes);

        return (int) $id;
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
     * @return array<string, mixed>
     */
    public function detail(int $id): array
    {
        $row = Db::name('live_category')->where('id', $id)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return $this->format($row);
    }

    /**
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function list(int $page, int $perPage): array
    {
        $query = Db::name('live_category');
        $total = (clone $query)->count();

        $rows = $query->order('sort', 'asc')->order('id', 'asc')
            ->page($page, $perPage)->select()->toArray();

        return ['items' => array_map($this->format(...), $rows), 'total' => $total];
    }

    /**
     * 物理删除单个分类：该分类下的频道保留、`cate_id` 置 0（无分类），与删分类同一事务（，照 v10
     * `common/model/Live.php:164-173` `categoryDel()`），返回移到无分类的频道数；分类不存在返回 404。删除后尽最大努力
     * 清理本站磁盘上的 `pic`。
     */
    public function delete(int $id): int
    {
        [$row, $moved] = DeadlockRetry::run(function () use ($id): array {
            return Db::transaction(function () use ($id): array {
                $row = Db::name('live_category')->where('id', $id)->lock(true)->find();
                if ($row === null) {
                    throw new ApiException(ErrorCode::NotFound);
                }

                $moved = Db::name('live')->where('cate_id', $id)->update(['cate_id' => 0, 'updated_at' => date('Y-m-d H:i:s')]);
                Db::name('live_category')->where('id', $id)->delete();

                return [$row, (int) $moved];
            });
        });

        $this->cacheKey->bumpDomain('live_category');
        if ($moved > 0) {
            // 频道的分类变了：频道详情/列表缓存与该分类的页面缓存都要失效。
            $this->cacheKey->bumpDomain('live');
            $this->pageCacheInvalidator->invalidateDomain('live');
        }
        $this->diskImageCleaner->deleteOwnDiskImages([(string) $row['pic']]);

        return $moved;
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
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }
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
            'name'       => (string) $row['name'],
            'en'         => (string) $row['en'],
            'pic'        => (string) $row['pic'],
            'sort'       => (int) $row['sort'],
            'status'     => (int) $row['status'],
            'created_at' => $row['created_at'],
            'updated_at' => $row['updated_at'],
        ];
    }
}
