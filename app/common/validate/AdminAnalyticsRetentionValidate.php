<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /admin/analytics/retention` 查询参数形状校验（阶段 16「AI 与
 * 数据分析」计划任务包 16B）。`from`/`to` 筛选 `cohort_date`，
 * `interval_days` 可选精确筛选。跨度上限 366 天（拒绝式 422，见
 * `AnalyticsQueryService`）。未知查询键由控制器拦截 422。
 */
final class AdminAnalyticsRetentionValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'from'          => 'require|date',
        'to'            => 'require|date',
        'interval_days' => 'integer|egt:1',
        'cohort_type'   => 'in:visitor,register',
    ];

    /** @var array<string, string> */
    protected $message = [
        'from.require'          => 'from 必填',
        'from.date'             => 'from 必须是合法日期（Y-m-d）',
        'to.require'            => 'to 必填',
        'to.date'               => 'to 必须是合法日期（Y-m-d）',
        'interval_days.integer' => 'interval_days 必须是整数',
        'interval_days.egt'     => 'interval_days 不能小于 1',
    ];
}
