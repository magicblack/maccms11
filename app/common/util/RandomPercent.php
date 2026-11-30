<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * 可注入的百分比随机源（阶段 17「监控与安全」计划任务包 17E 返工，
 * 独立审核 P1：`AccessLogSampler` 的抽样判定原先直接调用
 * `random_int(1, 100)`，测试只能靠统计区间断言——而统计区间为了不
 * 偶发假红必须取足够宽的 Z 值，取宽之后又会失去区分力（例如 Z=6 时，
 * `sample_rate` 从 10 读错成 5 或 15，记录数的期望仍落在同一个区间内，
 * 断言测不出来）。照抄 `app\common\util\Clock`/`SystemClock` 的既定
 * 写法：接口 + 唯一职责的生产实现，测试改绑一个按脚本化序列返回的假
 * 实现，把"抽样率语义是否正确"从概率性断言换成精确断言（例如：
 * `roll()` 按 1..100 循环、`sample_rate=10` 时 100 次请求里精确记录
 * 第 1-10 次）。
 *
 * 抽样决策本身不是安全相关的地方（不同于 `RandomSource` 服务的
 * `app_key`/`app_secret` 生成场景），这里只要求均匀分布，不要求
 * 密码学安全，因此没有与 `RandomSource` 合并成同一个接口。
 *
 * 生产环境的默认绑定见 `app\AppService::register()`，指向
 * `SystemRandomPercent`。
 */
interface RandomPercent
{
    /**
     * 均匀分布的 1-100 整数（闭区间，同 `random_int(1, 100)` 的值域），
     * 用于抽样判定的一次"掷骰"。
     *
     * @return int<1, 100>
     */
    public function roll(): int;
}
