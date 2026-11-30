<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `PATCH /admin/follows/status` 的顶层入参校验（，对应 v10 `Follow::field()` 的
 * `follow_status`）：`status` 必须是原生 JSON 整数 0 或 1（`"1"` 字符串、布尔、浮点都 422，
 * v10 只接受 `'0'`/`'1'`，v11 请求体是 JSON，类型可辨）。`pairs` 的形状与逐项校验在
 * `FollowService::assertPairs()`（与 `DELETE /admin/follows` 共用同一份）。
 */
final class AdminFollowStatusValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'pairs'  => 'require|array',
        'status' => 'require|native_int|in:0,1',
    ];

    /** @var array<string, string> */
    protected $message = [
        'pairs.require'     => 'pairs 不能为空',
        'pairs.array'       => 'pairs 必须是数组',
        'status.require'    => 'status 不能为空',
        'status.native_int' => 'status 必须是整数',
        'status.in'         => 'status 只能是 0 或 1',
    ];

    /** 原生整数：拒绝 `"1"` 这类数字字符串、布尔与浮点。 */
    public function nativeInt(mixed $value): bool
    {
        return is_int($value);
    }
}
