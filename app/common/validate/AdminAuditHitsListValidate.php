<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /admin/audit-hits` 查询参数校验（阶段 17「监控与安全」计划任务包
 * 17F，跨规则的审核规则命中记录列表）。`page`/`per_page` 与 `Pagination`
 * 同口径（`Pagination` 是 `final class`，不能继承，两条规则照抄一份，见
 * `VodListValidate` 同样的既定写法）；`rule_id` 可选，按规则过滤。未知
 * 查询键由控制器拦截 422（同 `Analytics` 控制器既定写法）。
 */
final class AdminAuditHitsListValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'page'     => 'integer|egt:1',
        'per_page' => 'integer|between:1,100',
        'rule_id'  => 'integer|egt:1',
    ];

    /** @var array<string, string> */
    protected $message = [
        'page.integer'     => 'page 必须是整数',
        'page.egt'         => 'page 不能小于 1',
        'per_page.integer' => 'per_page 必须是整数',
        'per_page.between' => 'per_page 必须在 1 到 100 之间',
        'rule_id.integer'  => 'rule_id 必须是整数',
        'rule_id.egt'      => 'rule_id 不能小于 1',
    ];
}
