<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /admin/analytics/timeseries` 查询参数形状校验（阶段 16「AI 与
 * 数据分析」计划任务包 16B）。`granularity` 枚举白名单
 * （`hour`/`day`），跨度上限按粒度不同分别为 31/366 天（拒绝式 422，见
 * `AnalyticsQueryService`）。未知查询键由控制器拦截 422。
 */
final class AdminAnalyticsTimeseriesValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'granularity' => 'require|in:hour,day',
        'from'        => 'require|date',
        'to'          => 'require|date',
    ];

    /** @var array<string, string> */
    protected $message = [
        'granularity.require' => 'granularity 必填',
        'granularity.in'      => 'granularity 只能是 hour 或 day',
        'from.require'        => 'from 必填',
        'from.date'           => 'from 必须是合法日期（Y-m-d）',
        'to.require'          => 'to 必填',
        'to.date'             => 'to 必须是合法日期（Y-m-d）',
    ];
}
