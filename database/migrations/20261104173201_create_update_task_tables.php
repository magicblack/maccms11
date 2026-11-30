<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * ：官方更新执行器的共享状态（协议 §10、§11、§12.3）。
 *
 * - `update_site_state`：每通道一行，防重放/展示/信任根已见值/站点安装授权，全部在 MySQL（多节点一致，不落节点本地）。
 * - `update_task`：宿主执行器消费的受限任务行；字段白名单见协议 §11.2，`manifest_envelope`/`sequence` 是服务端派生，
 *   不接受前端传入。`(action, channel, version)` 唯一保证同一版本只有一个任务（重复提交返回已有任务）。
 * - `update_audit`：§12.3 的事件与结果，不含密钥、清单正文、制品内容。
 *
 * 可逆、幂等：up 判 hasTable 再建，down 判存在再删。
 */
final class CreateUpdateTaskTables extends Migrator
{
    public function up(): void
    {
        if (!$this->hasTable('update_site_state')) {
            $this->table('update_site_state', [
                'id'          => false,
                'primary_key' => ['channel'],
                'engine'      => 'InnoDB',
                'collation'   => 'utf8mb4_0900_ai_ci',
                'comment'     => '官方更新站点状态（每通道一行，）',
            ])
                ->addColumn('channel', 'string', ['limit' => 16, 'null' => false, 'comment' => 'stable/security'])
                ->addColumn('highest_sequence', 'biginteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '已接受清单的最高 sequence（防重放）'])
                ->addColumn('latest_version', 'string', ['limit' => 64, 'null' => true, 'default' => null])
                ->addColumn('latest_severity', 'string', ['limit' => 16, 'null' => true, 'default' => null])
                ->addColumn('latest_published_at', 'datetime', ['null' => true, 'default' => null])
                ->addColumn('latest_expires_at', 'datetime', ['null' => true, 'default' => null])
                ->addColumn('manifest_sha256', 'string', ['limit' => 64, 'null' => true, 'default' => null])
                ->addColumn('trust_doc_sha256', 'string', ['limit' => 64, 'null' => true, 'default' => null])
                ->addColumn('trust_issued_at', 'datetime', ['null' => true, 'default' => null])
                ->addColumn('state', 'string', ['limit' => 24, 'null' => false, 'default' => 'idle'])
                ->addColumn('staged_version', 'string', ['limit' => 64, 'null' => true, 'default' => null])
                ->addColumn('staged_sha256', 'string', ['limit' => 64, 'null' => true, 'default' => null])
                ->addColumn('staged_at', 'datetime', ['null' => true, 'default' => null])
                ->addColumn('install_task_id', 'string', ['limit' => 26, 'null' => true, 'default' => null])
                ->addColumn('last_checked_at', 'datetime', ['null' => true, 'default' => null])
                ->addColumn('last_error', 'string', ['limit' => 64, 'null' => true, 'default' => null])
                ->addColumn('auto_install_security', 'boolean', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '站点安装授权，默认 0'])
                ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null])
                ->create();
        }

        if (!$this->hasTable('update_task')) {
            $this->table('update_task', [
                'id'          => false,
                'primary_key' => ['id'],
                'engine'      => 'InnoDB',
                'collation'   => 'utf8mb4_0900_ai_ci',
                'comment'     => '官方更新受限任务行（宿主执行器消费，）',
            ])
                ->addColumn('id', 'biginteger', ['signed' => false, 'identity' => true, 'null' => false])
                ->addColumn('task_id', 'string', ['limit' => 26, 'null' => false])
                ->addColumn('action', 'string', ['limit' => 16, 'null' => false, 'comment' => 'install/cancel/rollback'])
                ->addColumn('channel', 'string', ['limit' => 16, 'null' => false])
                ->addColumn('version', 'string', ['limit' => 64, 'null' => false])
                ->addColumn('sequence', 'biginteger', ['signed' => false, 'null' => false, 'default' => 0])
                ->addColumn('artifact_sha256', 'string', ['limit' => 64, 'null' => false])
                ->addColumn('manifest_sha256', 'string', ['limit' => 64, 'null' => false])
                ->addColumn('manifest_envelope', 'text', ['null' => false, 'comment' => '已验签清单信封（服务端存储，不接受请求传入）'])
                ->addColumn('requested_by', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '管理员 id；0=调度器/运维'])
                ->addColumn('deadline', 'datetime', ['null' => false])
                ->addColumn('nonce', 'string', ['limit' => 32, 'null' => false])
                ->addColumn('status', 'string', ['limit' => 24, 'null' => false, 'default' => 'queued'])
                ->addColumn('attempts', 'integer', ['signed' => false, 'null' => false, 'default' => 0])
                ->addColumn('claimed_by', 'string', ['limit' => 64, 'null' => true, 'default' => null])
                ->addColumn('claimed_at', 'datetime', ['null' => true, 'default' => null])
                ->addColumn('heartbeat_at', 'datetime', ['null' => true, 'default' => null])
                ->addColumn('error_code', 'string', ['limit' => 64, 'null' => true, 'default' => null])
                ->addColumn('created_at', 'datetime', ['null' => false])
                ->addColumn('updated_at', 'datetime', ['null' => false])
                ->addColumn('finished_at', 'datetime', ['null' => true, 'default' => null])
                ->addIndex(['task_id'], ['unique' => true])
                ->addIndex(['nonce'], ['unique' => true])
                ->addIndex(['action', 'channel', 'version'], ['unique' => true])
                ->addIndex(['status', 'id'])
                ->create();
        }

        if (!$this->hasTable('update_audit')) {
            $this->table('update_audit', [
                'id'          => false,
                'primary_key' => ['id'],
                'engine'      => 'InnoDB',
                'collation'   => 'utf8mb4_0900_ai_ci',
                'comment'     => '官方更新审计（协议 §12.3，不含密钥/正文）',
            ])
                ->addColumn('id', 'biginteger', ['signed' => false, 'identity' => true, 'null' => false])
                ->addColumn('event', 'string', ['limit' => 48, 'null' => false])
                ->addColumn('actor', 'string', ['limit' => 64, 'null' => false])
                ->addColumn('task_id', 'string', ['limit' => 26, 'null' => true, 'default' => null])
                ->addColumn('version', 'string', ['limit' => 64, 'null' => true, 'default' => null])
                ->addColumn('manifest_sha256', 'string', ['limit' => 64, 'null' => true, 'default' => null])
                ->addColumn('result', 'string', ['limit' => 16, 'null' => false])
                ->addColumn('error_code', 'string', ['limit' => 64, 'null' => true, 'default' => null])
                ->addColumn('created_at', 'datetime', ['null' => false])
                ->addIndex(['created_at'])
                ->addIndex(['task_id'])
                ->create();
        }
    }

    public function down(): void
    {
        foreach (['update_audit', 'update_task', 'update_site_state'] as $table) {
            if ($this->hasTable($table)) {
                $this->table($table)->drop()->save();
            }
        }
    }
}
