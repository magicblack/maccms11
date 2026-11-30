<?php

declare(strict_types=1);

namespace migration\support;

use app\common\command\CacheBumpShapes;
use app\common\command\ClassRecount;
use app\common\command\ConfigCacheBump;
use app\common\command\MeiliReindex;
use app\common\command\QualityRebuild;
use app\common\command\SitemapBuild;
use app\common\command\TagRecount;
use app\common\command\UserProfileCalc;
use app\common\service\ConfigService;
use migration\Report;
use migration\ReportCode;
use think\console\Input;
use think\console\Output;

/**
 * ：迁移完成后的后续操作——`v10:migrate` 全量运行结束时与 `v10:post-migrate` 共用。
 *
 * 迁移步骤直接写库，不经过各 Service 的保存钩子，Meili 同步、缓存失效、派生数据都不会被触发。
 * 逐条取舍与顺序见  第一节。
 *
 * 调用方式与 scheduler 相同：直接 `app(<命令类>)->run(new Input(<参数>), new Output('buffer'))`
 * （`ScheduleTick::runOne()` 的既有写法），不复制任何命令逻辑。单个操作失败不中断后面的操作，
 * 每个失败记一条 error，detail 写明单独重试的命令。
 */
final class PostMigrate
{
    private const STEP = 'post_migrate';

    /** 输出末尾最多带进报告的行数。 */
    private const OUTPUT_TAIL_LINES = 5;

    /**
     * @return list<array{name: string, class: class-string<\think\console\Command>, args: list<string>}>
     */
    public static function operations(): array
    {
        return [
            ['name' => 'config:cache-bump', 'class' => ConfigCacheBump::class, 'args' => []],
            ['name' => 'cache:bump-shapes', 'class' => CacheBumpShapes::class, 'args' => []],
            ['name' => 'tag:recount', 'class' => TagRecount::class, 'args' => []],
            ['name' => 'class:recount', 'class' => ClassRecount::class, 'args' => []],
            ['name' => 'meili:reindex', 'class' => MeiliReindex::class, 'args' => []],
            ['name' => 'quality:rebuild', 'class' => QualityRebuild::class, 'args' => ['--scope=all']],
            ['name' => 'user:profile-calc', 'class' => UserProfileCalc::class, 'args' => []],
            ['name' => 'sitemap:build', 'class' => SitemapBuild::class, 'args' => []],
        ];
    }

    public static function run(Report $report, Output $output): void
    {
        foreach (self::operations() as $operation) {
            $command = trim($operation['name'] . ' ' . implode(' ', $operation['args']));

            $skip = self::skipReason($operation['name']);
            if ($skip !== null) {
                $report->info(self::STEP, ReportCode::POST_MIGRATE_SKIPPED, $operation['name'], 0, "{$command} 已跳过：{$skip}");
                $output->writeln("后续操作 {$command}：跳过（{$skip}）");

                continue;
            }

            $output->writeln("后续操作 {$command}：开始");
            $started = microtime(true);
            $buffer  = new Output('buffer');
            try {
                $exit  = app($operation['class'])->run(new Input($operation['args']), $buffer);
                $error = $exit === 0 ? null : "退出码 {$exit}";
            } catch (\Throwable $e) {
                $error = get_class($e) . ': ' . $e->getMessage();
            }
            $elapsed = sprintf('%.1f', microtime(true) - $started);

            if ($error === null) {
                $report->info(self::STEP, ReportCode::POST_MIGRATE_DONE, $operation['name'], 0, "{$command} 完成，耗时 {$elapsed} 秒");
                $output->writeln("后续操作 {$command}：完成，耗时 {$elapsed} 秒");

                continue;
            }

            $tail = self::tail($buffer->fetch());
            $report->error(self::STEP, ReportCode::POST_MIGRATE_FAILED, $operation['name'], 0, "{$command} 失败（{$error}）；单独重试：php think {$command}" . ($tail === '' ? '' : "；输出末尾：{$tail}"));
            $output->writeln("<error>后续操作 {$command}：失败（{$error}），单独重试：php think {$command}</error>");
        }
    }

    private static function skipReason(string $name): ?string
    {
        if ($name === 'meili:reindex' && !(bool) (app(ConfigService::class)->get('meili')['enabled'] ?? false)) {
            return '未启用 Meilisearch（meili.enabled=false），站内搜索走 MySQL，不需要索引';
        }

        return null;
    }

    private static function tail(string $text): string
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", strip_tags($text))), static fn (string $line): bool => $line !== ''));

        return implode(' / ', array_slice($lines, -self::OUTPUT_TAIL_LINES));
    }
}
