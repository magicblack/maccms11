<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `PATCH /admin/pm/status` 的入参校验（，v10 `UserPm::field()`：`ids` 必填、
 * `col` 只允许 `pm_status`、`val` 只允许 `'0'`/`'1'`）。`col` 在 v11 就是端点本身，不再
 * 出现在请求体；`status` 必须是原生 JSON 整数 0 或 1（同 `AdminFollowStatusValidate`）。
 */
final class AdminPmStatusValidate extends Validate
{
    use ConcernsStrictIntegers;

    /** @var array<string, string> */
    protected $rule = [
        'ids'    => 'require|array|min:1|max:1000|is_list',
        'ids.*'  => 'require|strict_pos_int|between:1,9223372036854775807',
        'status' => 'require|native_int|in:0,1',
    ];

    /** @var array<string, string> */
    protected $message = [
        'ids.require'          => 'ids 不能为空',
        'ids.array'            => 'ids 必须是数组',
        'ids.min'              => 'ids 不能为空数组',
        'ids.max'              => 'ids 最多 1000 项',
        'ids.is_list'          => 'ids 必须是数组（不能是对象）',
        'ids.*.require'        => 'ids 元素不能为空',
        'ids.*.strict_pos_int' => 'ids 元素必须是正整数',
        'ids.*.between'        => 'ids 元素超出范围',
        'status.require'       => 'status 不能为空',
        'status.native_int'    => 'status 必须是整数',
        'status.in'            => 'status 只能是 0 或 1',
    ];

    /** 原生整数：拒绝 `"1"` 这类数字字符串、布尔与浮点。 */
    public function nativeInt(mixed $value): bool
    {
        return is_int($value);
    }
}
