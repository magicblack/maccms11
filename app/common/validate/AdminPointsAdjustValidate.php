<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /admin/users/:id/points/adjust` 请求体形状校验（阶段 11「会员
 * 变现」计划任务包 11A）。`delta` 是否为 0、绝对值是否超过
 * `config.points.admin_adjust_max` 在
 * `app\common\service\points\PointsLedgerService::adminAdjust()` 里判断
 * （上限是运行时可调配置，Validate 层校验不到）。`idempotency_key` 由调用
 * 方生成（如管理端本次点击的操作流水号），重复提交同一个值只记一次台账。
 */
final class AdminPointsAdjustValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'delta'           => 'require|integer',
        'remark'          => 'string|max:100',
        'idempotency_key' => 'require|string|max:120',
    ];

    /** @var array<string, string> */
    protected $message = [
        'delta.require'           => 'delta 不能为空',
        'delta.integer'           => 'delta 必须是整数',
        'remark.string'           => 'remark 必须是字符串',
        'remark.max'              => 'remark 长度不能超过 100',
        'idempotency_key.require' => 'idempotency_key 不能为空',
        'idempotency_key.string'  => 'idempotency_key 必须是字符串',
        'idempotency_key.max'     => 'idempotency_key 长度不能超过 120',
    ];
}
