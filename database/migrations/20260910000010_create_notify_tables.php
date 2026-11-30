<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 由 schema 快照生成（分区 9），等价性由 schema diff 验收。
 * 以后调整结构请新增 migration，不要改本文件。
 */
final class CreateNotifyTables extends Migrator
{
    public function change(): void
    {
        $this->table('msg', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '验证码/邮件短信发送记录'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '消息 ID'])
            ->addColumn('user_id', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '会员 ID，0=未登录场景'])
            ->addColumn('type', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '0邮件 1短信'])
            ->addColumn('status', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '发送状态 0=待发/失败 1=已发送'])
            ->addColumn('target', 'string', ['limit' => 120, 'null' => false, 'default' => '', 'comment' => '收件邮箱/手机号（v10 msg_to）'])
            ->addColumn('code', 'string', ['limit' => 10, 'null' => false, 'default' => '', 'comment' => '验证码明文'])
            ->addColumn('content', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '发送内容'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '发送时间'])
            ->addIndex(['target', 'code'], ['name' => 'idx_target_code'])
            ->addIndex(['user_id', 'created_at'], ['name' => 'idx_user_time'])
            ->create();

        $this->table('notify', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '站内通知'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '通知 ID'])
            ->addColumn('user_id', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '0=全站广播'])
            ->addColumn('type', 'string', ['limit' => 20, 'null' => false, 'default' => '', 'comment' => '通知类型标识，如 system/comment/order'])
            ->addColumn('title', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '通知标题'])
            ->addColumn('content', 'text', ['null' => true, 'default' => null, 'comment' => '通知正文'])
            ->addColumn('is_read', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '仅对定向通知有意义；广播已读见 notify_read'])
            ->addColumn('link', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '点击跳转地址'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '发出时间'])
            ->addIndex(['user_id', 'is_read', 'created_at'], ['name' => 'idx_user_read'])
            ->addIndex(['type', 'created_at'], ['name' => 'idx_type_time'])
            ->create();

        $this->table('notify_read', ['id' => false, 'primary_key' => ['user_id', 'notify_id'], 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '广播通知已读'])
            ->addColumn('user_id', 'integer', ['signed' => false, 'null' => false, 'comment' => '会员 ID -> user.id'])
            ->addColumn('notify_id', 'biginteger', ['signed' => false, 'null' => false, 'comment' => '通知 ID -> notify.id'])
            ->addColumn('read_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '已读时间'])
            ->addIndex(['notify_id'], ['name' => 'idx_notify'])
            ->create();

        $this->table('push_subscription', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => 'Web Push 订阅'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '订阅 ID'])
            ->addColumn('user_id', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '会员 ID，0=匿名订阅'])
            ->addColumn('endpoint', 'string', ['limit' => 512, 'null' => false, 'default' => '', 'comment' => '浏览器推送端点 URL'])
            ->addColumn('p256dh', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '客户端公钥（Web Push 加密）'])
            ->addColumn('auth', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '客户端鉴权密钥（Web Push 加密）'])
            ->addColumn('user_agent', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '订阅时的 User-Agent'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '订阅时间'])
            ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '更新时间'])
            ->addIndex(['user_id', 'endpoint'], ['name' => 'uk_user_endpoint', 'unique' => true, 'limit' => ['endpoint' => 191]])
            ->addIndex(['user_id'], ['name' => 'idx_user'])
            ->create();

        $this->table('push_queue', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => 'Web Push 批次（实际投递由 Redis 队列 worker 消费）'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '批次 ID'])
            ->addColumn('title', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '推送标题'])
            ->addColumn('body', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '推送正文'])
            ->addColumn('url', 'string', ['limit' => 512, 'null' => false, 'default' => '', 'comment' => '点击跳转地址'])
            ->addColumn('icon', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '推送图标 URL'])
            ->addColumn('sent', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '成功投递数'])
            ->addColumn('failed', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '失败数'])
            ->addColumn('last_id', 'biginteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '推送游标：已处理到的 push_subscription.id'])
            ->addColumn('status', 'tinyinteger', ['null' => false, 'default' => 0, 'comment' => '状态 0=待推送 1=推送中 2=已完成 -1=失败'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '创建时间'])
            ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '更新时间'])
            ->addIndex(['status'], ['name' => 'idx_status'])
            ->create();
    }
}
