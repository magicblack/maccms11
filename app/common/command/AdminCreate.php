<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\exception\ApiException;
use app\common\service\AdminBootstrapService;
use InvalidArgumentException;
use think\console\Command;
use think\console\Input;
use think\console\input\Argument;
use think\console\input\Option;
use think\console\Output;

/**
 * `php think admin:create <name> [--generate]`（阶段 18O「首个管理员与
 * 后台界面入口」计划，2026-09-23 返工：撤回 `--password` 选项）：建一个
 * 超级管理员账号。
 *
 * 建号首个管理员是服务器上台账号进不去的唯一解——`admin` 表 0 行时，
 * 后台管理接口 `AdminManageService::create()` 要求先登录，本命令是唯一
 * 能绕过这个死锁的入口，见 `app\common\service\AdminBootstrapService`
 * 类文档。
 *
 * **口令不接受命令行参数**（沿用阶段 7B 旧版 `admin:create` 的既有安全
 * 假设，本次返工前一版一度改成 `--password` 选项，是派单的错误，已撤回）：
 * 命令行参数会进入进程列表（`ps aux` 全用户可见）与 shell 历史文件，在
 * 服务器上是实打实的口令泄露面，`--generate`（自动生成、只在输出里显示
 * 一次）已经覆盖"不方便交互输入"这个场景，没有必要再开一个会泄露的口子。
 *
 * 两种口令来源，二选一：
 * - 不带 `--generate`：沿用旧版交互式读取——TTY 下走提示 + `stty -echo`
 *   隐藏输入，非 TTY（管道/自动化）从 STDIN 读一行；读到空串视为口令
 *   为空，非 0 退出并提示可以改用 `--generate`。
 * - 带 `--generate`（布尔开关）：自动生成一个 24 位随机强口令，
 *   **只在这次命令输出里显示一次**，不写日志、不写文件。
 *
 * 两种来源的口令都要过 `PasswordPolicy::validate()`——手工交互输入的也
 * 不例外（生成的口令天然满足，见 `AdminBootstrapService`）。
 *
 * 业务逻辑（唯一性判定、口令生成/哈希、写审计）全部在
 * `AdminBootstrapService`，本类只做参数解析、交互式读取、调用与输出——
 * 同 `app\common\command\AuditPrune` 既有写法。
 */
final class AdminCreate extends Command
{
    protected function configure(): void
    {
        $this->setName('admin:create')
            ->addArgument('name', Argument::REQUIRED, '管理员登录账号')
            ->addOption(
                'generate',
                null,
                Option::VALUE_NONE,
                '自动生成一个随机强口令，仅在本次命令输出中显示一次；不加此项则走交互式输入（TTY 提示或 STDIN 一行）',
            )
            ->setDescription('创建超级管理员账号（php think admin:create <name> [--generate]）');
    }

    protected function execute(Input $input, Output $output): int
    {
        $name     = (string) $input->getArgument('name');
        $generate = (bool) $input->getOption('generate');

        $password = null;
        if (!$generate) {
            $password = $this->readPassword($output);

            if ($password === '') {
                $output->writeln('<error>口令不能为空（可以加 --generate 让命令自动生成一个随机强口令）</error>');

                return 1;
            }
        }

        try {
            $result = app(AdminBootstrapService::class)->createSuperAdmin($name, $password);
        } catch (InvalidArgumentException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return 1;
        } catch (ApiException) {
            $output->writeln('<error>口令强度不足：长度需在 8-72 之间，且同时包含字母与数字</error>');

            return 1;
        }

        $output->writeln(sprintf('<info>创建成功：%s（超级管理员，id=%d）</info>', $name, $result['id']));

        if ($result['generated']) {
            $output->writeln('');
            $output->writeln('自动生成的口令（仅显示这一次，请立即保存，不会再次显示）：');
            $output->writeln($result['password']);
        }

        return 0;
    }

    /**
     * 与阶段 7B 旧版逐字一致：TTY 下隐藏回显提示输入，非 TTY 从 STDIN
     * 读一行（供自动化脚本用管道喂口令）。
     */
    private function readPassword(Output $output): string
    {
        if (stream_isatty(STDIN)) {
            $output->write('设置口令：', false);

            shell_exec('stty -echo 2>/dev/null');

            try {
                $password = fgets(STDIN);
            } finally {
                // 必须放 finally：fgets() 之后、恢复回显之前的任何异常/中断都不能
                // 让终端卡在「不回显」状态（审核 P2 决议第 13 条）。
                shell_exec('stty echo 2>/dev/null');
            }

            $output->writeln('');

            return self::stripLineEnding((string) $password);
        }

        return self::stripLineEnding((string) fgets(STDIN));
    }

    /**
     * 只去掉 fgets() 读到的行结束符（\r\n 或 \n），不用 trim()——trim() 会连
     * 口令首尾的空格一起吃掉，而空格是合法的口令字符（审核 P2 决议第 13 条）。
     */
    private static function stripLineEnding(string $value): string
    {
        return rtrim($value, "\r\n");
    }
}
