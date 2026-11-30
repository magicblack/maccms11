<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 阶段 9 任务包 9D「弹幕 + 聊天室」：后台禁言（`POST /admin/chatroom/mute`）
 * 的可查记录。实际生效的禁言状态判断走 Valkey 带 TTL 的 key（无状态铁律：
 * 判断"当前是否被禁言"这件事本身不依赖本表，本表只是审计台账），本表只是
 * 留痕供后台查询"谁在什么时候被谁禁言了多久"，不做为运行期判断依据——
 * 即使这张表因为某种原因写入失败，Valkey key 仍然独立生效，不互相依赖。
 *
 * 只做聊天室内禁言（v11 派单口径：不做全站封禁，阶段 17 才有全站审核规则），
 * 因此按 `user_id` 记录、没有房间维度（v10 事实：聊天室房间=影片，但"只做
 * 聊天室内禁言"指的是禁言范围只影响聊天室发言这个动作，不是按房间分别禁言）。
 * 可逆、幂等：`change()` 由 Phinx 自动生成对称的 down（删表）。
 */
final class CreateChatMuteTable extends Migrator
{
    public function change(): void
    {
        $this->table('chat_mute', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '聊天室禁言记录（判断是否生效走 Valkey TTL，本表只是可查台账）'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '记录 ID'])
            ->addColumn('user_id', 'integer', ['signed' => false, 'null' => false, 'comment' => '被禁言会员 ID -> user.id'])
            ->addColumn('admin_id', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '操作管理员 ID -> admin.id'])
            ->addColumn('minutes', 'integer', ['signed' => false, 'null' => false, 'comment' => '本次禁言时长（分钟）'])
            ->addColumn('expires_at', 'datetime', ['null' => false, 'comment' => '本次禁言到期时间'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '操作时间'])
            ->addIndex(['user_id', 'created_at'], ['name' => 'idx_user_time'])
            ->create();
    }
}
