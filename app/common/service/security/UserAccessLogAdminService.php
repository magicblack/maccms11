<?php

declare(strict_types=1);

namespace app\common\service\security;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use think\facade\Db;

final class UserAccessLogAdminService
{
    public const DELETE_BATCH_SIZE = 5000;

    public function __construct(private readonly IpBlockService $ipBlockService)
    {
    }

    /** @param array<string, mixed> $query
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function list(array $query): array
    {
        /** @var \think\db\Query $builder */
        $builder = Db::name('user_access_log');
        foreach (['user_id', 'action', 'anonymized'] as $field) {
            if (array_key_exists($field, $query)) {
                $builder->where($field, $query[$field]);
            }
        }
        foreach (['ip', 'user_name'] as $field) {
            if (array_key_exists($field, $query) && trim((string) $query[$field]) !== '') {
                $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim((string) $query[$field]));
                $builder->whereLike($field, '%' . $escaped . '%');
            }
        }
        $page    = isset($query['page']) ? (int) $query['page'] : 1;
        $perPage = isset($query['per_page']) ? (int) $query['per_page'] : 20;
        $total   = (clone $builder)->count();
        $rows    = $builder->field(['id', 'user_id', 'user_name', 'action', 'mid', 'rid', 'ip', 'ua', 'anonymized', 'created_at'])
            ->order('id', 'desc')->page($page, $perPage)->select()->toArray();

        // ：行级封禁状态（v10 `UserAccessLog.php:116-121` 的 is_banned），一页一次查询。
        $blocked = $this->ipBlockService->activeBlockIdsFor(array_map(static fn (array $row): string => (string) $row['ip'], $rows));

        return [
            'items' => array_map(static fn (array $row): array => [
                'id'          => (int) $row['id'],
                'user_id'     => (int) $row['user_id'],
                'user_name'   => (string) $row['user_name'],
                'action'      => (string) $row['action'],
                'mid'         => (int) $row['mid'],
                'rid'         => (int) $row['rid'],
                'ip'          => (string) $row['ip'],
                'ua'          => (string) $row['ua'],
                'anonymized'  => (int) $row['anonymized'],
                'created_at'  => $row['created_at'] === null ? null : (string) $row['created_at'],
                'is_banned'   => isset($blocked[(string) $row['ip']]),
                'ip_block_id' => $blocked[(string) $row['ip']] ?? null,
            ], $rows),
            'total' => $total, 'page' => $page, 'per_page' => $perPage,
        ];
    }

    public function delete(mixed $body): int
    {
        if (!$body instanceof \stdClass) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $data = get_object_vars($body);
        if (count($data) !== 1 || array_diff_key($data, ['ids' => true, 'all' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if (array_key_exists('all', $data)) {
            if ($data['all'] !== true) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $deleted = 0;
            do {
                $batch = Db::name('user_access_log')->where('id', '>', 0)->order('id', 'asc')->limit(self::DELETE_BATCH_SIZE)->delete();
                $deleted += $batch;
            } while ($batch === self::DELETE_BATCH_SIZE);

            return $deleted;
        }
        $ids = $data['ids'];
        if (!is_array($ids) || !array_is_list($ids) || $ids === [] || count($ids) > 1000) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        foreach ($ids as $id) {
            if (!is_int($id) || $id < 1) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        return Db::name('user_access_log')->whereIn('id', array_values(array_unique($ids)))->delete();
    }
}
