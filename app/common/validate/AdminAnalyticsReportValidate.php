<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /admin/analytics/report` 与 `GET /admin/analytics/export` 查询参数形状校验。
 * `from`/`to` 必填（跨度上限在 `AnalyticsReportService`，拒绝式 422）；`dim_type` 可选，六个维度白名单（缺省 device，同 v10）；
 * `format` 只用于导出，`xlsx`（缺省）或 `pdf`。未知查询键由控制器 `array_diff_key()` 拦截 422。
 */
final class AdminAnalyticsReportValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'from'     => 'require|date',
        'to'       => 'require|date',
        'dim_type' => 'in:device,region,category,channel,os,browser',
        'format'   => 'in:xlsx,pdf',
    ];

    /** @var array<string, string> */
    protected $message = [
        'from.require' => 'from 必填',
        'from.date'    => 'from 必须是合法日期（Y-m-d）',
        'to.require'   => 'to 必填',
        'to.date'      => 'to 必须是合法日期（Y-m-d）',
        'dim_type.in'  => 'dim_type 只能是 device/region/category/channel/os/browser',
        'format.in'    => 'format 只能是 xlsx 或 pdf',
    ];
}
