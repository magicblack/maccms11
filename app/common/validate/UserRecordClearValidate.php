<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `DELETE /api/user/records` 查询参数的形状校验（阶段 6 计划任务包 6B
 * 「收藏与观看历史」）。`type` 必填由 Service 层判断（think-validate 的
 * `require` 只能校验"键存在"，query string 里出现空字符串 `type=` 会通过
 * `require` 但语义上等于没传；一律交给 `UserRecordService::clear()` 统一
 * 判断，避免两处校验口径不一致）。未知顶层键的拒绝同样交给 Service。
 */
final class UserRecordClearValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'mid'  => 'integer|gt:0',
        'type' => 'integer',
    ];

    /** @var array<string, string> */
    protected $message = [
        'mid.integer'  => 'mid 必须是整数',
        'mid.gt'       => 'mid 必须大于 0',
        'type.integer' => 'type 必须是整数',
    ];
}
