<?php

declare(strict_types=1);

namespace app\common\validate;

use app\common\service\plugin\mpt\MptRuleService;
use think\Validate;

/**
 * `GET /admin/plugins/mpt/unlocks` 查询参数形状校验（阶段 18「插件体系」
 * 计划任务包 18D「mpt（会员付费点播）」）。出现本表之外的查询键由控制器
 * `array_diff_key()` 拦截 422。
 *
 * `scope_type`/`scope_id` 是独立审核 P1-1 返工后新增的过滤条件——
 * `plugin_mpt_unlock` 的唯一身份已经改锚为 `(user_id, scope_type,
 * scope_id)`，`rule_id` 只是当次解锁时的规则快照，规则被删除/替换后不
 * 回填，按 `rule_id` 过滤可能查不到已经失效的规则对应的记录。
 */
final class AdminMptUnlockListValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'user_id'    => 'integer|gt:0',
        'rule_id'    => 'integer|gt:0',
        'scope_type' => 'string|in:' . MptRuleService::SCOPE_TYPE . ',' . MptRuleService::SCOPE_TOPIC,
        'scope_id'   => 'integer|gt:0',
        'page'       => 'integer|egt:1',
        'per_page'   => 'integer|between:1,100',
    ];

    /** @var array<string, string> */
    protected $message = [
        'user_id.gt'       => 'user_id 必须大于 0',
        'rule_id.gt'       => 'rule_id 必须大于 0',
        'scope_type.in'    => 'scope_type 只能是 type 或 topic',
        'scope_id.gt'      => 'scope_id 必须大于 0',
        'page.egt'         => 'page 不能小于 1',
        'per_page.between' => 'per_page 必须在 1 到 100 之间',
    ];
}
