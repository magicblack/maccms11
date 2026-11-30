<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /admin/safety/checkup/fix` 请求体形状校验（阶段 18「安全巡检」
 * 计划任务包 18K-A「A2 一键修复」）：只做"必须是非空字符串"这层类型
 * 校验，`action` 是否命中白名单由
 * `app\common\service\security\SecurityCheckupService::fix()` 判定
 * （422 `safety_fix_action_unknown`），与
 * `AdminDatabaseMaintainValidate` 对 `action`/`table` 的分工是同一个
 * 口径：形状校验在这层，语义白名单在服务层。
 */
final class AdminSafetyFixValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'action' => 'require|string',
    ];

    /** @var array<string, string> */
    protected $message = [
        'action.require' => 'action 不能为空',
        'action.string'  => 'action 必须是字符串',
    ];
}
