<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * 后台签到里程碑创建/更新入参校验（阶段 11「会员变现」计划任务包 11B
 * 「签到 + 任务 + 里程碑」）。`update` 场景（PUT）去掉必填：只写提交的字段。
 */
final class SignMilestoneWriteValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'name'        => 'require|string|max:100',
        'days'        => 'require|integer|egt:1',
        'points'      => 'require|integer|egt:0',
        'icon'        => 'string|max:255',
        'description' => 'string|max:255',
        'sort'        => 'integer',
        'status'      => 'integer|in:0,1',
    ];

    /** @var array<string, string> */
    protected $message = [
        'name.require'    => 'name 不能为空',
        'name.max'        => 'name 长度不能超过 100',
        'days.require'    => 'days 不能为空',
        'days.egt'        => 'days 不能小于 1',
        'points.require'  => 'points 不能为空',
        'points.egt'      => 'points 不能为负数',
        'icon.max'        => 'icon 长度不能超过 255',
        'description.max' => 'description 长度不能超过 255',
        'status.in'       => 'status 只能是 0 或 1',
    ];

    public function sceneUpdate(): self
    {
        return $this->remove('name', 'require')->remove('days', 'require')->remove('points', 'require');
    }
}
