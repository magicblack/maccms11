<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 9D 独立审核 P2-1 返工：聊天室禁言此前只有 Valkey TTL 自然过期一条路径，
 * 管理员打错 `user_id` 要等最长 30 天（`ChatroomMuteValidate::$rule['minutes']`
 * 上限 43200 分钟）才能自动解除，新增
 * `DELETE /admin/chatroom/mutes/{userId}` 手动解禁端点（见
 * `app\common\service\social\ChatroomService::unmute()`）。
 *
 * `chat_mute` 是审计台账，阶段 17 计划口径「审计日志只追加，不提供任何修改
 * 与单条删除接口」——解禁**不 UPDATE 原有禁言行、不物理删除**，而是追加一条
 * `action='unmute'` 的新记录，与禁言时写入的 `action='mute'` 行并列，
 * 完整还原「谁在何时被谁禁言、又在何时被谁解除」的时间线。
 *
 * `minutes`/`expires_at` 对 `unmute` 行没有「本次禁言时长/到期时间」的原义，
 * `unmute()` 写入 `minutes=0`、`expires_at=created_at`（解除的即刻起不再有
 * 剩余禁言时长），只是复用既有列宽度，不新增专门表达"不适用"的列。
 *
 * 可逆、幂等：`change()` 由 Phinx 自动生成对称的 down（删列）；
 * `addColumn` 带 `default` 对已有行回填，重复执行 up 会因列已存在报错——
 * 与仓库内其它「新增列」迁移同一套幂等口径（`down` 后再 `up` 可重复跑，
 * 不支持对同一 up 状态重复 up，同 Phinx 生态既定行为）。
 */
final class AddActionToChatMuteTable extends Migrator
{
    public function change(): void
    {
        $this->table('chat_mute')
            ->addColumn('action', 'string', [
                'limit'   => 10,
                'null'    => false,
                'default' => 'mute',
                'after'   => 'user_id',
                'comment' => '记录类型 mute=禁言 unmute=解除（阶段 17 计划「审计只追加」口径，解除不改写原禁言行）',
            ])
            ->update();
    }
}
