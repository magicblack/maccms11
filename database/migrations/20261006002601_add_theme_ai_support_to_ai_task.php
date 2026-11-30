<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * `ai_task` 支持主题 AI 生成新增三列：
 *
 * - `system_prompt`：系统提示词（路径 B 的产线系统提示词带 v11 Twig
 *   契约清单，比通用 `prompt` 长；OpenAI 兼容与 Anthropic 两种请求形状
 *   均由 `AiClient` 直接支持）。NULL = 无系统提示（既有调用方不受影响）。
 * - `task_kind`：任务种类（ 空 = 通用调用；`theme_a` = 路径 A 设计
 *   令牌/截图识别；`theme_b` = 路径 B 整包产线）。提示词长度上限按
 *   种类放宽（`theme_b` 32000，同 v10 `theme_max_tokens` 上限口径）。
 * - `params`：调用方自行编码的结构化入参（JSON），`AiJobService` 不
 *   解释其内容，由业务侧队列任务读取。NULL = 无。
 *
 * 可逆、幂等：`up()`/`down()` 各自先判列是否存在；重复执行不出错。
 */
final class AddThemeAiSupportToAiTask extends Migrator
{
    public function up(): void
    {
        if (!$this->hasTable('ai_task')) {
            return;
        }

        $table = $this->table('ai_task');
        if (!$table->hasColumn('system_prompt')) {
            $table->addColumn('system_prompt', 'text', ['limit' => 16777215, 'null' => true, 'default' => null, 'after' => 'prompt', 'comment' => '系统提示词'])->update();
        }
        if (!$table->hasColumn('task_kind')) {
            $table->addColumn('task_kind', 'string', ['limit' => 40, 'null' => false, 'default' => '', 'after' => 'prompt_version', 'comment' => '任务种类：空=通用 theme_a=设计令牌/识别 theme_b=整包产线'])->update();
        }
        if (!$table->hasColumn('params')) {
            $table->addColumn('params', 'text', ['limit' => 16777215, 'null' => true, 'default' => null, 'after' => 'context', 'comment' => '调用方自行编码的结构化入参（JSON，NULL=无）'])->update();
        }
    }

    public function down(): void
    {
        if (!$this->hasTable('ai_task')) {
            return;
        }

        $table = $this->table('ai_task');
        if ($table->hasColumn('system_prompt')) {
            $table->removeColumn('system_prompt');
        }
        if ($table->hasColumn('task_kind')) {
            $table->removeColumn('task_kind');
        }
        if ($table->hasColumn('params')) {
            $table->removeColumn('params');
        }
        $table->update();
    }
}
