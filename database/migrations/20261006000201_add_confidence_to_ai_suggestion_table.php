<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * `ai_suggestion` 新增 `confidence`。
 *
 * 仅 `type=type_id` 的建议写入（模型对分类归属的自评置信度，0..1）；其它类型恒为 NULL。
 *
 * 可逆、幂等：`up()`/`down()` 均先用 `hasColumn()` 判断。
 */
final class AddConfidenceToAiSuggestionTable extends Migrator
{
    public function up(): void
    {
        $table = $this->table('ai_suggestion');
        if (!$table->hasColumn('confidence')) {
            $table->addColumn('confidence', 'decimal', ['precision' => 4, 'scale' => 3, 'null' => true, 'default' => null, 'after' => 'generation_error', 'comment' => 'type=type_id 时模型自评置信度 0..1，其它类型为 NULL'])->update();
        }
    }

    public function down(): void
    {
        $table = $this->table('ai_suggestion');
        if ($table->hasColumn('confidence')) {
            $table->removeColumn('confidence')->update();
        }
    }
}
