<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * ：`seo_push_task` 补一列稳定的失败原因码。
 *
 * 原先失败原因只有 `error_message`（诊断串，来自 `lang('http.*')` 与写死的中文），后台界面靠
 * `includes('请求超时')` 之类的中文子串把它翻成提示——队列进程的语言不是中文时这些匹配一条也命中不了，
 * 界面语言不是中文时提示又总是中文。改为后端落原因码，前端按码出九语文案；`error_message` 仍保留作诊断。
 *
 * 取值见 `SeoPushService::markFailed()`。本列新增前落库的失败行为空串（不回填：旧诊断串语言不定，猜不准）。
 *
 * up/down 都先查列在不在，重复执行不出错（迁移幂等）；down 删列，可逆。
 */
final class AddErrorCodeToSeoPushTaskTable extends Migrator
{
    public function up(): void
    {
        $table = $this->table('seo_push_task');
        if (!$table->hasColumn('error_code')) {
            $table->addColumn('error_code', 'string', [
                'limit'   => 32,
                'null'    => false,
                'default' => '',
                'after'   => 'response_status',
                'comment' => '失败原因码（timeout/client_error/server_error/connection_failed/blocked/invalid_response/rejected/not_accepted），非失败行与历史行为空串',
            ])->update();
        }
    }

    public function down(): void
    {
        $table = $this->table('seo_push_task');
        if ($table->hasColumn('error_code')) {
            $table->removeColumn('error_code')->update();
        }
    }
}
