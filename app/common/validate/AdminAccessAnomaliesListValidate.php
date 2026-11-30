<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /admin/access-anomalies` 查询参数形状校验（阶段 17「监控与安全」
 * 计划任务包 17D）。出现本表之外的查询键由控制器 `array_diff_key()`
 * 拦截 422（同 `app\admin\controller\Audit::index()` 既定写法）。
 */
final class AdminAccessAnomaliesListValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'type'          => 'in:high_frequency,sensitive_path,login_bruteforce,ua_anomaly,err4',
        'ip_or_segment' => 'string|max:64',
        'disposition'   => 'in:block,throttle,ignore',
        'from'          => 'date',
        'to'            => 'date',
        'page'          => 'integer|egt:1',
        'per_page'      => 'integer|between:1,100',
    ];

    /** @var array<string, string> */
    protected $message = [
        'type.in'           => 'type 取值不在已知类型集合内',
        'ip_or_segment.max' => 'ip_or_segment 长度不能超过 64',
        'disposition.in'    => 'disposition 取值只能是 block/throttle/ignore',
        'from.date'         => 'from 必须是合法日期',
        'to.date'           => 'to 必须是合法日期',
        'page.integer'      => 'page 必须是整数',
        'page.egt'          => 'page 不能小于 1',
        'per_page.integer'  => 'per_page 必须是整数',
        'per_page.between'  => 'per_page 必须在 1 到 100 之间',
    ];
}
