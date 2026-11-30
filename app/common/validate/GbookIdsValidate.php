<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /admin/gbook/approve`、`POST /admin/gbook/reject` 共用的 `ids` 入参校验
 * （`DELETE /admin/gbook` 自  起改用 `BatchDeleteTarget`；阶段 9 任务包 9C
 * 「留言板 + 分享」计划，同 `CommentIdsValidate` 口径：body `ids` ≤ 1000，
 * 上限同样取 PHP `int` 上限而非该列理论上的 `unsigned bigint` 上限）。
 */
final class GbookIdsValidate extends Validate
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
