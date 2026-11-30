<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\util\ThemeRenderer;
use think\console\Command;
use think\console\Input;
use think\console\Output;

/**
 * `php think theme:compile`：构建期把内建主题包与 PB kit 共享片段预编译成 Twig 缓存，
 * 写入 {@see ThemeRenderer::compiledPath()}；运行期只读（规范第四章「编译缓存构建期产出，随制品分发，运行期只读」）。
 *
 * 由 `docker/release/build.inc.sh` 在生成完整性清单之前调用。每次先清空目标目录再全量编译，重复执行结果相同。
 * 任一模板编译失败时列出失败模板、退出码 1。
 */
final class ThemeCompile extends Command
{
    protected function configure(): void
    {
        $this->setName('theme:compile')
            ->setDescription('构建期预编译内建主题包的 Twig 模板（运行期只读）');
    }

    protected function execute(Input $input, Output $output): int
    {
        $result = ThemeRenderer::precompile($this->app);
        foreach ($result['failed'] as $name => $message) {
            $output->writeln(sprintf('<error>编译失败 %s：%s</error>', $name, $message));
        }
        $output->writeln(sprintf('已编译 %d 个模板，失败 %d 个，输出目录 %s', $result['compiled'], count($result['failed']), ThemeRenderer::compiledPath($this->app)));

        return $result['failed'] === [] ? 0 : 1;
    }
}
