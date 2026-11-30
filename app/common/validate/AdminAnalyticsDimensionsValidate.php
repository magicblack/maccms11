<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /admin/analytics/dimensions` 查询参数形状校验。`dim_type` 必填且是 v10 的六个维度之一，非白名单值 422
 * （v10 `index()` 回退 device、`trend()` 返回空，属非法输入下的差异）。`from`/`to` 必填，跨度上限在
 * `AnalyticsQueryService::assertRange()`（拒绝式 422）。未知查询键由控制器 `array_diff_key()` 拦截 422。
 */
final class AdminAnalyticsDimensionsValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'dim_type' => 'require|in:device,region,category,channel,os,browser',
        'from'     => 'require|date',
        'to'       => 'require|date',
    ];

    /** @var array<string, string> */
    protected $message = [
        'dim_type.require' => 'dim_type 必填',
        'dim_type.in'      => 'dim_type 只能是 device/region/category/channel/os/browser',
        'from.require'     => 'from 必填',
        'from.date'        => 'from 必须是合法日期（Y-m-d）',
        'to.require'       => 'to 必填',
        'to.date'          => 'to 必须是合法日期（Y-m-d）',
    ];
}
