<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 第三方应用配额用量的每日归档（阶段 15「API 平台」计划任务包 15C
 * 「配额与限流」，v11 取舍 3）。
 *
 * **配额判定本身完全不落 MySQL**：`OpenApiQuotaService::assertWithinLimits()`
 * 只操作 Valkey 固定窗口计数器（复用 `SocialRateLimiter::incrementFixedWindow()`），
 * 请求期间不产生任何 `open_app_quota_daily` 的 INSERT/UPDATE（验收标准第
 * 10 条）。本表只是**归档快照**：`php think open-app-quota:archive` 定期
 * 把 Valkey 当天/近几天的计数值整体覆盖写进来，供 `GET
 * /admin/open-apps/{id}/usage` 端点查询较早日期的历史数据（当天的数据
 * 该端点直接读 Valkey 实时值，不依赖归档是否已跑，见
 * `app\admin\controller\OpenApp::usage()`）。
 *
 * `(app_id, date)` 唯一索引：归档命令用 `INSERT ... ON DUPLICATE KEY
 * UPDATE` 整体覆盖写（不是累加），重复对同一天跑归档幂等（同一次 Valkey
 * 快照值写多少次，落库结果都相同）。`date` 存 `YYYYMMDD` 整数而不是
 * `DATE` 类型——直接对应 `OpenApiQuotaService::usageOn()` 的 `Ymd` 格式，
 * 避免归档命令与查询两端各自转换一次日期类型。
 *
 * 不设保留期清理命令：应用数量级是十到百（同 `open_app` 表既有注释），
 * 每个应用每天一行，一年至多约 36500 行（100 个应用），规模远小于需要
 * 定期归档清理的 `open_app_log`，保留全部历史用于长期用量趋势查看，不
 * 引入本阶段未要求的额外清理任务。
 *
 * 不加外键（与全仓库既有风格一致），`app_id` 不冗余 `app_key`——本表只服务
 * 内部 `usage` 端点查询，不像 `open_app_log` 需要在应用被删除后仍可用
 * `app_key` 追溯调用方身份。
 */
final class CreateOpenAppQuotaDailyTable extends Migrator
{
    public function change(): void
    {
        $this->table('open_app_quota_daily', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '第三方应用配额用量按日归档（阶段 15C，Valkey 计数的定期落库快照）'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '归档行 ID'])
            ->addColumn('app_id', 'biginteger', ['signed' => false, 'null' => false, 'comment' => '冗余 open_app.id，不加外键'])
            ->addColumn('date', 'integer', ['signed' => false, 'null' => false, 'comment' => '归档日期，YYYYMMDD（Asia/Shanghai 日历日，与 OpenApiQuotaService::usageOn() 的 Ymd 格式一致）'])
            ->addColumn('used', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '当天进入配额判断阶段的请求数（含超额那一次与之后重试的每一次，见 OpenApiQuotaService 类文档）'])
            ->addColumn('rejected', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '当天因超额被拒绝的请求数，used 的子集'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '本行首次归档写入时间'])
            ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '本行最后一次归档覆盖写入时间'])
            ->addIndex(['app_id', 'date'], ['name' => 'uk_app_id_date', 'unique' => true])
            ->create();
    }
}
