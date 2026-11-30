<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /api/recommend` 查询参数的形状校验（阶段 19「运维支撑与合规收尾」
 * 计划任务包 19M，v10 对照 `Recommend::list()`）。`limit` 越界钳制（非
 * 拒绝）在 `app\common\service\RecommendService::list()`，故意只校验
 * 类型，不用 `between:` 拒绝越界值——同 `TopicRecommendValidate` 的
 * `num` 字段一致口径，照抄 v10「`< 1` 回退默认值 12、`> 30` 钳到 30」的
 * 静默钳制行为。
 */
final class RecommendListValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'limit' => 'integer',
        'mid'   => 'integer|in:1,2,12',
    ];

    /** @var array<string, string> */
    protected $message = [
        'limit.integer' => 'limit 必须是整数',
        'mid.integer'   => 'mid 必须是整数',
        'mid.in'        => 'mid 只能是 1、2、12',
    ];
}
