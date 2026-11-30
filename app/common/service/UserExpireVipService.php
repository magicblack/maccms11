<?php

declare(strict_types=1);

namespace app\common\service;

use think\facade\Db;

/**
 * `php think user:expire-vip`（阶段 7「用户与账号」计划任务包 7A，v11 取舍
 * 1）：清理 `user_group_map` 里已过期的付费组（`group_id>2`）映射行。
 *
 * `UserAccessService::effectiveGroupIds()` 已经是「读时现场判定」——付费组
 * 一旦 `user.vip_end_at` 过期立即在下一次请求就不再计入有效组，正确性不
 * 依赖本命令。本命令纯粹是数据卫生：把权限判定已经忽略的陈旧映射行物理
 * 删掉，避免 `user_group_map` 无限累积永远不会再生效的历史记录。
 *
 * 幂等：只删「`group_id>2` 且所属用户 `vip_end_at` 为空或已过期」的行；
 * 重复执行时上一次已删除的行不会再被找到，第二次运行返回 0，不报错。
 */
final class UserExpireVipService
{
    /**
     * @return int 本次删除的映射行数
     */
    public function run(): int
    {
        $mappedUserIds = array_values(array_unique(array_map(
            'intval',
            Db::name('user_group_map')->where('group_id', '>', 2)->column('user_id'),
        )));

        if ($mappedUserIds === []) {
            return 0;
        }

        $now = date('Y-m-d H:i:s');

        $expiredUserIds = Db::name('user')
            ->whereIn('id', $mappedUserIds)
            ->where(function ($query) use ($now): void {
                $query->whereNull('vip_end_at')->whereOr('vip_end_at', '<=', $now);
            })
            ->column('id');

        if ($expiredUserIds === []) {
            return 0;
        }

        return Db::name('user_group_map')
            ->where('group_id', '>', 2)
            ->whereIn('user_id', $expiredUserIds)
            ->delete();
    }
}
