<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /admin/alert-events` 查询参数形状校验（阶段 17「监控与安全」计划
 * 任务包 17C）。出现本表之外的查询键由控制器 `array_diff_key()` 拦截
 * 422（同 `app\admin\controller\Audit::index()` 既定写法）。
 */
final class AdminAlertEventsListValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'alert_rule_id' => 'integer|egt:1',
        'status'        => 'in:triggered,recovered,acknowledged',
        'page'          => 'integer|egt:1',
        'per_page'      => 'integer|between:1,100',
    ];

    /** @var array<string, string> */
    protected $message = [
        'alert_rule_id.integer' => 'alert_rule_id 必须是整数',
        'alert_rule_id.egt'     => 'alert_rule_id 不能小于 1',
        'status.in'             => 'status 只能是 triggered、recovered 或 acknowledged',
        'page.integer'          => 'page 必须是整数',
        'page.egt'              => 'page 不能小于 1',
        'per_page.integer'      => 'per_page 必须是整数',
        'per_page.between'      => 'per_page 必须在 1 到 100 之间',
    ];
}
