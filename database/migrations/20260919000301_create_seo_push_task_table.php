<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * SEO 推送任务表（阶段 13「系统设置与外部整合」计划任务包 13E「SEO 推送」，
 * v11 取舍 9）：登记一次「把某个站内 URL 推送给某个搜索引擎」的任务，真正
 * 的出站请求在队列 `seo.push`（`app\common\job\Seo\PushJob`）里异步执行。
 *
 * `endpoint` 只允许 `app\common\service\seo\SeoEndpointRegistry` 登记过的
 * 代码（`baidu`/`bing`），目标端点 URL 本身是代码常量，不落库、不接受
 * 请求方传入任意 URL（取舍 9：避免后台变成可控目标的出站请求器）。
 *
 * `status`：0=queued（已登记，等待队列消费）1=done（推送成功）
 * 2=failed（失败，见 `error_message`；按 `NetworkErrorKind` 分类重试用尽，
 * 或命中不可重试错误——ClientError/响应解析失败/`BlockedUrlException`）。
 * 没有 `running` 中间态——推送是一次幂等的轻量 HTTP 调用（重复推送对
 * 搜索引擎语义上无害，不像备份任务那样"重来一遍"代价高——参见
 * `db_backup_task` 的 `claim()` 状态机），think-queue at-least-once 重投时
 * 只需按 `status=0` 判断"是否已经处理完"即可安全跳过，不需要 crash 检测。
 *
 * 每日配额（取舍 9）用本表 `created_at` 落在当天的行数现查现算
 * （`SeoPushService::register()` 事务内 `SELECT COUNT(*) ... FOR UPDATE`），
 * 不另建计数器表——配额窗口固定是"服务器本地日历日"，用行数据本身就能
 * 算，不需要额外维护一份可能与实际行数脱节的计数状态。
 *
 * 不加外键（与全仓库既有风格一致）。
 */
final class CreateSeoPushTaskTable extends Migrator
{
    public function change(): void
    {
        $this->table('seo_push_task', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => 'SEO 推送任务（登记 + 队列异步执行 + 按 NetworkErrorKind 分类重试）'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '任务 ID'])
            ->addColumn('endpoint', 'string', ['limit' => 20, 'null' => false, 'comment' => '推送目标端点代码（SeoEndpointRegistry 登记值，如 baidu/bing），目标 URL 本身是代码常量不落库'])
            ->addColumn('url', 'string', ['limit' => 500, 'null' => false, 'comment' => '被推送的站内内容 URL'])
            ->addColumn('status', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '任务状态 0=queued 1=done 2=failed'])
            ->addColumn('response_status', 'smallinteger', ['signed' => false, 'null' => true, 'default' => null, 'comment' => '推送成功时目标端点返回的 HTTP 状态码'])
            ->addColumn('error_message', 'text', ['null' => true, 'default' => null, 'comment' => '失败原因（含网络错误分类文案，见 app\\common\\service\\http\\NetworkErrorKind）'])
            ->addColumn('admin_id', 'biginteger', ['signed' => false, 'null' => true, 'default' => null, 'comment' => '登记该任务的管理员 id -> admin.id'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '登记时间'])
            ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '最后更新时间'])
            ->addIndex(['status'], ['name' => 'idx_status'])
            ->addIndex(['created_at'], ['name' => 'idx_created_at'])
            ->create();
    }
}
