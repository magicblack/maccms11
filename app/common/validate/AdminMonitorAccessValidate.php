<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /admin/monitor/access` 查询参数。
 * v10 越界钳制，v11 拒绝式 422；未知键由控制器拦截 422。
 */
final class AdminMonitorAccessValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'hours' => 'integer|between:1,168',
        'level' => 'integer|in:0,1,2',
        'page'  => 'integer|egt:1',
    ];
}
