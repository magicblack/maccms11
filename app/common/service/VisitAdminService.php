<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\util\BatchDeleteTarget;
use think\facade\Db;

/**
 * 后台来路访问记录。
 * 读写 `visit` 表（v10 `mac_visit` 迁移来的历史行；新的邀请访问走 Valkey 计数，见
 * {@see InviteVisitService}）。列映射：`visit_ly`→`referer`，`visit_time`→`created_at`。
 */
final class VisitAdminService
{
    /**
     * @param array<string, mixed> $query user_id / days / referer / page / per_page（形状已由校验器保证）
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function list(array $query): array
    {
        $page    = array_key_exists('page', $query) ? (int) $query['page'] : 1;
        $perPage = array_key_exists('per_page', $query) ? (int) $query['per_page'] : 20;

        /** @var \think\db\Query $builder */
        $builder = Db::name('visit');

        if (array_key_exists('user_id', $query)) {
            $builder->where('user_id', (int) $query['user_id']);
        }
        if (array_key_exists('days', $query)) {
            // v10：strtotime(date('Y-m-d', now - N 天))，即 N 天前当日 0 点起（0 = 今天 0 点）
            $since = (new \DateTimeImmutable('today'))->modify('-' . (int) $query['days'] . ' day');
            $builder->where('created_at', '>=', $since->format('Y-m-d H:i:s'));
        }
        if (array_key_exists('referer', $query)) {
            // v10 补 http:// 与 https:// 两种前缀做前缀匹配；带协议的输入先去掉协议
            // （v10 的协议判断写错了，见计划偏离 #1）。LIKE 通配符当字面量（偏离 #2）。
            $bare    = (string) preg_replace('#^https?://#i', '', trim((string) $query['referer']));
            $escaped = addcslashes($bare, '%_\\');
            $builder->whereRaw('(referer LIKE :a OR referer LIKE :b)', [
                'a' => 'http://' . $escaped . '%',
                'b' => 'https://' . $escaped . '%',
            ]);
        }

        $total = (clone $builder)->count();
        $rows  = $builder->order('id', 'desc')->page($page, $perPage)->select()->toArray();

        return [
            'items' => array_map(static fn (array $row): array => [
                'id'         => (int) $row['id'],
                'user_id'    => (int) $row['user_id'],
                'ip'         => (string) $row['ip'],
                'referer'    => (string) $row['referer'],
                'created_at' => (string) $row['created_at'],
                // v10 listData：会员 6，游客 11
                'visit_mid' => (int) $row['user_id'] === 0 ? 11 : 6,
            ], $rows),
            'total'    => $total,
            'page'     => $page,
            'per_page' => $perPage,
        ];
    }

    /**
     * @param array<int, int>|null $ids `null` = 全部
     */
    public function delete(?array $ids): int
    {
        return BatchDeleteTarget::delete('visit', $ids);
    }
}
