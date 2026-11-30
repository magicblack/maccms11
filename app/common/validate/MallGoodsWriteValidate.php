<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * 后台积分商城商品创建/更新入参校验（阶段 11「会员变现」计划任务包 11E
 * 「积分商城 + 提现」）。PUT 语义为整体替换，同 `TaskWriteValidate`/
 * `SignMilestoneWriteValidate` 既定写法。`ext` 的深层语义（`type=vip`
 * 时必须含合法的 `group_id` 与 `days`（或旧的 `duration`，），`type=card`/`download_quota`
 * 同理，阶段 19W「后台运营补齐（二）」计划新增）由
 * `MallGoodsService::normalize()` 校验——think-validate 的规则表达不了
 * "随 `type` 取值而不同的字段要求"，这类跨字段业务规则统一放 Service 层。
 */
final class MallGoodsWriteValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'name'   => 'require|string|max:100',
        'type'   => 'require|in:vip,card,download_quota,entity',
        'points' => 'require|integer|egt:0',
        'stock'  => 'require|integer|egt:0',
        'sort'   => 'integer',
        'status' => 'integer|in:0,1',
        'ext'    => 'array',
    ];

    /** @var array<string, string> */
    protected $message = [
        'name.require'   => 'name 不能为空',
        'name.max'       => 'name 长度不能超过 100',
        'type.require'   => 'type 不能为空',
        'type.in'        => 'type 只能是 vip、card、download_quota 或 entity',
        'points.require' => 'points 不能为空',
        'points.egt'     => 'points 不能为负数',
        'stock.require'  => 'stock 不能为空',
        'stock.egt'      => 'stock 不能为负数',
        'status.in'      => 'status 只能是 0 或 1',
        'ext.array'      => 'ext 必须是对象/数组',
    ];
}
