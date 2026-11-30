<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\util\DomainNormalizer;
use app\common\validate\ConcernsStrictIntegers;
use think\db\exception\DuplicateException;
use think\facade\Db;

/**
 * 多域名绑定后台 CRUD（阶段 14「SEO、静态化、多域名」计划任务包 14A）：
 * `domain` 表，控制器只做入参的编排，字段级校验、默认值、唯一索引冲突转
 * 语义化错误码、绑定目标存在性校验、缓存失效全在本类（同 `LinkService`
 * 既定分工）。
 *
 * `sort` 列迁移里声明为 unsigned smallint，取值范围 0-65535（与 `link.sort`
 * 声明为有符号不同，`domain` 表本身没有"负数排到最前"的既有语义需要
 * 兼容，选无符号）。
 *
 * 阶段 18W「多站（站群）能力」计划任务包 18W-1：`bind_type=site/mobile`
 * 时 `bind_id` 的语义从"恒为 `NULL`"扩展为"可选指向 `site.id`"——`NULL`
 * 仍然代表"未关联具体站点"（默认站点的别名/WAP 域名，行为不变），非
 * `NULL` 时代表"这条别名域名/WAP 域名归属哪个具体站点"，写入前显式查
 * `site` 表存在性，不存在返回 `site_bind_target_not_found`（同
 * `domain_bind_target_not_found` 校验 `type`/`topic` 表存在性的写法，
 * `site` 表不建外键）。`domain` 表结构本身不需要改动（`bind_id` 列本来
 * 就是 nullable int），详见
 *  第 1.3 节。
 */
final class DomainService
{
    use ConcernsStrictIntegers;

    private const ALLOWED_KEYS = ['domain', 'bind_type', 'bind_id', 'status', 'sort'];

    private const BIND_TYPES = ['site', 'type', 'topic', 'mobile'];

    /**
     * `bind_id` 可选指向 `site.id`（阶段 18W-1 语义扩展）的两种绑定类型；
     * `NULL` 仍然合法，代表未关联具体站点。
     */
    private const SITE_TARGET_BIND_TYPES = ['site', 'mobile'];

    private const SORT_MAX = 65535;

    public function __construct(private readonly DomainResolver $domainResolver)
    {
    }

    /**
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function list(int $page, int $perPage): array
    {
        $query = Db::name('domain')->order('sort', 'asc')->order('id', 'asc');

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

        try {
            $id = Db::name('domain')->insertGetId($attributes);
        } catch (DuplicateException) {
            throw new ApiException(ErrorCode::DomainDuplicate);
        }

        $this->domainResolver->invalidate();

        return $this->findOrFail((int) $id);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function update(int $id, array $data): array
    {
        $existing = Db::name('domain')->where('id', $id)->find();
        if ($existing === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        $attributes               = $this->buildAttributes($data, $existing);
        $attributes['updated_at'] = date('Y-m-d H:i:s');

        try {
            Db::name('domain')->where('id', $id)->update($attributes);
        } catch (DuplicateException) {
            throw new ApiException(ErrorCode::DomainDuplicate);
        }

        $this->domainResolver->invalidate();

        return $this->findOrFail($id);
    }

    public function delete(int $id): void
    {
        $this->findOrFail($id);

        Db::name('domain')->where('id', $id)->delete();
        $this->domainResolver->invalidate();
    }

    /**
     * @return array<string, mixed>
     */
    public function updateStatus(int $id, mixed $status): array
    {
        $this->findOrFail($id);

        $status = $this->assertEnumInt($status, [0, 1]);

        Db::name('domain')->where('id', $id)->update([
            'status'     => $status,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        $this->domainResolver->invalidate();

        return $this->findOrFail($id);
    }

    /**
     * `$existing` 为 `null`（新建）时未提交的键落到硬编码默认值；非 `null`
     * （编辑）时未提交的键沿用库里原值（同 `LinkService` 既定写法）。键
     * 存在但显式传 `null` 一律 422——`bind_id` 除外，`bind_type` 是
     * `site`/`mobile` 时它的合法值本来就包含 `null`（未关联具体站点）。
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
            if ($key !== 'bind_id' && $data[$key] === null) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        $domainRaw = $this->fieldOrDefault($data, $existing, 'domain', null);
        if (!is_string($domainRaw) || $domainRaw === '') {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $domain = DomainNormalizer::normalize($domainRaw);
        if ($domain === null) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $bindTypeRaw = $this->fieldOrDefault($data, $existing, 'bind_type', null);
        if (!is_string($bindTypeRaw) || !in_array($bindTypeRaw, self::BIND_TYPES, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $bindId = $this->resolveBindId($data, $existing, $bindTypeRaw);

        $status = $this->assertEnumInt($this->fieldOrDefault($data, $existing, 'status', 1), [0, 1]);
        $sort   = $this->assertSort($this->fieldOrDefault($data, $existing, 'sort', 0));

        return [
            'domain'    => $domain,
            'bind_type' => $bindTypeRaw,
            'bind_id'   => $bindId,
            'status'    => $status,
            'sort'      => $sort,
        ];
    }

    /**
     * `bind_type=site/mobile` 时 `bind_id` 允许缺省/显式 `null`（未关联
     * 具体站点，默认站点的既有行为，阶段 18W-1 之前的唯一状态），也允许
     * 提交正整数——此时必须真实存在于 `site` 表（不建外键，显式查存在性
     * ——422 `site_bind_target_not_found`）；`bind_type=type/topic` 时
     * 必须是正整数，且真实存在于对应表（`type.id`/`topic.id`，同样不建
     * 外键，显式查存在性——422 `domain_bind_target_not_found`）。
     *
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $existing
     */
    private function resolveBindId(array $data, ?array $existing, string $bindType): ?int
    {
        $value = array_key_exists('bind_id', $data)
            ? $data['bind_id']
            : ($existing['bind_id'] ?? null);

        if (in_array($bindType, self::SITE_TARGET_BIND_TYPES, true)) {
            if ($value === null) {
                return null;
            }

            if (!$this->strictPosInt($value)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }

            $bindId = (int) $value;

            if (Db::name('site')->where('id', $bindId)->find() === null) {
                throw new ApiException(ErrorCode::SiteBindTargetNotFound);
            }

            return $bindId;
        }

        if ($value === null || !$this->strictPosInt($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $bindId = (int) $value;
        $table  = $bindType === 'type' ? 'type' : 'topic';

        if (Db::name($table)->where('id', $bindId)->find() === null) {
            throw new ApiException(ErrorCode::DomainBindTargetNotFound);
        }

        return $bindId;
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
        if (!$this->strictUint($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $int = (int) $value;

        if ($int > self::SORT_MAX) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $int;
    }

    /**
     * @return array<string, mixed>
     */
    private function findOrFail(int $id): array
    {
        $row = Db::name('domain')->where('id', $id)->find();

        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return $this->format($row);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function format(array $row): array
    {
        return [
            'id'        => (int) $row['id'],
            'domain'    => (string) $row['domain'],
            'bind_type' => (string) $row['bind_type'],
            'bind_id'   => $row['bind_id'] !== null ? (int) $row['bind_id'] : null,
            'status'    => (int) $row['status'],
            'sort'      => (int) $row['sort'],
        ];
    }
}
