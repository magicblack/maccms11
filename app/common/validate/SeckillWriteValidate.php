<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * 后台秒杀活动创建/更新入参校验（阶段 11「会员变现」计划任务包 11D
 * 「优惠券 + 秒杀」）。PUT 语义为整体替换；`target_type` 当前只接受
 * `vip_group`（其它标的类型留给后续任务包），`target_id` 是否为已存在的会员组在
 * `app\common\service\seckill\SeckillService::assertBusinessRules()`。
 *
 * ：口径照 v10 `application/common/validate/Seckill.php`——`target_id>=3`、
 * `origin_points`/`price_points>=1`、起止时间可省略或 `null`（不限）；`target_long`
 * 不在白名单时由 Service 存为 `month`（v10 `Seckill::save()`），这里只限长度。
 */
final class SeckillWriteValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'name'          => 'require|string|max:100',
        'target_type'   => 'require|string|in:vip_group',
        'target_id'     => 'require|integer|egt:3',
        'target_long'   => 'require|string|max:20',
        'origin_points' => 'require|integer|egt:1',
        'price_points'  => 'require|integer|egt:1',
        'total'         => 'require|integer|egt:1',
        'per_user'      => 'integer|egt:1',
        'start_at'      => 'date',
        'end_at'        => 'date',
        'status'        => 'integer|in:0,1',
    ];

    /** @var array<string, string> */
    protected $message = [
        'name.require'          => 'name 不能为空',
        'name.max'              => 'name 长度不能超过 100',
        'target_type.require'   => 'target_type 不能为空',
        'target_type.in'        => 'target_type 目前只支持 vip_group',
        'target_id.require'     => 'target_id 不能为空',
        'target_id.egt'         => 'target_id 不能小于 3',
        'target_long.require'   => 'target_long 不能为空',
        'target_long.max'       => 'target_long 长度不能超过 20',
        'origin_points.require' => 'origin_points 不能为空',
        'origin_points.egt'     => 'origin_points 不能小于 1',
        'price_points.require'  => 'price_points 不能为空',
        'price_points.egt'      => 'price_points 不能小于 1',
        'total.require'         => 'total 不能为空',
        'total.egt'             => 'total 不能小于 1',
        'per_user.egt'          => 'per_user 不能小于 1',
        'start_at.date'         => 'start_at 必须是合法日期时间',
        'end_at.date'           => 'end_at 必须是合法日期时间',
        'status.in'             => 'status 只能是 0 或 1',
    ];
}
