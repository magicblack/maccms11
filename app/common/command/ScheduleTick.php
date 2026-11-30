<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\service\monitor\MonitorHeartbeatService;
use app\common\service\schedule\ScheduleRegistry;
use app\common\service\schedule\ScheduleService;
use app\common\util\Clock;
use Closure;
use RuntimeException;
use think\console\Command;
use think\console\Input;
use think\console\Output;
use Throwable;

/**
 * `php think schedule:tick`（阶段 18「部署编排」计划任务包 18G）：单进程
 * 驱动版的 scheduler 循环体——遍历 `ScheduleRegistry::all()`，按当前时刻
 * 判定本轮该执行的条目并逐条执行。取代此前"<部署服务器> scheduler 是一段逐条
 * 硬编码的 shell 循环，只接了注册表里前 12 条"的部署缺口：阶段 13-18
 * 陆续新增的十几条定时命令因此从未被自动执行过，症状全部是静默的（清理/
 * 归档/汇总永远不发生，接口照常 200）。以后新增定时任务只要进
 * `ScheduleRegistry`，本命令自动接管，不必再改 `../deploy/` 的循环体——
 * 线上 scheduler 循环退化成每 60 秒调一次本命令（部署改动由作者自己在
 * `../deploy/` 完成，不在本仓库范围内）。
 *
 * **调用既有命令用的是"直接 new 调用 run()"，不是 `\think\facade\
 * Console::call()`**——这是有意的偏离，写在这里防止后来者当成疏忽改回去：
 * `\think\Console::call()` 内部是 `$this->find($command)->run($input,
 * $output); return $output;`——整型退出码被丢弃，只能拿到输出文本，而
 * 本命令必须按退出码判定每条子命令成功/失败（见类文档「单条失败不中断
 * 后续」）。本仓库已有的、专为"以编程方式调用 `ScheduleRegistry` 登记
 * 命令"设计的写法是 {@see \app\common\job\Schedule\RunJob::runCommand()}
 * ——直接 `app($commandClass)->run(new Input([]), new Output('buffer'))`，
 * 同 `tests/Feature/WebPush/PushDispatchDueTest.php` 已验证过的范式
 * （`think\console\Command::run()` 是 public 方法，不依赖 `Console`
 * 实例也能正常工作）。本类照抄这一个。
 *
 * **判定是否该执行**（既有三种 `frequency.type`，出现第四种直接报错，
 * 不静默跳过，见 {@see self::isDue()}）：
 * - `every_cycle`：每次 tick 都执行；
 * - `daily_at`：当前时刻的 `H:i` 等于 `frequency['time']` 时执行；
 * - `hourly_at`：当前分钟等于 `frequency['minute']` 时执行。
 *
 * **单条失败不中断后续**：旧 shell 循环是 `php think X || echo 失败`
 * 逐条独立进程，一条挂了不影响别条；换成本命令这种单进程驱动后，判定
 * 阶段（{@see self::isDue()} 可能因未知 `frequency.type` 报错）与执行
 * 阶段（子命令可能抛异常或返回非 0 退出码）分别兜底，任意一条的失败只
 * 影响它自己、不阻断其余条目——包括"注册表被加了一个本命令不认识的
 * frequency 类型"这种情况：如果因为这一条脏数据就让整轮 tick 全部中断，
 * 后果是本包想修的"新任务静默漏跑"缺口以另一种形式重演（一条坏配置能
 * 拖累其余 28 条一起停摆）。失败会写进本轮输出（`docker logs` 可见）、
 * 并让整体退出码非 0，不会被吞掉。
 *
 * **输出必须实时、不能等全部跑完才打印**（独立审核返工点，2026-09-22）：
 * 命令行进程的 MySQL 读超时沿用 php.ini（`config/database.php` 只对 Web
 * 请求收紧到 8 秒，），连接挂起（`docker pause`）时子命令会
 * 等很久才失败，本命令驱动的又恰好是会连数据库的子命令——也就是说某一
 * 条子命令"挂起不回包"（不是失败，是真的卡住）是会实际发生的场景，
 * 不是假想。旧 shell 形态是逐条独立进程、进度实时可见，卡住能立刻看出
 * 卡在哪条；单进程驱动如果先把全部结果攒进数组、循环结束后才一次性
 * `writeln()`，某一条卡住时这一轮的输出会一个字都不出现在 `docker
 * logs` 里，是可观测性的净回退。因此本命令分两步：先算出"本轮命中
 * 哪几条"（{@see self::isDue()} 是纯函数、不做任何 I/O，这一步不可能
 * 挂起）并立刻打印这一行，再逐条执行、每条执行完（无论成功/失败）
 * 立刻打印该条结果，不等其余条目跑完。
 *
 * **单任务启停**：条目带 `toggleable=true`（登记时显式声明可停用）的才受启停影响。
 * 本轮命中的条目里有可停用项时，才读**一次**停用清单（{@see ScheduleService::disabledKeys()}，即
 * `schedule_lock.enabled=0` 的 key），可停用且在清单里的跳过并输出一行「已停用，跳过」；
 * **不可停用的条目不看清单**——即使有人直接改库把它的 `enabled` 写成 0 也照常执行，核心任务不会被误停。
 * 没有可停用项命中时完全不碰数据库。读清单失败（库抖动）时只跳过可停用项并记为失败（退出码 1），
 * 不可停用的核心任务照常执行；宁可漏一轮可选任务，也不在站长已经停掉它的情况下照跑。
 *
 * **不取 `schedule_lock`**：`docs/contracts/admin-schedules.md`「并发
 * 保护」一节明确这把锁只保护"后台手动触发之间"，不覆盖"手动 vs 自动"
 * ——本命令是"自动"的那一侧，维持既有语义，不在本包扩大锁的覆盖范围。
 * 同理不写 `schedule_run`——`docs/contracts/admin-schedules.md`「执行
 * 记录谁来写」一节的既定裁决是"只记录手动触发"，本包不改这个裁决。
 *
 * **已知边界（有意不在本包修）**：沿用旧 shell 循环同款的"当前分钟窗口"
 * 语义——`daily_at`/`hourly_at` 只看"这一次 tick 恰好落在目标 `H:i`/
 * 分钟"，不做"上次执行到现在是否已经跨过目标时刻"的追赶。如果某一轮
 * tick 的执行耗时超过 60 秒、跨过了下一个目标分钟，那一次触发就会被
 * 跳过（日级/小时级任务因此可能漏跑一整个周期）。修复需要持久化"上一次
 * 执行到了哪个时刻"，而无状态铁律不允许写本地磁盘；放 Valkey 又要考虑
 * Valkey 降级时这段状态该怎么办——这是独立的一件事，不塞进本包。
 */
final class ScheduleTick extends Command
{
    /**
     * @var list<string>
     */
    public const KNOWN_FREQUENCY_TYPES = ['every_cycle', 'daily_at', 'hourly_at'];

    /**
     * @var list<array{key: string, command: string, command_class: string, description: string, frequency: array<string, int|string>, toggleable?: bool}>|null
     */
    private readonly ?array $entriesOverride;

    /**
     * @var (Closure(string): int)|null
     */
    private readonly ?Closure $commandRunnerOverride;

    /**
     * @var (Closure(): list<string>)|null
     */
    private readonly ?Closure $disabledKeysOverride;

    /**
     * @param list<array{key: string, command: string, command_class: string, description: string, frequency: array<string, int|string>, toggleable?: bool}>|null $entriesOverride
     *        仅供测试注入合成条目；生产路径固定留空，读 `ScheduleRegistry::all()`。
     * @param (Closure(string): int)|null $commandRunnerOverride
     *        仅供测试注入假执行器；生产路径固定留空，走类文档里说明的
     *        "直接 new 调用 run()" 写法。
     * @param MonitorHeartbeatService|null $heartbeatService
     *        仅供测试注入假心跳服务；生产路径固定留空，
     *        `execute()` 内部按需 `app(MonitorHeartbeatService::class)`
     *        （放在方法体里而不是构造函数默认值，是因为 PHP 不允许在
     *        参数默认值表达式里调用函数）。新增本参数特意放在参数列表
     *        最后且带默认值——已有测试
     *        （`tests/Unit/Schedule/ScheduleTickTest.php`）用位置参数
     *        `new ScheduleTick($clock, $entries, $runner)` 构造，插进
     *        中间会错位绑定到别的参数。
     * @param (Closure(): list<string>)|null $disabledKeysOverride
     *        仅供测试注入「停用清单」；生产路径固定留空，读
     *        `app(ScheduleService::class)->disabledKeys()`。放在最后同理。
     */
    public function __construct(
        private readonly Clock $clock,
        ?array $entriesOverride = null,
        ?Closure $commandRunnerOverride = null,
        private readonly ?MonitorHeartbeatService $heartbeatService = null,
        ?Closure $disabledKeysOverride = null,
    ) {
        parent::__construct();
        $this->entriesOverride       = $entriesOverride;
        $this->commandRunnerOverride = $commandRunnerOverride;
        $this->disabledKeysOverride  = $disabledKeysOverride;
    }

    protected function configure(): void
    {
        $this->setName('schedule:tick')
            ->setDescription('遍历 ScheduleRegistry::all()，按当前时刻执行本轮命中的定时任务（供 scheduler 每 60 秒调用一次，取代逐条硬编码的 shell 循环）');
    }

    protected function execute(Input $input, Output $output): int
    {
        $now     = $this->clock->now();
        $entries = $this->entriesOverride ?? ScheduleRegistry::all();

        // 监控心跳（阶段 18「部署编排」计划任务包 18S，前端缺口 #13）：
        // 每次 tick 都写，不管本轮是否命中任何定时项——后台据此判断
        // "scheduler 是否还活着"，与具体哪条任务有没有到期无关。
        // `recordTick()` 自身绝不抛异常（见该类文档「Valkey 降级语义」），
        // 这里不需要额外 try/catch。
        ($this->heartbeatService ?? app(MonitorHeartbeatService::class))->recordTick((int) $now);

        // 第一步：只做选中判定，不执行任何子命令。isDue() 是纯函数、
        // 没有任何 I/O，这一步本身不可能挂起，所以可以先把"本轮命中
        // 哪几条"完整算出来再打印——不用担心为了"提前打印"而让判定本身
        // 变得不可靠。未知 frequency.type 这种判定阶段自身的报错也算
        // "选中且立刻失败"，不是"跳过"：记下异常，留到下面真正进入
        // 执行循环时当作这一条的失败结果输出，不重复判定一次。
        /** @var list<array{key: string, command: string, command_class: string, description: string, frequency: array<string, int|string>, toggleable?: bool}> $due */
        $due = [];
        /** @var array<string, Throwable> $dueSelectionErrors */
        $dueSelectionErrors = [];

        foreach ($entries as $entry) {
            try {
                if (self::isDue($entry['frequency'], $now)) {
                    $due[] = $entry;
                }
            } catch (Throwable $e) {
                $due[]                             = $entry;
                $dueSelectionErrors[$entry['key']] = $e;
            }
        }

        $dueKeys = array_column($due, 'key');
        $output->writeln(sprintf(
            '[schedule:tick] %s 本轮命中 %d 条：%s',
            self::formatTime($now, 'Y-m-d H:i:s'),
            count($dueKeys),
            $dueKeys === [] ? '（无）' : implode(', ', $dueKeys),
        ));

        // ：本轮命中的条目里有可停用项时才读一次停用清单（此时「本轮命中」那行已经打印）。
        // 读失败只影响可停用项（见类文档），不抛出、不影响不可停用的条目。
        /** @var list<string> $disabledKeys */
        $disabledKeys      = [];
        $disabledKeysError = null;
        foreach ($due as $entry) {
            if (($entry['toggleable'] ?? false) === true && !isset($dueSelectionErrors[$entry['key']])) {
                try {
                    $disabledKeys = $this->readDisabledKeys();
                } catch (Throwable $e) {
                    $disabledKeysError = $e;
                }

                break;
            }
        }

        // 第二步：逐条执行，每条一结束（成功/失败）立刻打印，不攒到
        // 循环结束之后——某一条卡在这里挂起时，它之前已经跑完的条目、
        // 以及上面那行"本轮命中"，此刻已经在 docker logs 里了。
        $hasFailure = false;
        foreach ($due as $entry) {
            $key = $entry['key'];

            if (isset($dueSelectionErrors[$key])) {
                $hasFailure = true;
                $output->writeln(sprintf('<error>[schedule:tick] %s 失败：%s</error>', $key, $dueSelectionErrors[$key]->getMessage()));

                continue;
            }

            if (($entry['toggleable'] ?? false) === true) {
                if ($disabledKeysError !== null) {
                    $hasFailure = true;
                    $output->writeln(sprintf('<error>[schedule:tick] %s 失败：读取启停状态失败，本轮跳过：%s</error>', $key, $disabledKeysError->getMessage()));

                    continue;
                }

                if (in_array($key, $disabledKeys, true)) {
                    $output->writeln(sprintf('[schedule:tick] %s 已停用，跳过', $key));

                    continue;
                }
            }

            try {
                $exitCode = $this->runOne($entry['command_class']);
                if ($exitCode === 0) {
                    $output->writeln(sprintf('[schedule:tick] %s 成功（exit=0）', $key));
                } else {
                    $hasFailure = true;
                    $output->writeln(sprintf('<error>[schedule:tick] %s 失败：exit=%d</error>', $key, $exitCode));
                }
            } catch (Throwable $e) {
                $hasFailure = true;
                $output->writeln(sprintf('<error>[schedule:tick] %s 失败：%s</error>', $key, $e->getMessage()));
            }
        }

        return $hasFailure ? 1 : 0;
    }

    /**
     * 判定一条注册表条目在时刻 `$now`（Unix 时间戳，含小数秒，同
     * `Clock::now()`）是否应当被执行。纯函数，不依赖任何 I/O，供测试
     * 直接注入固定时刻调用。
     *
     * @param array<string, int|string> $frequency
     */
    public static function isDue(array $frequency, float $now): bool
    {
        $type = $frequency['type'] ?? null;

        return match ($type) {
            'every_cycle' => true,
            'daily_at'    => self::formatTime($now, 'H:i')     === (string) ($frequency['time'] ?? null),
            'hourly_at'   => (int) self::formatTime($now, 'i') === (int) ($frequency['minute'] ?? -1),
            default       => throw new RuntimeException(sprintf(
                'ScheduleTick 不认识的 frequency.type：%s',
                is_scalar($type) ? (string) $type : gettype($type),
            )),
        };
    }

    /**
     * 本命令统一的时间格式化入口——{@see self::isDue()} 判定用的 `H:i`/`i`
     * 与 {@see self::execute()} 打印用的 `Y-m-d H:i:s` 必须共用同一次
     * `date()` 调用口径（同一个隐式默认时区），不允许两处各自写一份
     * `date()` 调用：那样即便今天恰好一致，也没有任何东西能防止未来
     * 某一处被改成显式指定时区、另一处仍用隐式默认时区，导致"tick 判定
     * 用的时刻"和"日志里打印的时刻"静默不一致。`$now` 统一来自
     * `Clock::now()`（Unix 时间戳，含小数秒），本方法只负责格式化，
     * 不引入另一个时间来源。
     */
    private static function formatTime(float $now, string $format): string
    {
        return date($format, (int) $now);
    }

    /**
     * @return list<string>
     */
    private function readDisabledKeys(): array
    {
        if ($this->disabledKeysOverride !== null) {
            return ($this->disabledKeysOverride)();
        }

        return app(ScheduleService::class)->disabledKeys();
    }

    private function runOne(string $commandClass): int
    {
        if ($this->commandRunnerOverride !== null) {
            return ($this->commandRunnerOverride)($commandClass);
        }

        return app($commandClass)->run(new Input([]), new Output('buffer'));
    }
}
