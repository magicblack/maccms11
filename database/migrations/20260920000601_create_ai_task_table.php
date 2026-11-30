<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * AI 调用任务表（阶段 16「AI 与数据分析」计划任务包 16C「AI 基础设施」，
 * v11 取舍 2/3/4）：登记一次"发起 AI 调用"的请求，真正的出站调用在队列
 * `ai.task`（`app\common\job\Ai\TaskJob`）里异步执行。
 *
 * 本表是**通用基础设施表**，不含任何业务语义字段（不知道调用方是为了
 * 生成 SEO 标题还是内容摘要）——阶段 16D「AI 标注与 SEO 建议」的
 * `ai_suggestion` 表会引用本表的 `id`（`ai_task_id`）追溯"当时用的是
 * 哪次调用、哪个提示词版本、花了多少钱"，业务字段（内容标识、建议类型、
 * 采纳状态）落在那张表，不在这里。
 *
 * `status`：0=queued（已登记，等待队列消费）1=processing（worker 正在
 * 处理，或曾经处理但因可重试网络错误 release() 后等待重投）2=done（调用
 * 成功）3=failed（失败，见 `error`——网络错误分类耗尽重试、SSRF 拦截、
 * 响应格式不可用、按日花费上限已达标、未预期异常）。状态机单向流转
 * （queued→processing→done/failed），`app\common\service\ai\AiJobService`
 * 的每一次状态转移都是条件更新（`WHERE id=? AND status=<期望的旧值>`，
 * 8B 既定幂等范式），未生效即静默跳过。
 *
 * `prompt`/`output` 用 `text` 且 `limit => 16777215`（即 MySQL
 * `mediumtext`，Phinx 的类型名只认 `text`/`integer` 等抽象类型，实际列
 * 类型由 `limit` 决定——同 `20260910000004_create_vod_tables.php` 等既有
 * 迁移的写法），提示词与补全结果都可能是较长文本，应用层已有 8000 字符的
 * 入队上限，这里只是不在数据库层面再设一个比应用层更紧的限制。`secret`
 * （API 密钥）不落在本表——本表不存任何
 * 请求/响应的凭据信息，密钥只存在于 `config` 表（scope `ai`），调用时
 * 现读现用，不冗余到每一行任务记录里（减少密钥落库的面）。
 *
 * 不加外键（与全仓库既有风格一致）。
 */
final class CreateAiTaskTable extends Migrator
{
    public function change(): void
    {
        $this->table('ai_task', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => 'AI 调用任务（登记 + 队列异步执行 + 按 NetworkErrorKind 分类重试 + 三重上限）'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '任务 ID，供 16D ai_suggestion.ai_task_id 引用'])
            ->addColumn('status', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '任务状态 0=queued 1=processing 2=done 3=failed'])
            ->addColumn('driver', 'string', ['limit' => 20, 'null' => false, 'comment' => '发起时 config.ai.driver 的值（AiDriverRegistry 登记值）'])
            ->addColumn('model', 'string', ['limit' => 100, 'null' => false, 'comment' => '发起时 config.ai.model 的值'])
            ->addColumn('prompt', 'text', ['limit' => 16777215, 'null' => false, 'comment' => '实际发送的提示词正文'])
            ->addColumn('prompt_version', 'string', ['limit' => 40, 'null' => false, 'comment' => '提示词模板版本号，采纳记录（16D）据此追溯效果回归'])
            ->addColumn('max_output_tokens', 'integer', ['signed' => false, 'null' => false, 'comment' => '本次调用实际生效的输出 token 上限（已经过 AiBudgetGuard::clampOutputTokens() 钳制）'])
            ->addColumn('output', 'text', ['limit' => 16777215, 'null' => true, 'default' => null, 'comment' => '调用成功后的补全文本'])
            ->addColumn('output_tokens', 'integer', ['signed' => false, 'null' => true, 'default' => null, 'comment' => '调用成功后驱动解出的真实输出 token 数'])
            ->addColumn('cost_cents', 'integer', ['signed' => false, 'null' => true, 'default' => null, 'comment' => '调用成功后按 cost_per_1k_output_tokens_cents 折算的本次花费（分）'])
            ->addColumn('error', 'text', ['null' => true, 'default' => null, 'comment' => '失败原因/最近一次重试前的临时错误（含网络错误分类文案，见 app\\common\\service\\http\\NetworkErrorKind），不得含密钥明文'])
            ->addColumn('attempts', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '可重试网络错误的累计次数'])
            ->addColumn('context', 'string', ['limit' => 500, 'null' => true, 'default' => null, 'comment' => '调用方自行编码的关联信息（如内容标识），本表不解释其内容'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '登记时间'])
            ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '最后一次状态转移时间'])
            ->addIndex(['status'], ['name' => 'idx_status'])
            ->addIndex(['created_at'], ['name' => 'idx_created_at'])
            ->create();
    }
}
