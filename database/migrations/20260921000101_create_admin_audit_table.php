<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 后台管理员操作审计（阶段 17「监控与安全」计划任务包 17A，取舍 1/2/8）。
 *
 * **只追加，不提供任何 update/单条 delete**（取舍 1）：能被后台账号删掉的
 * 审计日志等于没有审计，唯一的清理入口是 `php think audit:prune --days=N`
 * （见 `app\common\command\AuditPrune`），清理动作本身也会往本表写一条
 * 记录自己的行。
 *
 * 字段对应计划 17A 原文「管理员 id 与用户名快照、动作、目标资源（mid/rid
 * 或资源名 + id）、请求摘要（脱敏后）、结果（成功／失败 + 错误码）、
 * 截断后 IP、UA 类别、时间」：
 * - `admin_id`/`admin_username`：写入时的快照，管理员账号之后被改名/
 *   删除都不影响这条历史记录的可读性。
 * - `action`：`<Controller>/<action>`（`think\Request::controller()`/
 *   `action()`），如 `Vod/update`。
 * - `target_mid`/`target_rid`：请求里同时带 `mid`+`rid`（本仓库既有的
 *   "内容类型 id + 该类型下的行 id" 通用寻址方式，见
 *   `app\admin\controller\Upload`/`AiSuggestion` 等既有用法）时使用；
 *   否则退化用 `target_resource`（控制器名派生）+`target_id`（路由
 *   `:id` 参数）。两组字段互斥，缺失的一组恒为 NULL。
 * - `request_summary`：`app\common\util\AuditFieldMasker::mask()` 处理后的
 *   请求体 JSON——白名单之外的字段一律替换为「已省略」，口令/密钥类
 *   字段替换为 `app\common\util\SecretMask::MASK`（取舍 2，白名单策略，
 *   不接受黑名单）。
 * - `success`/`error_code`：HTTP 状态码 < 400 为成功；失败时
 *   `error_code` 取失败信封的 `error` 字段（`ErrorCode` 枚举值）。
 * - `ip_truncated`：`app\common\util\IpTruncator::truncate()` 截断后的
 *   来源 IP（同 16A `stat_session` 既定口径，不落原始 IP）。
 * - `ua_category`：`app\common\util\DeviceCategoryClassifier::classify()`
 *   归一化类别，不落原始 User-Agent。
 *
 * 写入方 `app\admin\middleware\AdminAuditLogger`：写入失败只记日志，
 * 绝不影响业务请求本身（验收标准 11）。
 *
 * 索引：`created_at`/`admin_id` 各一个（计划 17A「时间与管理员 id
 * 索引」）。
 *
 * 可逆、幂等：`change()` 由 Phinx 自动生成对称的 down（删表），新建表
 * 不需要额外的内容比对保护（同 `20260920000501_create_stat_session_table.php`
 * 等既有写法）。
 */
final class CreateAdminAuditTable extends Migrator
{
    public function change(): void
    {
        $this->table('admin_audit', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '后台管理员操作审计（阶段17A，只追加）'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '审计行 ID'])
            ->addColumn('admin_id', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '管理员 ID（快照时刻）'])
            ->addColumn('admin_username', 'string', ['limit' => 60, 'null' => false, 'default' => '', 'comment' => '管理员账号快照，账号改名/删除后仍可读'])
            ->addColumn('action', 'string', ['limit' => 100, 'null' => false, 'default' => '', 'comment' => '<Controller>/<action>，如 Vod/update'])
            ->addColumn('target_mid', 'integer', ['null' => true, 'default' => null, 'comment' => '目标内容类型 id（与 target_rid 成对出现，二选一寻址方式之一）'])
            ->addColumn('target_rid', 'integer', ['null' => true, 'default' => null, 'comment' => '目标行 id（配合 target_mid）'])
            ->addColumn('target_resource', 'string', ['limit' => 60, 'null' => true, 'default' => null, 'comment' => '目标资源名（控制器名派生，mid/rid 缺失时使用）'])
            ->addColumn('target_id', 'integer', ['null' => true, 'default' => null, 'comment' => '目标资源 id（配合 target_resource，取路由 :id 参数）'])
            ->addColumn('request_summary', 'json', ['null' => true, 'default' => null, 'comment' => '脱敏后的请求体（白名单策略，见 AuditFieldMasker）'])
            ->addColumn('success', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 1, 'comment' => '0=失败 1=成功（HTTP 状态码 < 400）'])
            ->addColumn('error_code', 'string', ['limit' => 60, 'null' => true, 'default' => null, 'comment' => '失败时的 ErrorCode 取值，成功恒为 NULL'])
            ->addColumn('ip_truncated', 'string', ['limit' => 45, 'null' => false, 'default' => '', 'comment' => '截断后来源 IP，不是原始 IP'])
            ->addColumn('ua_category', 'string', ['limit' => 20, 'null' => false, 'default' => 'unknown', 'comment' => '归一化 UA 类别，不存原始 User-Agent'])
            ->addColumn('created_at', 'datetime', ['null' => false, 'comment' => '操作时间'])
            ->addIndex(['created_at'], ['name' => 'idx_created_at'])
            ->addIndex(['admin_id'], ['name' => 'idx_admin_id'])
            ->create();
    }
}
