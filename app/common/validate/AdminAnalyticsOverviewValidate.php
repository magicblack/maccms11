<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /admin/analytics/overview` 查询参数形状校验（阶段 16「AI 与数据
 * 分析」计划任务包 16B）。`from`/`to` 均必填——取舍 6 要求任何后台分析
 * 查询都带时间范围上限，本端点不提供"不传范围就查全部"的用法。跨度是否
 * 超过上限（拒绝式 422）在 `AnalyticsQueryService::assertRange()`（跨
 * 字段规则放 Service，同 `MailLogAdminListValidate` 既有先例）。未知
 * 查询键由控制器 `array_diff_key()` 拦截 422。
 */
final class AdminAnalyticsOverviewValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'from' => 'require|date',
        'to'   => 'require|date',
    ];

    /** @var array<string, string> */
    protected $message = [
        'from.require' => 'from 必填',
        'from.date'    => 'from 必须是合法日期（Y-m-d）',
        'to.require'   => 'to 必填',
        'to.date'      => 'to 必须是合法日期（Y-m-d）',
    ];
}
