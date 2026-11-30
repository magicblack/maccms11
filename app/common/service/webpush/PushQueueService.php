<?php

declare(strict_types=1);

namespace app\common\service\webpush;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use think\facade\Db;

/**
 * 后台 Web Push 批次管理（阶段 10「通知体系」计划任务包 10D）：只做建批次
 * 与查看，真正的投递由 `php think push:dispatch-due` 定时触发、
 * `app\common\job\Notify\PushJob` 按游标分批处理——创建时恒 `status=0`
 * （待推送），不在这个请求里同步发起任何网络调用。
 */
final class PushQueueService
{
    /**
     * `POST /admin/push-queues`。
     *
     * @param array<string, mixed> $data 已经过 `PushQueueCreateValidate` 的请求体
     *
     * @return int 新建批次 id
     */
    public function adminCreate(array $data): int
    {
        $now = date('Y-m-d H:i:s');

        return (int) Db::name('push_queue')->insertGetId([
            'title'      => (string) $data['title'],
            'body'       => (string) $data['body'],
            'url'        => (string) ($data['url'] ?? ''),
            'icon'       => (string) ($data['icon'] ?? ''),
            'sent'       => 0,
            'failed'     => 0,
            'last_id'    => 0,
            'status'     => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * `GET /admin/push-queues`。
     *
     * @param array<string, mixed> $query 已经过分页校验的查询参数
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function adminList(array $query): array
    {
        $page    = array_key_exists('page', $query) ? (int) $query['page'] : 1;
        $perPage = array_key_exists('per_page', $query) ? (int) $query['per_page'] : 20;

        /** @var \think\db\Query $builder */
        $builder = Db::name('push_queue');
        $total   = (clone $builder)->count();
        $rows    = $builder->order('id', 'desc')->page($page, $perPage)->select()->toArray();

        return [
            'items'    => array_map(self::formatRow(...), $rows),
            'total'    => $total,
            'page'     => $page,
            'per_page' => $perPage,
        ];
    }

    /**
     * `GET /admin/push-queues/{id}`。
     *
     * @return array<string, mixed>
     *
     * @throws ApiException not_found
     */
    public function adminShow(int $id): array
    {
        $row = Db::name('push_queue')->where('id', $id)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return self::formatRow($row);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function formatRow(array $row): array
    {
        return [
            'id'         => (int) $row['id'],
            'title'      => (string) $row['title'],
            'body'       => (string) $row['body'],
            'url'        => (string) $row['url'],
            'icon'       => (string) $row['icon'],
            'sent'       => (int) $row['sent'],
            'failed'     => (int) $row['failed'],
            'last_id'    => (int) $row['last_id'],
            'status'     => (int) $row['status'],
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
        ];
    }
}
