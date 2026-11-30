<?php

declare(strict_types=1);

namespace app\common\listener\metric;

use app\common\service\metric\MetricsService;
use think\queue\event\JobExceptionOccurred;
use think\queue\event\JobFailed;
use think\queue\event\JobProcessed;
use think\queue\event\JobProcessing;
use think\queue\Job;

/**
 * 队列任务处理耗时（独立审核 P1-3 返工补齐）：计划原文「队列各 queue
 * 积压与处理耗时」里"积压"半段已经由 `QueueBacklogProbe` 复用交付
 * （阶段 12B），"处理耗时"半段此前被写进 `docs/contracts/admin-metrics.md`
 * 「已知限制」当作范围外，理由是"本仓库约 17 个队列任务类互相独立、没有
 * 共同基类，也没有 think-queue 层面的执行前后置钩子可以挂载"。独立审核
 * 排查全部 17C/17D/17E/17F 计划文本，发现没有任何一个包承接这条计划
 * 承诺——不是"推迟"，是变成了永久孤儿。
 *
 * **上面那条"没有钩子"的技术判断是错的**："18 个任务类互不共享基类"
 * 这句话本身没错，但据此断言"没有通用挂载点"是把"任务类层面"和"框架
 * 执行层面"混为一谈了：think-queue 的 `Worker::process()`（`redis` 等
 * 真实队列连接，生产用）与 `connector\Sync::push()`（`sync` 连接，测试
 * 常用）在每次任务执行前后都会 `Event::trigger()` 出
 * `JobProcessing`/`JobProcessed`/`JobExceptionOccurred`/`JobFailed`
 * 四个通用事件（见 `vendor/topthink/think-queue/src/queue/Worker.php`
 * 267-330 行、`connector/Sync.php` `push()`），参数统一是
 * `{connection, job, [exception]}`——这就是现成的、覆盖全部任务类、
 * 完全不需要改动任何一个任务类一行代码的挂载点。本类是这个挂载点上的
 * 唯一监听者，一次性覆盖本仓库现存全部约 18 个队列任务类。
 *
 * **`tag` 用队列名**（`$job->getQueue()`，如 `collect.fetch`）——与
 * `QueueBacklogProbe` 的积压统计口径一致，队列命名遵循
 * `docs/contracts/conventions.md` 第 7 节的 `<domain>.<action>` 约定，
 * 本身就是有界基数，不会有 tag 爆炸的问题。
 *
 * **成功、可重试失败、最终失败都记一次耗时**（`JobProcessed`/
 * `JobExceptionOccurred`/`JobFailed` 都会触发一次 `observeDuration()`），
 * 口径是"这次尝试实际花了多久"，不区分结局——积压（`QueueBacklogProbe`）
 * 已经回答"卡住了多少"，本类只回答"跑一次要多久"，两者不重复统计同一
 * 件事。
 *
 * **关于"同一次执行会不会同时触发 `JobFailed` 与
 * `JobExceptionOccurred`"——如实记录一次澄清（独立审核第二轮复核）**：
 * 本类最初的版本在这里断言"重试次数耗尽的最后一次失败会先后触发这两个
 * 事件，靠 `unset()` 去重"，这个断言**没有被实测支持**，是先读源码
 * `Worker::process()`（`failJob()` 在抛出异常前触发 `JobFailed`，随后
 * `process()` 的 catch 块似乎会无条件再触发一次 `JobExceptionOccurred`，
 * 见 `Worker.php` 305-330 行）做出的推断，属于"看代码路径像会双触发"，
 * 不等于"实测确认会双触发"。复核方实际用 `--tries=1`/`--tries=3` 两种
 * 场景各自独立跑过，得到的真实结果是：
 *
 * - `--tries=1`（首次失败即达上限）：**只触发 `JobFailed`**，
 *   `JobExceptionOccurred` 未触发；
 * - `--tries=3`（未超上限的可重试失败）：**只触发
 *   `JobExceptionOccurred`**，`JobFailed` 未触发。
 *
 * 两种形态互斥、从未同时出现，两次独立运行稳定复现。复核方追到
 * `failJob()` 内 `$job->delete()` 可能抛出异常从而让紧随其后触发
 * `JobExceptionOccurred` 的那行代码被跳过，但没能在预算内定位到确切
 * 是哪一步——如实说明这一点尚未彻底查清，不假装已经查清。
 *
 * 也就是说：下面这行 `unset()` 去重目前是**纯防御性代码**——它的目标
 * 场景（同一次执行两个事件先后到达、需要靠它避免重复计一次耗时）在
 * 本仓库当前这个 think-queue 版本下，未被观测到会实际发生。保留它不会
 * 出错（多一层去重没有副作用），只是不要把它误读成"这是一个被验证过
 * 会真实发生的场景"——它是"万一将来 think-queue 版本升级、行为变化"
 * 的保险，不是当前已知会触发的路径。
 *
 * 本类靠"读到起始时间就立刻 `unset()`"防止（假设的）重复触发导致重复
 * 计入耗时——第二个事件到达时若发现起始时间已被前一个事件读走，直接
 * 跳过。
 *
 * **用 `static` 数组临时传起始时间，是安全的**（与
 * `MetricsService` 类文档「不使用进程内静态变量做任何累加」那条铁律
 * 并不冲突）：那条铁律针对的是 FrankenPHP classic 模式——每个 HTTP
 * 请求独立进程，进程随时可能在下一个请求到来前被回收，进程内状态本身
 * 就不可靠，不能拿来做累加器。队列 worker（`php think queue:work`）是
 * 完全不同的执行模型：单线程、顺序处理任务的长生命周期 CLI 进程，
 * `JobProcessing` 与 `JobProcessed`/`JobExceptionOccurred`/`JobFailed`
 * 保证在同一个进程、同一次任务执行内先后触发，中间用
 * `spl_object_id($job)` 存一下起始时间，只是把值从"前一个事件"传到
 * "后一个事件"的手段，读到之后立刻 `unset()`，真正的观测值（次数、
 * 总耗时）仍然只写进 Valkey（`MetricsService::observeDuration()`）——
 * 这个 `static` 数组从来不是数据源，进程重启/崩溃丢的至多是"当前正在
 * 跑的这一次尝试的计时"，不会丢任何已经写进 Valkey 的历史观测。
 */
final class QueueJobDurationListener
{
    /** @var array<int, float> spl_object_id($job) => 起始 microtime(true) */
    private static array $startedAt = [];

    public function handle(object $event): void
    {
        if ($event instanceof JobProcessing) {
            $this->markStarted($event->job);

            return;
        }

        if ($event instanceof JobProcessed || $event instanceof JobExceptionOccurred || $event instanceof JobFailed) {
            $this->observe($event->job);
        }
    }

    /**
     * `$job` 故意声明成 `mixed`，不直接用 `JobProcessing::$job` 的
     * `@var Job` docblock 类型——那个 docblock 本身就不可靠（见下面
     * `observe()` 的完整说明），如果这里直接用 `Job $job` 当参数类型，
     * phpstan 会照着上游的 docblock 断定"这里一定是 Job 实例"，从而把
     * 下面这行必要的运行时 `instanceof` 检查判定成永真、报
     * `instanceof.alwaysTrue`——但运行时并不总是真，这个检查不是多余的
     * 防御，是防上游 docblock 撒谎撒出来的真实 TypeError。
     */
    private function markStarted(mixed $job): void
    {
        if (!($job instanceof Job)) {
            return;
        }

        self::$startedAt[spl_object_id($job)] = microtime(true);
    }

    /**
     * `$job` 同样故意声明成 `mixed`：think-queue 的 `sync` 连接器
     * （`connector/Sync.php` push()）触发 `JobProcessing`/`JobProcessed`/
     * `JobExceptionOccurred`/`JobFailed` 这四个事件时，`$job` 字段传的是
     * 调用方原样传入 `push()` 的值（本仓库全部调用点都是字符串类名），
     * 不是解析后的 `\think\queue\Job` 包装对象——尽管这四个事件类都用
     * `/** @var Job *\/` 标注了 `$job` 属性，这个标注对 `sync` 连接器
     * 触发的事件不成立。只有 `Worker::process()`（真实队列连接
     * `redis`/`db`/`data`，`queue:work` 实际跑的路径）才会传真正的 `Job`
     * 实例。本仓库生产代码从未使用 `sync` 连接（grep
     * `connection('sync')` 零命中），这里的 `instanceof` 检查只是不让这个
     * 上游 quirk 在万一被用到时抛未捕获的 TypeError，静默跳过即可，不
     * 影响真实生产路径的观测。
     */
    private function observe(mixed $job): void
    {
        if (!($job instanceof Job)) {
            return;
        }

        $id        = spl_object_id($job);
        $startedAt = self::$startedAt[$id] ?? null;
        unset(self::$startedAt[$id]);

        if ($startedAt === null) {
            return;
        }

        $milliseconds = (microtime(true) - $startedAt) * 1000;

        app(MetricsService::class)->observeDuration(
            MetricsService::METRIC_QUEUE_JOB_DURATION,
            (string) $job->getQueue(),
            $milliseconds
        );
    }
}
