<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /admin/comments/audit`、`POST /admin/comments/block` 共用的 `ids` 入参校验
 * （`DELETE /admin/comments` 自  起改用 `BatchDeleteTarget`；阶段 9 任务包 9B
 * 「评论」计划，同 `VodIdsValidate` 口径：body `ids` ≤ 1000）。
 * `comment.id` 是 `biginteger unsigned`，上限用 PHP 能安全表示的
 * `9223372036854775807`（`int` 上限），不是该列理论上的
 * `18446744073709551615`——评论自增 id 现实中不可能触达这个量级，
 * 与其为超出 PHP int 范围的字符串 id 另开一套字符串比较逻辑，不如直接
 * 采用同 `int` 上限一致、其余业务代码全程按 PHP `int` 处理 id 的口径。
 */
final class CommentIdsValidate extends Validate
{
    use ConcernsStrictIntegers;

    /** @var array<string, mixed> */
    protected $rule = [
        'ids'   => 'require|array|min:1|max:1000|is_list',
        'ids.*' => 'require|strict_pos_int|between:1,9223372036854775807',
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
    ];
}
