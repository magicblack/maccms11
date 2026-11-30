<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /admin/cash` 查询参数形状校验（阶段 11「会员变现」计划任务包
 * 11E「积分商城 + 提现」）。出现本表之外的查询键由控制器
 * `array_diff_key()` 拦截 422。
 */
final class AdminCashListValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        // `3`=已撤销（阶段 19U 新增，见 `CashService::cancel()` 类文档）。
        'status'   => 'integer|in:0,1,2,3',
        'user_id'  => 'integer|gt:0',
        'keyword'  => 'max:50',
        'page'     => 'integer|egt:1',
        'per_page' => 'integer|between:1,100',
    ];

    /** @var array<string, string> */
    protected $message = [
        'status.in'        => 'status 只能是 0、1、2 或 3',
        'user_id.gt'       => 'user_id 必须大于 0',
        'keyword.max'      => 'keyword 最多 50 个字符',
        'page.egt'         => 'page 不能小于 1',
        'per_page.between' => 'per_page 必须在 1 到 100 之间',
    ];
}
