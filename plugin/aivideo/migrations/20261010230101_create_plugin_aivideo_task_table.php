<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * `aivideo`（AI 短视频）插件任务表，照 v10 `addons/mpt/install.sql` 的 `mac_mpt_task`：列名去掉 `mpt_` 前缀，
 * 三个 Unix 时间戳列改 datetime（`mpt_time_add` → `created_at`、`mpt_time_submit` → `submitted_at`、`mpt_time_update` → `updated_at`）。
 *
 * `status` 与 v10 同值同义：0 待提交 / 1 已就绪 / 2 生成中 / 3 完成 / 4 失败 / 5 推进中（内部租约态，对站长等同 2）。
 * `submitted_at` 是超时判据的锚点（最近一次成功提交给 MPT 的时刻），v10 用 0 表示「早于本列存在」，这里用 NULL，读取处回落到 `created_at`。
 * 索引照 v10：`status`、`(mid, obj_id)`、`result_url` 前缀 191。
 *
 * 版本号只需在本插件迁移目录内唯一（`plugin_aivideo_migrations` 独立版本表）。可逆、幂等：`change()` 由 Phinx 生成对称的 down（删表）。
 */
final class CreatePluginAivideoTaskTable extends Migrator
{
    public function change(): void
    {
        $this->table('plugin_aivideo_task', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => 'aivideo 插件：AI 短视频生成任务（v10 mac_mpt_task）'])
            ->addColumn('id', 'integer', ['signed' => false, 'null' => false, 'identity' => true])
            ->addColumn('mid', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 1, 'comment' => '内容模型 1=vod'])
            ->addColumn('obj_id', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '关联内容 ID'])
            ->addColumn('obj_name', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '内容名称快照'])
            ->addColumn('subject', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '视频主题'])
            ->addColumn('script', 'text', ['null' => true, 'comment' => '口播脚本'])
            ->addColumn('terms', 'string', ['limit' => 1000, 'null' => false, 'default' => '', 'comment' => '素材关键词（逗号分隔）'])
            ->addColumn('params', 'text', ['null' => true, 'comment' => '提交给 MPT 的参数快照（JSON）'])
            ->addColumn('remote_id', 'string', ['limit' => 64, 'null' => false, 'default' => '', 'comment' => 'MPT 侧 task_id'])
            ->addColumn('progress', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '进度 0-100'])
            ->addColumn('result_url', 'string', ['limit' => 1024, 'null' => false, 'default' => '', 'comment' => '成片在对象存储中的键'])
            ->addColumn('error', 'string', ['limit' => 500, 'null' => false, 'default' => '', 'comment' => '脱敏后的错误信息'])
            ->addColumn('status', 'tinyinteger', ['null' => false, 'default' => 0, 'comment' => '0待提交 1已就绪 2生成中 3完成 4失败 5推进中'])
            ->addColumn('admin_id', 'integer', ['signed' => false, 'null' => false, 'default' => 0])
            ->addColumn('created_at', 'datetime', ['null' => false])
            ->addColumn('submitted_at', 'datetime', ['null' => true, 'comment' => '最近一次提交给 MPT 的时间（超时判据锚点）'])
            ->addColumn('updated_at', 'datetime', ['null' => false])
            ->addIndex(['status'], ['name' => 'idx_status'])
            ->addIndex(['mid', 'obj_id'], ['name' => 'idx_obj'])
            ->addIndex(['result_url'], ['name' => 'idx_result', 'limit' => ['result_url' => 191]])
            ->create();
    }
}
