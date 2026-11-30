<?php

declare(strict_types=1);

namespace app\common\command;

use migration\ProgressReporting;
use migration\Report;
use migration\ReportCode;
use migration\StepRegistry;
use migration\support\MigrationLock;
use migration\support\PostMigrate;
use migration\support\ReportFiles;
use migration\support\V10AccountAudit;
use migration\support\V10ConnectionProbe;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

/**
 * `php think v10:migrate [--step=<name>] [--report=<path>]`（计划「命令」一节）。
 * 幂等：主数据 `INSERT ... ON DUPLICATE KEY UPDATE`，保留 v10 自增 id，可重复执行。
 *
 * 退出码：报告里有任何 error 级条目就退出 1，warn/info 不影响。此前行级 error
 * （如 type_mid_invalid，脏行被拒绝、其它行照常写入）不影响退出码，站长看到「迁移完成」、退出 0，
 * 以为全部迁入。`GUARD_ERROR_CODES` 现在只用来区分「整步被拒绝、一行没写」（终端打印「步骤 X 被拒绝」）
 * 与「步骤跑完但有行级 error」（「已迁移步骤：X（N 个 error）」）。整步被拒绝的几类见
 * `migration\support\TargetGuard`/`MigrationLock`/`*Step::upsertVerified()` 的类文档。
 *
 * 报告：不传 `--report` 也会写到系统临时目录（`ReportFiles`），并在旁边写一份中文 Markdown「需要你处理的事项」。
 *
 * 各步骤的事务相互独立（独立审核第三轮 P3-11）：某一步骤失败不影响其它步骤，
 * 也不会阻止后续重跑——已经成功的步骤账本已落库，重跑时该步骤会正常识别为
 * "幂等重复执行"（数据未变则 CHECKSUM 不变），失败的步骤修好问题后重跑即可
 * 自然衔接上，不需要额外的"续跑"命令或参数。
 *
 * 发布后 QA 修复（<部署服务器> 服务器 QA，未配置 V10_DB_*）：源库整体连不上时此前
 * 会让三个步骤各自触发同一个连接异常、各打印一次"迁移失败，已整步回滚"，
 * 报告里却没有任何 error 条目、汇总行仍然叫"迁移完成"。现在分两层处理——
 * 拿锁前先探测一次源库连接（V10ConnectionProbe，与 v10:precheck 同一口径），
 * 连不上直接报 v10_connection_failed 并退出，不再逐步失败三次；探测通过之后
 * 某一步骤仍然真正失败（连接以外的原因，如数据/schema 错误）时，第二层
 * 兜底把异常记成 step_failed 写进报告——两层都做，不是二选一。
 */
final class V10Migrate extends Command
{
    /** 分块步骤每处理这么多块打印一行进度。 */
    private const PROGRESS_EVERY_CHUNKS = 10;

    private const GUARD_ERROR_CODES = [
        ReportCode::CONTENT_I18N_KEY_COLLISION,
        ReportCode::CONTENT_I18N_TABLE_MISSING,
        // ：文件没搬成功（写入失败/大小不符）会让旧图裂，必须让命令退出非 0。
        ReportCode::UPLOAD_FILE_VERIFY_FAILED,
        ReportCode::TARGET_NOT_EMPTY,
        ReportCode::TARGET_CONFLICT,
        ReportCode::TARGET_MODIFIED,
        ReportCode::TARGET_DELETED,
        ReportCode::LOCK_NOT_ACQUIRED,
        ReportCode::UNIQUE_KEY_COLLISION,
        // ：源库订单号/卡号重复会撞 v11 唯一索引，整步不写，同样让命令退出非 0。
        ReportCode::ORDER_CODE_DUPLICATE,
        ReportCode::CARD_NO_DUPLICATE,
        ReportCode::SHARE_LOG_DATE_DUPLICATE,
        ReportCode::TASK_LOG_DATE_DUPLICATE,
        // 阶段 2E1：v10 配置文件含 token 白名单以外的内容，整个文件被拒绝——
        // 与上面几类一样是"该步骤本次运行整体不可信、不写入任何行"，因此也让
        // 命令整体退出非 0（E1-3：迁移报 v10_config_file_unsafe，退出码非 0，
        // 其它步骤照常执行）。
        ReportCode::V10_CONFIG_FILE_UNSAFE,
        // 独立审核 P1-1：批内规范化 code 冲突（见
        // migration\support\DictionaryCode::guardNoCollisions() 类文档），
        // 同样是"该步骤本次运行整体不可信、不写入任何行"，退出码非 0。
        ReportCode::DICT_CODE_COLLISION,
        ReportCode::THEME_CONFIG_INVALID,
    ];

    protected function configure(): void
    {
        $this->setName('v10:migrate')
            ->addOption('step', null, Option::VALUE_OPTIONAL, '只跑指定步骤（type|type_i18n|admin|user_group|user|user_oauth|player|play_server|downloader|vod_audit_rule|vod|vod_i18n|vod_play_fail|art|art_i18n|manga|manga_i18n|actor|actor_i18n|role|topic|topic_i18n|website|website_i18n|link|link_i18n|live_category|live|live_i18n|task_i18n|ulog|ulog_unlock|plog|visit|coupon|coupon_user|seckill|seckill_user|mall_goods|mall_order|order|card|cash|comment|gbook|share_log|danmaku|user_follow|user_pm|notify|notify_read|task|task_log|sign_log|sign_milestone|sign_milestone_log|dynamic|user_access_log|search_query_log|monitor_abnormal_access|legacy_tables|custom_resource_site|collect|cj_node|cj_content|cj_history|custom_schedule_task|theme_display|collect_rule_config|template_market_config|monitor_user_access|ip_block|ai_seo_config|seo_ai_result|...）；task_i18n 需要任务主表已迁入')
            ->addOption('report', null, Option::VALUE_OPTIONAL, '报告 JSON 输出路径（同目录另写一份同名 .md 中文待办；不传时写到系统临时目录）')
            ->addOption('v10-root', null, Option::VALUE_OPTIONAL, 'v10 站点根目录，覆盖 .env 的 V10_SITE_ROOT（字典与 custom_schedule_task 文件步骤用）')
            ->addOption('skip-post', null, Option::VALUE_NONE, '全量运行结束后不执行后续操作（分步迁移时用，全部步骤完成后运行 v10:post-migrate）')
            ->addOption('chunk', null, Option::VALUE_OPTIONAL, '分块大小（仅对分块步骤生效，如 vod）；1-2000，默认 500')
            ->setDescription('执行 v10 → v11 数据迁移（幂等，可重复执行）')
            ->setHelp(
                '幂等：按 v10 自增 id 落库，重复执行不会重复插入。'
                . "\n\n"
                . '重要：上线后被站点所有者修改过的目标行（启用账号、改密码、改授权、改分类名等）'
                . "\n"
                . '不会被重跑覆盖——本命令会检测目标行内容是否与上次迁移时的账本记录一致，'
                . "\n"
                . '不一致就整步拒绝执行（错误码 target_modified），不提供覆盖开关；'
                . "\n"
                . '同样，如果站点所有者直接删除了曾经迁移过的目标行，重跑也不会把它悄悄恢复'
                . "\n"
                . '回来（错误码 target_deleted），口径与 target_modified 一致，同样不提供覆盖开关；'
                . "\n"
                . '需要重新迁移某一行时，先备份 config 表和对应目标表。账本在 config 表，scope 为 migration，name 为 v10.步骤名。' . "\n"
                . '被站长删掉的行：从账本摘掉该 id 后重跑，会按源库写回。' . "\n"
                . '目标表多出来的行：确认不需要后删掉该行及关联数据，再重跑。' . "\n"
                . '被站长改过的行：删掉该行及关联数据，并从账本摘掉该 id，再重跑。'
                . "\n\n"
                . '影片迁移期间（vod/vod_i18n/vod_play_fail）请先停掉 scheduler 与队列 worker：'
                . "\n"
                . '2D1 的播放失败缓冲批量刷写等异步任务与本命令不互斥，同时运行可能互相覆盖。',
            );
    }

    protected function execute(Input $input, Output $output): int
    {
        $report   = new Report();
        $onlyStep = $input->getOption('step');
        $onlyStep = is_string($onlyStep) && $onlyStep !== '' ? $onlyStep : null;

        $v10Root = $input->getOption('v10-root');
        $v10Root = is_string($v10Root) && $v10Root !== '' ? $v10Root : null;

        // 未匹配到任何步骤是纯粹的入参校验问题，跟"要不要持锁"无关——先算出
        // 这次实际要跑哪些步骤，算不出来直接返回，不去抢锁（独立审核第四轮 P3-4）。
        $stepsToRun = array_values(array_filter(
            StepRegistry::all($this->app, $v10Root),
            static fn (\migration\Step $step): bool => $onlyStep === null || $step->name() === $onlyStep,
        ));

        if ($stepsToRun === []) {
            $output->writeln('<error>未匹配到任何步骤：' . (string) $onlyStep . '</error>');

            return 1;
        }

        // 阶段 2E2「v10 影片迁移」计划做法第 2 条：`--chunk` 只对实现了
        // `ChunkConfigurable` 的步骤（目前只有 `vod`）生效，其它步骤忽略这个
        // 选项——`Step` 接口本身不加这个方法，2E1 的字典步骤不用跟着改签名。
        $chunkOption = $input->getOption('chunk');
        if (is_string($chunkOption) && $chunkOption !== '' && ctype_digit($chunkOption)) {
            foreach ($stepsToRun as $step) {
                if ($step instanceof \migration\ChunkConfigurable) {
                    $step->setChunkSize((int) $chunkOption);
                }
            }
        }

        // 发布后 QA 修复：拿锁前先探测一次源库连接，连不上直接按 v10:precheck
        // 同一口径报错退出，不再让下面三个步骤各自触发同一个连接异常、各打印
        // 一次"已整步回滚"（见 V10ConnectionProbe 类文档）。
        if (!V10ConnectionProbe::check($report)) {
            $output->writeln('<error>无法连接 v10 源库，请检查 .env 的 V10_DB_*</error>');

            return $this->finish($report, $input, $output);
        }

        // 独立审核第四轮 P3-4：互斥锁的粒度改为整次运行只加一次（覆盖本次
        // 要跑的全部步骤的"判定 + 写入"），而不是像第三轮 P3-7 那样每个步骤各自
        // 加锁——各步骤 run() 里已经不再调用 MigrationLock::run()。
        MigrationLock::run($report, 'migrate', function () use ($stepsToRun, $report, $output): void {
            foreach ($stepsToRun as $step) {
                $this->runStep($step, $report, $output);
            }
        });

        // 独立审核第三轮 P2-6/第四轮 P3-5：migrate 也跑一次 v10 源库账号权限
        // 审计，warn 不影响退出码。
        (new V10AccountAudit())->check($report);

        // 目标库覆盖保护命中时把 code 打到 stdout：运维日志里不应该只看到一个笼统的失败码。
        foreach ($report->entries() as $entry) {
            if (in_array($entry['code'], self::GUARD_ERROR_CODES, true)) {
                $output->writeln(sprintf('<error>[%s] %s: %s</error>', $entry['step'], $entry['code'], $entry['detail']));
            }
        }

        $this->postMigrate($report, $input, $output, $onlyStep);

        return $this->finish($report, $input, $output);
    }

    /**
     * ：全量运行（不带 `--step`、不带 `--skip-post`）且没有步骤整步失败时，执行迁移后续操作
     * （`PostMigrate`：缓存失效、计数、Meili 重建、质量分、画像、sitemap）。行级 error 不阻止——
     * 真实站点几乎总有几条脏数据，若因此不重建索引，站长的站内搜索就是空的。
     */
    private function postMigrate(Report $report, Input $input, Output $output, ?string $onlyStep): void
    {
        $hint = '迁移全部完成后运行 php think v10:post-migrate（刷新缓存、重建搜索索引、生成 sitemap 等）';
        if ($onlyStep !== null) {
            $output->writeln("提示：本次只运行了步骤 {$onlyStep}，未执行后续操作；{$hint}");

            return;
        }
        if ((bool) $input->getOption('skip-post')) {
            $output->writeln("提示：已按 --skip-post 跳过后续操作；{$hint}");

            return;
        }
        foreach ($report->entries() as $entry) {
            if ($entry['code'] === ReportCode::STEP_FAILED || in_array($entry['code'], self::GUARD_ERROR_CODES, true)) {
                $output->writeln('<error>有步骤整步失败，未执行后续操作；修好后重跑 v10:migrate，或单独运行 php think v10:post-migrate</error>');

                return;
            }
        }

        PostMigrate::run($report, $output);
    }

    /**
     * ：执行一个步骤并打印开始/结束/进度。步骤新增了整步拒绝类 error 时打印「被拒绝」，
     * 不再无条件打印「已迁移步骤」（此前被 guard 拒绝的步骤也会打印已迁移）。
     */
    private function runStep(\migration\Step $step, Report $report, Output $output): void
    {
        $name    = $step->name();
        $started = microtime(true);
        $before  = count($report->entries());
        $output->writeln('开始步骤：' . $name);

        if ($step instanceof ProgressReporting) {
            $chunks = 0;
            $rows   = 0;
            $step->setProgressCallback(function (int $chunkRows) use ($name, $started, $output, &$chunks, &$rows): void {
                ++$chunks;
                $rows += $chunkRows;
                if ($chunks % self::PROGRESS_EVERY_CHUNKS === 0) {
                    $output->writeln(sprintf('  步骤 %s：已处理 %d 行（%d 块），耗时 %.1f 秒', $name, $rows, $chunks, microtime(true) - $started));
                }
            });
        }

        try {
            $step->run($report);
        } catch (\Throwable $e) {
            // 发布后 QA 修复：连接探测只挡得住"整体连不上"；连接以外的原因导致整步回滚，
            // 也必须记一条 error 进报告，不能只在 stdout 打一行。
            $report->error($name, ReportCode::STEP_FAILED, $name, 0, get_class($e) . ': ' . $e->getMessage());
            $output->writeln('<error>步骤 ' . $name . ' 迁移失败，已整步回滚：' . $e->getMessage() . '</error>');

            return;
        } finally {
            if ($step instanceof ProgressReporting) {
                $step->setProgressCallback(null);
            }
        }

        $added    = array_slice($report->entries(), $before);
        $rejected = array_values(array_unique(array_map(
            static fn (array $entry): string => $entry['code'],
            array_filter($added, static fn (array $entry): bool => in_array($entry['code'], self::GUARD_ERROR_CODES, true)),
        )));
        $errors  = count(array_filter($added, static fn (array $entry): bool => $entry['level'] === Report::LEVEL_ERROR));
        $elapsed = sprintf('，耗时 %.1f 秒', microtime(true) - $started);
        if ($rejected !== []) {
            $output->writeln('<error>步骤 ' . $name . ' 被拒绝，未写入：' . implode('、', $rejected) . '</error>');
        } elseif ($errors > 0) {
            $output->writeln('已迁移步骤：' . $name . "（{$errors} 个 error）" . $elapsed);
        } else {
            $output->writeln('已迁移步骤：' . $name . $elapsed);
        }
    }

    /** 写报告、打印汇总；任何 error → 退出 1。 */
    private function finish(Report $report, Input $input, Output $output): int
    {
        $errors = $report->countByLevel(Report::LEVEL_ERROR);
        $output->writeln(sprintf(
            '统计：info=%d warn=%d error=%d',
            $report->countByLevel(Report::LEVEL_INFO),
            $report->countByLevel(Report::LEVEL_WARN),
            $errors,
        ));

        $path  = $input->getOption('report');
        $files = ReportFiles::write($report, is_string($path) ? $path : null, 'migrate', 'v10 迁移报告');
        $output->writeln('报告已写入：' . $files['json']);
        $output->writeln('待处理事项：' . $files['markdown']);

        $output->writeln($errors > 0 ? "迁移完成，有 {$errors} 个 error 需要处理" : '迁移完成，无 error');

        return $errors > 0 ? 1 : 0;
    }
}
