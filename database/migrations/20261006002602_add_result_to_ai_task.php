<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * `ai_task` 新增 `result` 列：
 *
 * `AiJobService::deliver()` 写入的 `output` 是**模型原文**；主题 AI 的
 * 后处理产物（新主题目录名、applied 计数、coverage、探测结果等结构化
 * JSON）由业务侧队列任务（`ThemeAiJob`，队列同 `ai.task`）在后处理成功
 * 后写入本列，`GET /admin/theme-ai/tasks/{id}` 原样返回。NULL = 无后处理
 * 产物（通用调用或尚未后处理）。
 *
 * 可逆、幂等：up/down 各自先判列存在。
 */
final class AddResultToAiTask extends Migrator
{
    public function up(): void
    {
        if (!$this->hasTable('ai_task')) {
            return;
        }

        $table = $this->table('ai_task');
        if (!$table->hasColumn('result')) {
            $table->addColumn('result', 'text', ['limit' => 16777215, 'null' => true, 'default' => null, 'after' => 'output', 'comment' => '业务侧后处理产物（JSON，，NULL=无）'])->update();
        }
    }

    public function down(): void
    {
        if (!$this->hasTable('ai_task')) {
            return;
        }

        $table = $this->table('ai_task');
        if ($table->hasColumn('result')) {
            $table->removeColumn('result');
        }
        $table->update();
    }
}
