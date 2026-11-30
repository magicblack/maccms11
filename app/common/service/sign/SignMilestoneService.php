<?php

declare(strict_types=1);

namespace app\common\service\sign;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use think\facade\Db;

/**
 * 后台签到里程碑定义 CRUD（阶段 11「会员变现」计划任务包 11B
 * 「签到 + 任务 + 里程碑」），权限点 `sign.read`/`sign.create`/
 * `sign.update`/`sign.delete`。纯字典维护——领取逻辑（校验连签天数、
 * 幂等发放积分）在 `SignInService::claimMilestone()`，本类不重复。
 */
final class SignMilestoneService
{
    /** `PUT` 可写的字段。 */
    public const WRITABLE_KEYS = ['name', 'days', 'points', 'icon', 'description', 'sort', 'status'];

    /**
     * `$status` 为 null 不筛选。
     *
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function list(int $page, int $perPage, ?int $status = null): array
    {
        /** @var \think\db\Query $builder */
        $builder = Db::name('sign_milestone');
        if ($status !== null) {
            $builder->where('status', $status);
        }
        $total = (clone $builder)->count();
        $rows  = $builder->order('sort', 'asc')->order('days', 'asc')
            ->page($page, $perPage)->select()->toArray();

        return ['items' => array_map(self::format(...), $rows), 'total' => $total];
    }

    /**
     * @param array<string, mixed> $data 已经过 `SignMilestoneWriteValidate` 校验
     *
     * @return array<string, mixed>
     */
    public function create(array $data): array
    {
        $now = date('Y-m-d H:i:s');
        $row = self::normalize($data);

        $row['created_at'] = $now;
        $row['updated_at'] = $now;

        $id = (int) Db::name('sign_milestone')->insertGetId($row);

        /** @var array<string, mixed> $saved */
        $saved = Db::name('sign_milestone')->where('id', $id)->find();

        return self::format($saved);
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ApiException not_found
     */
    public function detail(int $id): array
    {
        /** @var array<string, mixed>|null $row */
        $row = Db::name('sign_milestone')->where('id', $id)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return self::format($row);
    }

    /**
     * 只写 `$data` 里出现的字段，未出现的保持原值（，v10 `SignMilestone::saveData()` 的
     * `allowField(true)`；此前整行替换，后台只改天数也会把迁移来的 `icon`/`description` 清空）。
     *
     * @param array<string, mixed> $data 已经过 `SignMilestoneWriteValidate` 的 `update` 场景校验
     *
     * @return array<string, mixed>
     *
     * @throws ApiException not_found
     */
    public function update(int $id, array $data): array
    {
        $this->assertExists($id);

        $row               = array_intersect_key(self::normalize($data), array_flip(array_keys($data)));
        $row['updated_at'] = date('Y-m-d H:i:s');

        Db::name('sign_milestone')->where('id', $id)->update($row);

        /** @var array<string, mixed> $saved */
        $saved = Db::name('sign_milestone')->where('id', $id)->find();

        return self::format($saved);
    }

    /**
     * @throws ApiException not_found
     */
    public function delete(int $id): void
    {
        $this->assertExists($id);

        Db::name('sign_milestone')->where('id', $id)->delete();
    }

    /**
     * @throws ApiException not_found
     */
    private function assertExists(int $id): void
    {
        if (Db::name('sign_milestone')->where('id', $id)->count() === 0) {
            throw new ApiException(ErrorCode::NotFound);
        }
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private static function normalize(array $data): array
    {
        return [
            'name'        => (string) ($data['name'] ?? ''),
            'days'        => (int) ($data['days'] ?? 0),
            'points'      => (int) ($data['points'] ?? 0),
            'icon'        => array_key_exists('icon', $data) ? (string) $data['icon'] : '',
            'description' => array_key_exists('description', $data) ? (string) $data['description'] : '',
            'sort'        => array_key_exists('sort', $data) ? (int) $data['sort'] : 0,
            'status'      => array_key_exists('status', $data) ? (int) $data['status'] : 1,
        ];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function format(array $row): array
    {
        return [
            'id'          => (int) $row['id'],
            'name'        => (string) $row['name'],
            'days'        => (int) $row['days'],
            'points'      => (int) $row['points'],
            'icon'        => (string) $row['icon'],
            'description' => (string) $row['description'],
            'sort'        => (int) $row['sort'],
            'status'      => (int) $row['status'],
            'created_at'  => (string) $row['created_at'],
            'updated_at'  => (string) $row['updated_at'],
        ];
    }
}
