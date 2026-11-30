<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * AI 标注与 SEO 建议表（阶段 16「AI 与数据分析」计划任务包 16D，v11
 * 取舍 1/3）：登记一条"AI 对某个内容某个字段给出的建议"，默认停在
 * `status=pending`（待确认），**不自动改动内容表**——后台显式采纳
 * （`accept()`）才把 `suggested_value` 写回内容表对应字段，采纳前内容
 * 表分毫不动。
 *
 * `mid`/`rid` 复用全站既有约定（`app\common\service\search\MeiliMid`：
 * 1=vod 2=art 12=manga），`type` 是四选一枚举
 * （`app\common\enum\AiSuggestionType`）：`tag`（标签，接受时写
 * `content_tag`，见 `app\common\service\TagService`）、`summary`
 * （简介，写内容表 `blurb` 列）、`seo_title`/`seo_description`
 * （写本迁移同批新增到 vod/art/manga 的 `seo_title`/`seo_des` 列，见
 * `20260920000802_add_seo_fields_to_content_tables.php`）。
 *
 * `ai_task_id` 引用 16C `ai_task.id`（不加外键，同全仓库既有风格），
 * 追溯"当时用的是哪次调用、花了多少钱"；`prompt_version`/`model`
 * 各自在建议**创建时**从 `config.ai.prompt_version`/`config.ai.model`
 * 快照进本行，此后即使配置改了，本行也不变——用于效果回归归因（v11
 * 取舍 3）。
 *
 * `original_value`/`suggested_value` 均为 `text`：`suggested_value`
 * 允许 `NULL`——建议创建时 AI 调用往往还在异步排队/执行中，`NULL`
 * 表示"尚未从 `ai_task.output` 回填"（见
 * `app\common\service\AiSuggestionService::syncFromTask()`），
 * `generation_error` 记录 `ai_task` 失败时的原因，二者互斥但不做 CHECK
 * 约束（同全仓库既有风格，业务层保证）。
 *
 * `status`：0=pending（待确认，默认） 1=accepted（已采纳）
 * 2=rejected（已驳回） 3=reverted（已撤销——曾经采纳，在可撤销窗口内被
 * 撤回，回滚到 `original_value`）。单向流转：
 * pending -> accepted -> reverted，或 pending -> rejected，没有其它路径。
 * `accept()`/`reject()`/`revoke()` 均为条件更新（`WHERE id=? AND
 * status=<期望的旧值>`，8B 既定幂等范式），未生效即拒绝（见
 * `AiSuggestionService` 类文档）。
 *
 * **幂等**：同一 `(mid, rid, type)` 已存在一条 `status=pending` 的建议时，
 * 批量入队跳过、不产生新的 `ai_task`/新行（应用层查重，非 DB 唯一约束——
 * 已处理完（accepted/rejected/reverted）的历史行允许保留，不影响下一次
 * 重新入队，`idx_content` 只用于加速这条查重查询与列表筛选，不是唯一
 * 索引）。
 *
 * 不加外键（与全仓库既有风格一致）。
 */
final class CreateAiSuggestionTable extends Migrator
{
    public function change(): void
    {
        $this->table('ai_suggestion', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => 'AI 标注/SEO 建议：默认待确认，显式采纳才落到内容表（v11 取舍 1）'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '建议 ID'])
            ->addColumn('mid', 'tinyinteger', ['signed' => false, 'null' => false, 'comment' => '内容模块 1=vod 2=art 12=manga（MeiliMid）'])
            ->addColumn('rid', 'integer', ['signed' => false, 'null' => false, 'comment' => '内容行 ID -> vod/art/manga.id'])
            ->addColumn('type', 'string', ['limit' => 20, 'null' => false, 'comment' => '建议类型 tag/summary/seo_title/seo_description'])
            ->addColumn('status', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '0=pending 1=accepted 2=rejected 3=reverted'])
            ->addColumn('ai_task_id', 'biginteger', ['signed' => false, 'null' => false, 'comment' => '-> ai_task.id，追溯本次调用/花费'])
            ->addColumn('prompt_version', 'string', ['limit' => 40, 'null' => false, 'comment' => '创建时 config.ai.prompt_version 快照'])
            ->addColumn('model', 'string', ['limit' => 100, 'null' => false, 'comment' => '创建时 config.ai.model 快照'])
            ->addColumn('original_value', 'text', ['limit' => 16777215, 'null' => false, 'comment' => '创建时目标字段当前值快照，采纳/撤销校验与回滚都以此为准'])
            ->addColumn('suggested_value', 'text', ['limit' => 16777215, 'null' => true, 'default' => null, 'comment' => 'AI 建议值，NULL=尚未从 ai_task 回填（仍在排队/执行中）'])
            ->addColumn('generation_error', 'text', ['null' => true, 'default' => null, 'comment' => 'ai_task 失败时的原因（回填自 ai_task.error），不得含密钥明文'])
            ->addColumn('processed_by', 'integer', ['signed' => false, 'null' => true, 'default' => null, 'comment' => '采纳/驳回的管理员 admin.id'])
            ->addColumn('processed_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '采纳/驳回时间'])
            ->addColumn('reverted_by', 'integer', ['signed' => false, 'null' => true, 'default' => null, 'comment' => '撤销的管理员 admin.id，独立于 processed_by（记录采纳人）'])
            ->addColumn('reverted_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '撤销时间'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '建议创建（入队）时间'])
            ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '最后一次状态/内容变化时间'])
            ->addIndex(['mid', 'rid', 'type'], ['name' => 'idx_content'])
            ->addIndex(['status'], ['name' => 'idx_status'])
            ->addIndex(['created_at'], ['name' => 'idx_created_at'])
            ->addIndex(['ai_task_id'], ['name' => 'idx_ai_task'])
            ->create();
    }
}
