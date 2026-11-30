<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 由 schema 快照生成（分区 1），等价性由 schema diff 验收。
 * 以后调整结构请新增 migration，不要改本文件。
 */
final class CreateAdminTables extends Migrator
{
    public function change(): void
    {
        $this->table('admin', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '后台管理员'])
            ->addColumn('id', 'smallinteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '管理员 ID'])
            ->addColumn('name', 'string', ['limit' => 30, 'null' => false, 'default' => '', 'comment' => '登录账号'])
            ->addColumn('password', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => 'password_hash()，v10 md5 口令迁移后强制改密'])
            ->addColumn('random', 'char', ['limit' => 32, 'null' => false, 'default' => '', 'comment' => '口令盐值/会话随机串'])
            ->addColumn('status', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 1, 'comment' => '状态 0=禁用 1=正常'])
            ->addColumn('auth', 'json', ['null' => true, 'default' => null, 'comment' => '权限节点数组（v10 admin_auth 逗号串）'])
            ->addColumn('lang', 'string', ['limit' => 10, 'null' => false, 'default' => '', 'comment' => '后台界面语言，空=站点默认'])
            ->addColumn('login_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '本次登录时间'])
            ->addColumn('login_ip', 'string', ['limit' => 45, 'null' => false, 'default' => '', 'comment' => '本次登录 IP'])
            ->addColumn('login_count', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '累计登录次数'])
            ->addColumn('last_login_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '上次登录时间'])
            ->addColumn('last_login_ip', 'string', ['limit' => 45, 'null' => false, 'default' => '', 'comment' => '上次登录 IP'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '创建时间'])
            ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '更新时间'])
            ->addIndex(['name'], ['name' => 'uk_name', 'unique' => true])
            ->create();

        $this->table('admin_audit_log', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '后台操作审计日志'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '日志 ID'])
            ->addColumn('admin_id', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '管理员 ID'])
            ->addColumn('admin_name', 'string', ['limit' => 60, 'null' => false, 'default' => '', 'comment' => '快照，账号删除后仍可读'])
            ->addColumn('ip', 'string', ['limit' => 45, 'null' => false, 'default' => '', 'comment' => '操作来源 IP'])
            ->addColumn('method', 'string', ['limit' => 10, 'null' => false, 'default' => '', 'comment' => 'HTTP 方法'])
            ->addColumn('route', 'string', ['limit' => 128, 'null' => false, 'default' => '', 'comment' => '路由标识'])
            ->addColumn('uri', 'string', ['limit' => 2048, 'null' => false, 'default' => '', 'comment' => '完整请求 URI'])
            ->addColumn('http_code', 'smallinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '响应状态码'])
            ->addColumn('payload', 'json', ['null' => true, 'default' => null, 'comment' => '请求参数（已脱敏）'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '操作时间'])
            ->addIndex(['admin_id', 'created_at'], ['name' => 'idx_admin_time'])
            ->addIndex(['created_at'], ['name' => 'idx_time'])
            ->addIndex(['route'], ['name' => 'idx_route', 'limit' => ['route' => 64]])
            ->create();

        $this->table('annex', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '附件（v11 落对象存储）'])
            ->addColumn('id', 'integer', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '附件 ID'])
            ->addColumn('disk', 'string', ['limit' => 20, 'null' => false, 'default' => 'oss', 'comment' => '存储盘：oss/s3/local(仅开发)'])
            ->addColumn('path', 'string', ['limit' => 512, 'null' => false, 'default' => '', 'comment' => '对象键（v10 为本地 upload/ 相对路径）'])
            ->addColumn('size', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '字节数'])
            ->addColumn('mime', 'string', ['limit' => 64, 'null' => false, 'default' => '', 'comment' => 'MIME 类型'])
            ->addColumn('ext', 'string', ['limit' => 8, 'null' => false, 'default' => '', 'comment' => '扩展名（不含点）'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '上传时间'])
            ->addIndex(['path'], ['name' => 'idx_path', 'limit' => ['path' => 191]])
            ->addIndex(['created_at'], ['name' => 'idx_created'])
            ->create();
    }
}
