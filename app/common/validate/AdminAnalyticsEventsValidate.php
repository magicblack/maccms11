<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /admin/analytics/events` 查询参数形状校验（阶段 16「AI 与数据
 * 分析」计划任务包 16B）。规则与 `AdminAnalyticsTimeseriesValidate`
 * 一致，多一个可选 `event_name`——**不校验它是否落在当前 config
 * scope `analytics` 的事件名白名单内**，因为本端点读的是历史聚合数据，
 * 白名单可能在数据产生之后被站长改过；不匹配任何已聚合事件名时各
 * bucket 该键的计数按 0 返回，不视为错误。未知查询键由控制器拦截 422。
 */
final class AdminAnalyticsEventsValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'granularity' => 'require|in:hour,day',
        'from'        => 'require|date',
        'to'          => 'require|date',
        'event_name'  => 'max:60',
    ];

    /** @var array<string, string> */
    protected $message = [
        'granularity.require' => 'granularity 必填',
        'granularity.in'      => 'granularity 只能是 hour 或 day',
        'from.require'        => 'from 必填',
        'from.date'           => 'from 必须是合法日期（Y-m-d）',
        'to.require'          => 'to 必填',
        'to.date'             => 'to 必须是合法日期（Y-m-d）',
        'event_name.max'      => 'event_name 长度不能超过 60',
    ];
}
