<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\util\Clock;
use InvalidArgumentException;
use think\facade\Db;

/**
 * `php think access-log:prune` 的业务逻辑（阶段 17「监控与安全」计划
 * 任务包 17E，取舍 8：「保留期下限不可为 0（同阶段 16 取舍 7），且审计
 * 日志的保留期下限显著高于访问日志——审计是给事后追责用的」）。
 *
 * 写法照抄 `app\common\service\analytics\StatPruneService`：`--days` 下限
 * 是 1，不是 0——`0` 在这里不是"不清理"的哨兵值（与
 * `OpenAppLogPrune`/`PaymentCallbackLogPrune` 等既有 prune 命令刻意不同，
 * 理由同 `StatPruneService` 类文档），是非法输入。
 *
 * **`MIN_DAYS`/`DEFAULT_DAYS` 显著低于审计日志**：`access_log` 是抽样后
 * 仍然逐条追加的 PV 级数据，事后追责价值远低于审计日志（审计日志记录
 * 的是"谁在后台做了什么"，访问日志只是流量画像），本类的下限
 * （{@see self::MIN_DAYS} = 1）与默认值（{@see self::DEFAULT_DAYS} = 30）
 * 都取比典型审计日志保留期（通常以季度/年为量级）小得多的量级——审计
 * 与访问日志分属两个任务包（17A/17E），各自独立声明常量，不共享一份
 * 定义，避免跨任务包耦合。
 *
 * **边界比较符是 `<`，不是 `<=`**（独立审核 P0-2 返工）：`created_at`
 * 恰好等于阈值那一秒的行必须保留，不属于"超过保留天数"。`time()` 换成
 * 可注入的 `Clock`（同阶段 9A 既定写法）不是为了生产行为——生产环境永远
 * 用 `SystemClock`——而是让边界测试能在同一个 PHP 进程内把"现在"钉死在
 * 一个可预测的时间点上，构造"恰好等于阈值/阈值前一秒/阈值后一秒"三行
 * 精确断言，不依赖 `runThinkCommand()` 子进程与测试各自调用 `time()`
 * 之间的时序竞争（子进程有独立的进程启动开销，两次 `time()` 调用之间
 * 跨越 1 秒边界的概率不可忽略，见 `AccessLogPruneBoundaryTest.php`）。
 */
final class AccessLogPruneService
{
    public const DEFAULT_DAYS = 30;
    public const MIN_DAYS     = 1;
    public const MAX_DAYS     = 3650;

    public function __construct(private readonly Clock $clock)
    {
    }

    /**
     * @throws InvalidArgumentException 保留天数越界（下限 1，不是 0）
     */
    public function prune(int $days): int
    {
        if ($days < self::MIN_DAYS || $days > self::MAX_DAYS) {
            throw new InvalidArgumentException(sprintf(
                '--days 必须是 %d-%d 之间的整数（取舍 8：访问日志保留期下限不可为 0）',
                self::MIN_DAYS,
                self::MAX_DAYS,
            ));
        }

        $threshold = date('Y-m-d H:i:s', (int) $this->clock->now() - $days * 86400);

        return Db::name('access_log')->where('created_at', '<', $threshold)->delete();
    }
}
