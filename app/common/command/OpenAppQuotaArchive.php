<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\service\ConfigService;
use app\common\service\openapi\OpenApiQuotaService;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Db;

/**
 * `php think open-app-quota:archive [--days=N]`（阶段 15「API 平台」计划
 * 任务包 15C「配额与限流」，v11 取舍 3）：把 Valkey 里第三方应用的配额
 * 用量/被拒次数计数，按 `open_app` 当前全部应用 × 最近 N 天（含今天）
 * 整体覆盖写进 `open_app_quota_daily`。
 *
 * **不是清理/删除命令**：本命令只写不删，`open_app_quota_daily` 表本身
 * 不设保留期（见该表迁移文件类文档），因此不存在
 * `OpenAppLogPrune`/`PaymentCallbackLogPrune` 那种"负数天数把阈值算到
 * 未来、`DELETE WHERE < 未来时刻` 清空整张表"的破坏性风险。但 `--days`
 * 的下界/上界仍然必须钳制并有专门用例（「形态一」的口径不只
 * 针对删除类命令）：`--days<=0` 时 `for ($offset = 0; $offset < $days;
 * $offset++)` 循环零次执行，命令"成功"退出却**完全没有归档任何一天**
 * ——如果调用方（人工或 scheduler）没有注意到这个空转，会误以为归档
 * 已经按计划执行，`usage` 端点对早于当天、尚未被正确归档的日期会一直
 * 返回 0，且这个静默失败不会反映在退出码上。因此显式校验
 * `[MIN_DAYS, MAX_DAYS]`，越界一律拒绝执行（退出码 1），不做"钳到边界值
 * 再继续跑"的静默纠正——同 `OpenAppLogPrune` 的既定口径（拒绝优于静默
 * 改写调用方的输入）。
 *
 * **幂等**：`INSERT ... ON DUPLICATE KEY UPDATE` 按 `(app_id, date)`
 * 唯一索引整体覆盖写 `used`/`rejected`（不是累加），源头是 Valkey 当前
 * 的计数快照值——同一天重复归档多次，只要 Valkey 侧计数没有变化，落库
 * 结果完全相同；如果 Valkey 侧计数在两次归档之间继续增长（比如"今天"这
 * 一天尚未结束、命令被多次执行），后一次归档会用更新的快照覆盖前一次，
 * 这正是"归档"而不是"每天恰好执行一次的期末结算"的语义。
 *
 * 未显式传 `--days` 时取 `config.open_app.quota_archive_days`（默认 2，
 * 与 `OpenApiQuotaService::QUOTA_KEY_TTL`（2 天）留的余量对应——Valkey
 * key 过期前，归档命令至少有一次机会读到"昨天"的完整计数）。
 */
final class OpenAppQuotaArchive extends Command
{
    private const MIN_DAYS = 1;
    private const MAX_DAYS = 31;

    protected function configure(): void
    {
        $this->setName('open-app-quota:archive')
            ->addOption('days', null, Option::VALUE_OPTIONAL, sprintf('归档最近 N 天（含今天）的配额用量，%d-%d 之间的整数', self::MIN_DAYS, self::MAX_DAYS))
            ->setDescription('把 Valkey 里第三方应用的配额用量/被拒次数计数归档进 open_app_quota_daily（幂等，按 app_id+date 整体覆盖写）');
    }

    protected function execute(Input $input, Output $output): int
    {
        $daysOption = $input->getOption('days');
        if ($daysOption === null) {
            /** @var ConfigService $configService */
            $configService = app(ConfigService::class);
            $days          = (int) $configService->get('open_app')['quota_archive_days'];
        } else {
            $filtered = filter_var($daysOption, FILTER_VALIDATE_INT);
            if ($filtered === false || $filtered < self::MIN_DAYS || $filtered > self::MAX_DAYS) {
                $output->writeln(sprintf('<error>--days 必须是 %d-%d 之间的整数</error>', self::MIN_DAYS, self::MAX_DAYS));

                return 1;
            }
            $days = $filtered;
        }

        /** @var OpenApiQuotaService $quotaService */
        $quotaService = app(OpenApiQuotaService::class);

        /** @var array<int, int> $appIds */
        $appIds = Db::name('open_app')->column('id');

        $now      = time();
        $archived = 0;

        for ($offset = 0; $offset < $days; $offset++) {
            $ymd = date('Ymd', $now - $offset * 86400);

            foreach ($appIds as $appId) {
                $usage = $quotaService->usageOn((int) $appId, $ymd);
                $this->upsert((int) $appId, (int) $ymd, $usage['used'], $usage['rejected']);
                $archived++;
            }
        }

        $output->writeln(sprintf('<info>已归档 %d 天 x %d 个应用，共 %d 行</info>', $days, count($appIds), $archived));

        return 0;
    }

    private function upsert(int $appId, int $date, int $used, int $rejected): void
    {
        $now = date('Y-m-d H:i:s');

        // MySQL 8.0.19+ 的 `AS new` 别名写法（本仓库最低要求 MySQL 8.4，
        // 见 「环境」一节），同 VodPlayFailFlusher 既有写法；与
        // 该类不同的是这里是整体覆盖（`= new.xxx`），不是累加。
        /** @var \think\db\PDOConnection $connection */
        $connection = Db::connect();
        $connection->execute(
            <<<'SQL'
                INSERT INTO `open_app_quota_daily`
                    (`app_id`, `date`, `used`, `rejected`, `created_at`, `updated_at`)
                VALUES
                    (:app_id, :date, :used, :rejected, :created_at, :updated_at)
                AS new
                ON DUPLICATE KEY UPDATE
                    `open_app_quota_daily`.`used` = new.`used`,
                    `open_app_quota_daily`.`rejected` = new.`rejected`,
                    `open_app_quota_daily`.`updated_at` = new.`updated_at`
                SQL,
            [
                'app_id'     => $appId,
                'date'       => $date,
                'used'       => $used,
                'rejected'   => $rejected,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        );
    }
}
