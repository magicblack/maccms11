<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /admin/audits` 查询参数形状校验（阶段 17「监控与安全」计划任务包
 * 17A）。出现本表之外的查询键由控制器 `array_diff_key()` 拦截 422
 * （同 `app\admin\controller\PaymentCallback::index()` 既定写法）。
 *
 * **`admin_id` 下界是 0，不是 1**（独立审核 P1-4-3）：`admin_id=0` 不是死
 * 查询——`AdminAuditPruneService::prune()` 写的系统清理记录固定用
 * `admin_id=0`/`admin_username='system'`（见该类文档），是取舍 1「清理动作
 * 本身要写一条审计记录」里最不该查不到的一条。若下界是 1，前端永远筛不出
 * 这条记录，所以这里放开到 `egt:0`，与 `docs/contracts/openapi.yaml`
 * `admin_id` 参数的 `minimum: 0` 保持一致。
 */
final class AdminAuditsListValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'admin_id'        => 'integer|egt:0',
        'action'          => 'string|max:100',
        'success'         => 'integer|in:0,1',
        'target_resource' => 'string|max:60',
        'keyword'         => 'string|max:100',
        'method'          => 'alpha|max:10',
        'from'            => 'date',
        'to'              => 'date',
        'page'            => 'integer|egt:1',
        'per_page'        => 'integer|between:1,100',
    ];

    /** @var array<string, string> */
    protected $message = [
        'admin_id.integer'    => 'admin_id 必须是整数',
        'admin_id.egt'        => 'admin_id 不能小于 0',
        'action.max'          => 'action 长度不能超过 100',
        'success.integer'     => 'success 必须是整数',
        'success.in'          => 'success 取值只能是 0 或 1',
        'target_resource.max' => 'target_resource 长度不能超过 60',
        'keyword.max'         => 'keyword 长度不能超过 100',
        'method.alpha'        => 'method 只能是字母',
        'method.max'          => 'method 长度不能超过 10',
        'from.date'           => 'from 必须是合法日期',
        'to.date'             => 'to 必须是合法日期',
        'page.integer'        => 'page 必须是整数',
        'page.egt'            => 'page 不能小于 1',
        'per_page.integer'    => 'per_page 必须是整数',
        'per_page.between'    => 'per_page 必须在 1 到 100 之间',
    ];
}
