<?php

declare(strict_types=1);

namespace app\common\service\metric;

use RuntimeException;
use Throwable;

/**
 * `MetricsService` 读端（`readMinuteBucket()`/`readHourBuckets()`/
 * `sumRecentMinutes()`）在 Valkey 不可达/超时等场景下抛出的降级异常
 * （独立审核第二轮返工必修项）。
 *
 * **为什么读端不能像写端那样静默吞掉**：`incrementCounter()`/
 * `observeDuration()`（写端）失败可以静默丢弃——少一个计数点不影响
 * 后续判断，且默认值（继续累加）本来就正确。但读端"读失败"与"读到的
 * 真实值就是 0"对调用方（尤其是 17C 告警评估、17D 异常检测）意义完全
 * 不同：前者应该让本轮评估跳过（数据不可信，不能拿它做判断），后者
 * 可能恰恰是需要告警的信号（如流量真的归零）。如果读端也静默返回空
 * 结果，17C/17D 会把"读不到数据"误判成"真实值是 0"，可能触发错误的
 * "异常骤降"告警，或反过来永远不告警——这本身就是一种新的故障放大
 * （计划取舍 4「告警/采集不能放大故障」的另一面：不只是不能因为自己
 * 出错就把别人也搞挂，也不能因为自己读不到数据就悄悄给出一个会被
 * 误解成真实信号的假结果）。
 *
 * **选择「抛异常」而不是「返回值加一个 degraded 标志」**：抛异常强制
 * 调用方在编译期/代码走查时就能看到"这里可能需要处理降级"，而
 * `degraded` 标志是可以被忘记检查的（PHP 没有强制 exhaustive 匹配），
 * 尤其 17C/17D 都是全新代码，第一次写的人最容易漏掉一个可选标志位的
 * 检查，但不太可能漏掉一个未捕获异常导致的命令崩溃/请求 500——那种
 * 失败方式足够吵，会在开发/QA 阶段就被发现，而不是留到生产环境
 * Valkey 抖动的那一刻才第一次被触发。17C 的 `alert:evaluate`、17D 的
 * `AnomalyDetector` 应该 catch 这个异常，将本轮评估标记为"跳过"（不是
 * "无异常"），不能吞掉后当成"读到了 0"处理。
 */
final class MetricsUnavailableException extends RuntimeException
{
    public function __construct(string $message, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
