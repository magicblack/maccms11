<?php

declare(strict_types=1);

namespace app\common\service\schedule;

use app\common\command\CustomScheduleDispatchDue;
use app\Request;
use think\facade\Db;
use think\Response;

/**
 * `api.php/timming` 旧入口兼容（阶段 19L「v10 旧入口兼容」计划批次三，
 * 设计文档 §3.5，验收方决定 2：照 v10 执行真实任务分发，不是空应答）。
 *
 * **v10 该端点做什么**：`application/api/controller/Timming.php::index()`
 * 遍历 `config('timming')` 里全部任务，命中"到期"（周/时窗匹配，或
 * `interval` 秒级门槛，或从未执行过）就执行第一个命中的任务并 `die`
 * （一次请求最多执行一条任务）；带 `?name=` 时只考察这一条任务是否到期；
 * 纯文本输出每条任务的"名称 状态 上次执行时间"，不做任何鉴权。
 *
 * **v10 那批站长自定义任务，在 v11 里就是 `custom_schedule_task` 表**
 * （阶段 19「自定义定时任务」设计已把 v10 全部任务类型登记进这套系统的
 * 动作白名单），站内调度靠 `custom-schedule:dispatch-due`（`ScheduleRegistry`
 * 键 `custom_schedule_dispatch`，`every_cycle` 60 秒一轮）按条件更新式
 * 乐观认领扫描到期任务。本类**直接调用
 * `CustomScheduleDispatchDue::dispatchDue()`**（命令类已拆出的可编程调用
 * 入口，见该类文档）——命中这个 HTTP 端点等价于额外触发一轮
 * `dispatch-due`，与站内 `schedule:tick` 恰好同时触发时，两者靠同一条
 * `WHERE next_run_at = <读到的原始值>` 乐观锁互斥，只有一方能认领成功，
 * 不会重复执行（并发用例见
 * `tests/Feature/Legacy/LegacyTimmingHttpTest.php`）。
 *
 * **与 v10 的行为差异**（均已论证，非遗漏）：
 * - `?name=` 缺省时，v11 对全部到期任务逐一独立认领（可能一次认领多条），
 *   不像 v10 那样"一次请求最多跑一条"——每条到期任务各自独立认领，不因为
 *   共用一个 HTTP 触发点就退化成串行单条，这个差异不影响正确性，只是
 *   吞吐更高，不刻意模仿 v10 的单条限制（设计 §3.5）。
 * - 不支持 `enforce=1` 立即触发（设计 §3.5、第 10 节「范围外」已说明：
 *   v10 该分支要求已登录管理员的后台会话，v11 后台鉴权是 token 不是
 *   Cookie 会话，历史 crontab/书签请求带不了这个 token；站长若需要"立即
 *   执行某个自定义任务"，走 `POST /admin/custom-schedule-tasks/{id}/run`）。
 * - 不做任何鉴权前置拒绝（照抄 v10：这个端点本来就不鉴权，只受"任务是否
 *   到期"这一层天然限流）。
 * - 输出是纯人眼读的排障文本，格式相似即可，不逐字节对齐 v10 的
 *   `lang()` 文案（设计 §3.5 已明确不需要）。
 */
final class LegacyTimmingService
{
    /** 单次请求最多认领/投递的到期任务数，同命令类默认值。 */
    private const DEFAULT_LIMIT = 200;

    public function __construct(private readonly CustomScheduleDispatchDue $dispatchDueCommand)
    {
    }

    public function handle(Request $request): Response
    {
        $name = trim((string) ($request->param('name') ?? ''));

        if ($name !== '') {
            return $this->handleNamed($name);
        }

        $results = $this->dispatchDueCommand->dispatchDue(self::DEFAULT_LIMIT);

        if ($results === []) {
            return $this->text('本次没有到期的自定义定时任务');
        }

        $lines = array_map(fn (array $r): string => $this->executedLine($r), $results);

        return $this->text(implode("\n", $lines));
    }

    private function handleNamed(string $name): Response
    {
        $task = Db::name('custom_schedule_task')->where('name', $name)->find();

        if ($task === null) {
            return $this->text(sprintf('任务不存在：%s', $name));
        }

        $results = $this->dispatchDueCommand->dispatchDue(1, $name);

        if ($results !== []) {
            return $this->text($this->executedLine($results[0]));
        }

        return $this->text(sprintf(
            '任务未到期：%s，下次执行时间：%s',
            $name,
            (string) $task['next_run_at'],
        ));
    }

    /**
     * @param array{id: int, name: string, dispatched: bool, next_run_at: string, last_run_at: ?string} $result
     */
    private function executedLine(array $result): string
    {
        if (!$result['dispatched']) {
            // 认领失败（乐观锁被别的并发触发抢先）：如实报告，不假装
            // 执行成功——排障时需要知道"这次请求没有真的做事"。
            return sprintf('任务未认领（被并发抢先）：%s', $result['name']);
        }

        return sprintf(
            '已投递：%s，上次执行：%s，下次执行：%s',
            $result['name'],
            $result['last_run_at'] ?? '从未',
            $result['next_run_at'],
        );
    }

    private function text(string $content): Response
    {
        return Response::create($content, 'html')->header(['Content-Type' => 'text/plain; charset=utf-8']);
    }
}
