<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /admin/dashboard/trends` 查询参数形状校验。
 * `days` 可选，缺省 7（控制器兜底）；给出时必须是 1..31 的整数——快照
 * 窗口固定 31 天（见 `DashboardTrendsService::WINDOW_DAYS`），越界值没有
 * 对应数据，拒绝式 422。注意 think-validate 的 `integer` 规则实现是
 * `is_numeric($value) && is_int((int)$value)`，对 `'7.5'` 这类输入会误放
 * 行（(int) 强转后恰好是 int），所以叠加一条 `regex:/^\d+$/` 拦住小数/负
 * 号（负数另由 between 拒）。未知查询键由控制器拦截 422。
 */
final class AdminDashboardTrendsValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'days' => 'integer|between:1,31|regex:/^\d+$/',
    ];

    /** @var array<string, string> */
    protected $message = [
        'days.integer' => 'days 必须是整数',
        'days.between' => 'days 只能是 1..31',
        'days.regex'   => 'days 必须是非负整数字符串',
    ];
}
