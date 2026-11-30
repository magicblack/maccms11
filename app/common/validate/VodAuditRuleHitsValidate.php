<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /admin/vod-audit-rules/:id/hits` 查询参数校验（阶段 17「监控与安全」
 * 计划任务包 17F）。`limit` 可选，缺省值由
 * `VodAuditRuleHitService::hitsForRule()` 自身的方法默认值提供。未知查询键
 * 由控制器拦截 422（同 `Analytics` 控制器既定写法）。
 */
final class VodAuditRuleHitsValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'limit' => 'integer|between:1,100',
    ];

    /** @var array<string, string> */
    protected $message = [
        'limit.integer' => 'limit 必须是整数',
        'limit.between' => 'limit 必须在 1 到 100 之间',
    ];
}
