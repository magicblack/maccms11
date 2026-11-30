<?php

declare(strict_types=1);

namespace app\common\job\Schedule;

use app\common\service\schedule\ScheduleRegistry;
use think\console\Input;
use think\console\Output;
use think\facade\Db;
use think\facade\Log;
use think\queue\Job;
use Throwable;

/**
 * 消费队列 `schedule.run`（阶段 12「后台管理全集」计划任务包 12F）：真正
 * 执行 `ScheduleRegistry` 登记的 think 命令，回写 `schedule_run` 的
 * 状态/输出/结束时间，并把 `schedule_lock` 复位为 idle——让下一次手动
 * 触发可以拿到锁。
 *
 * 命令执行方式：直接 `app($commandClass)->run(new Input([]), new
 * Output('buffer'))`——同
 * `tests/Feature/WebPush/PushDispatchDueTest.php` 已验证过的写法（本仓库
 * 对控制台命令的既定测试/调用方式）：`think\console\Command::
 * mergeConsoleDefinition()` 在命令未挂进 `think\Console` 实例（`$this->
 * console` 为 null）时直接短路返回，命令自身 `configure()` 声明的可选
 * 参数/选项按默认值绑定，不需要真的经过 `think\Console::find()` 或
 * `php think` 的入口。保留命令的整型退出码用来判定
 * `schedule_run.status` 是 success 还是 failed，不能只靠"有没有抛异常"
 * 判断——本包登记的 10 个命令都只会 `return 0;`，但看门狗式判定不应该
 * 依赖这个偶然事实。
 */
final class RunJob
{
    /**
     * @param array{run_id: int, key: string} $data
     */
    public function fire(Job $job, array $data): void
    {
        $runId = (int) $data['run_id'];
        $key   = (string) $data['key'];

        $run = Db::name('schedule_run')->where('id', $runId)->find();
        if ($run === null || (string) $run['status'] !== 'running') {
            // 不是"待本 Job 推进"的状态（已被看门狗复位、或消息被重复投递）：
            // 不做任何事，直接丢弃。
            $job->delete();

            return;
        }

        $now = date('Y-m-d H:i:s');

        try {
            $entry             = ScheduleRegistry::get($key);
            [$exitCode, $text] = $this->runCommand($entry['command_class']);

            Db::name('schedule_run')->where(['id' => $runId, 'status' => 'running'])->update([
                'status'      => $exitCode === 0 ? 'success' : 'failed',
                'finished_at' => date('Y-m-d H:i:s'),
                'output'      => mb_substr($text, 0, 20000),
                'updated_at'  => date('Y-m-d H:i:s'),
            ]);
        } catch (Throwable $e) {
            Log::record(sprintf('schedule.run key=%s run_id=%d 未预期异常：%s', $key, $runId, $e->getMessage()), 'error');
            Db::name('schedule_run')->where(['id' => $runId, 'status' => 'running'])->update([
                'status'      => 'failed',
                'finished_at' => date('Y-m-d H:i:s'),
                'output'      => mb_substr($e->getMessage(), 0, 20000),
                'updated_at'  => date('Y-m-d H:i:s'),
            ]);
        } finally {
            // 锁复位与 delete() 放进 finally：即便上面两条 schedule_run
            // UPDATE 本身抛异常（连接抖动/死锁），锁也不会因为这条异常
            // 未被捕获就永远停在 running——finally 在异常继续向上抛出之前
            // 一定会先跑完。条件更新只在锁仍然指向本次运行时才生效，避免
            // 把已经被后续（看门狗复位后的）触发抢占的锁状态覆盖回 idle。
            //
            // 这条"UPDATE 自身抛异常"的分支没有做独立的故障注入用例：它
            // 包的是一条没有分支逻辑的 UPDATE，唯一会失败的原因是数据库
            // 连接层的瞬时故障（连接断开/死锁），本仓库现有测试基础设施
            // 没有可靠手段在不影响其余 Db 调用的前提下单独让这一条 UPDATE
            // 抛异常。真正需要保证的行为——"锁卡在 running 时下一次触发能
            // 自愈"——已经由 `tests/Feature/Schedule/
            // AdminScheduleHttpTest.php` 的看门狗用例端到端覆盖：不管锁是
            // 因为 worker 被杀死在这里卡住，还是因为这条 UPDATE 抛异常
            // 卡住，恢复路径完全一样，都是下一次同 key 触发时命中 1800
            // 秒阈值被复位。
            Db::name('schedule_lock')->where(['schedule_key' => $key, 'current_run_id' => $runId])->update([
                'status'         => 'idle',
                'current_run_id' => null,
                'updated_at'     => $now,
            ]);

            $job->delete();
        }
    }

    /**
     * @param class-string $commandClass
     *
     * @return array{0: int, 1: string} [退出码, 输出文本]
     */
    private function runCommand(string $commandClass): array
    {
        $input  = new Input([]);
        $output = new Output('buffer');

        /** @var \think\console\Command $command */
        $command  = app($commandClass);
        $exitCode = $command->run($input, $output);

        /** @var string $text */
        $text = $output->fetch();

        return [$exitCode, $text];
    }
}
