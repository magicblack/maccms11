<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\service\seo\StaticBuildService;
use InvalidArgumentException;
use RuntimeException;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

/**
 * `php think static:build --scope=<home|type|vod> --limit=N`（阶段 14
 * 「SEO、静态化、多域名」计划任务包 14D「可选静态产物」）：生成 SEO 数据
 * 快照并写入对象存储，业务逻辑全在 `StaticBuildService::build()`，本类
 * 只负责「解析/校验 CLI 参数 → 接 pcntl 中断信号 → 调用 Service → 打印
 * 摘要」。
 *
 * **默认关闭**（计划原文）：`config.static.enabled=false` 时直接拒绝
 * 执行，退出码 1，不产生任何副作用（`StaticBuildService::build()` 在
 * 校验完 scope/limit 合法性之后、真正查询/写入任何数据之前就先检查这个
 * 开关）。
 *
 * **可中断**：`pcntl` 扩展存在时，注册 `SIGINT`/`SIGTERM` 处理器把一个
 * 布尔标志置位，通过闭包传给 `StaticBuildService::build()`；后者在每写完
 * 一个产物后检查一次，检测到即提前结束本次遍历（见该类文档「可中断
 * 语义」）。`pcntl` 不存在的运行环境（未装该扩展）没有优雅中断的能力，
 * 但仍然可以被 `SIGKILL`/直接杀进程安全打断——本命令的产物写入与 manifest
 * 更新本来就设计成"任意时刻被强杀都不会破坏已有数据"（每个产物是独立
 * 完整的一次写入，manifest 与旧产物清理只在整次遍历自然结束后才发生），
 * 优雅信号处理只是让"提前主动结束"这件事也能被同一套一致性保证覆盖，
 * 不是维持一致性的必要条件。
 *
 * **`--limit` 的两层校验（独立审核 P2 返工）**：`resolveLimit()`（CLI 层）
 * 与 `StaticBuildService::build()`（Service 层）各自独立校验
 * `limit >= 1`，是有意的纵深防御而不是遗留重复：`StaticBuildService`
 * 是可以被其它调用方直接实例化调用的一等 Service（本类测试即是如此），
 * 不能假设调用方一定先经过本命令的 CLI 校验。两层的错误消息刻意不同
 * （CLI 层带 `--limit` 前缀，Service 层不带），可用来区分"是哪一层
 * 拦下的"；`execute()` 统一 `catch (RuntimeException | InvalidArgumentException)`，
 * 保证任一层校验被误删/绕过时，冒出来的都还是一条干净的错误提示与
 * 非零退出码，而不是未捕获异常。
 */
final class StaticBuild extends Command
{
    protected function configure(): void
    {
        $this->setName('static:build')
            ->addOption('scope', null, Option::VALUE_REQUIRED, '生成范围：home、type、vod 之一')
            ->addOption('limit', null, Option::VALUE_OPTIONAL, '本次生成的产物数量上限（正整数）；不传则取 config.static.default_limit_<scope>，home 恒为 1、忽略本参数')
            ->setDescription('生成可选静态产物（SEO 数据快照 JSON），写入对象存储；默认关闭，需 config.static.enabled=true');
    }

    protected function execute(Input $input, Output $output): int
    {
        $scope = (string) $input->getOption('scope');
        if (!StaticBuildService::isValidScope($scope)) {
            $output->writeln('<error>--scope 必须是 home、type、vod 之一</error>');

            return 1;
        }

        /** @var \app\common\service\ConfigService $configService */
        $configService = app(\app\common\service\ConfigService::class);
        $static        = $configService->get('static');

        $limit = $this->resolveLimit($input, $scope, $static, $output);
        if ($limit === null) {
            return 1;
        }

        $interrupted = false;
        if (extension_loaded('pcntl')) {
            pcntl_async_signals(true);
            $handler = static function () use (&$interrupted): void {
                $interrupted = true;
            };
            pcntl_signal(SIGINT, $handler);
            pcntl_signal(SIGTERM, $handler);
        }

        /** @var StaticBuildService $service */
        $service = app(StaticBuildService::class);

        try {
            $result = $service->build($scope, $limit, static fn (): bool => $interrupted);
        } catch (RuntimeException | InvalidArgumentException $e) {
            // 独立审核 P2 返工：`resolveLimit()` 已经在调用前把 `--limit<1`
            // 挡掉一次（CLI 层，消息带 `--limit` 前缀），但 `StaticBuildService
            // ::build()` 自身也独立校验 `$limit<1`/`$scope` 合法性并抛
            // `InvalidArgumentException`（Service 是可以被直接调用的一等
            // Service，必须自己守住不变量，不能依赖调用方已经校验过）。
            // 旧版只 catch `RuntimeException`（仅覆盖"总开关关闭"），若
            // `resolveLimit()` 的校验行被误删或被绕过，`InvalidArgumentException`
            // 会未被捕获地冒出来——这里统一接住两种类型，两条防线各自独立
            // 失效都只表现为一条干净的错误提示，不会出现未捕获异常。
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return 1;
        }

        if ($result['skipped_reason'] !== null) {
            $output->writeln('<info>未生成任何产物：' . $result['skipped_reason'] . '</info>');

            return 0;
        }

        $output->writeln(sprintf(
            '<info>scope=%s domain=%s generated=%d limit=%d interrupted=%s</info>',
            $result['scope'],
            (string) $result['domain'],
            $result['generated'],
            $result['limit'],
            $result['interrupted'] ? 'yes' : 'no',
        ));

        return 0;
    }

    /**
     * @param array<string, mixed> $static
     */
    private function resolveLimit(Input $input, string $scope, array $static, Output $output): ?int
    {
        if ($scope === 'home') {
            return 1;
        }

        $option = $input->getOption('limit');
        if ($option === null) {
            return (int) $static['default_limit_' . $scope];
        }

        $filtered = filter_var($option, FILTER_VALIDATE_INT);
        if ($filtered === false || $filtered < 1) {
            $output->writeln('<error>--limit 必须是正整数</error>');

            return null;
        }

        return $filtered;
    }
}
