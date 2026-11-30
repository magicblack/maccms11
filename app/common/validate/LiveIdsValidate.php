<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `DELETE /admin/lives` 的 `ids` 入参校验（阶段 4C「直播后台」计划任务
 * 4C-2），与 `WebsiteIdsValidate` 同一口径：body `ids` ≤ 1000；`live.id`
 * 是 `integer unsigned`，上限按该列宽。`live` 无回收站，没有
 * recycle/restore 端点，因此没有 `LiveIdsValidate` 之外的其它 ids 校验
 * 复用场景。
 */
final class LiveIdsValidate extends Validate
{
    use ConcernsStrictIntegers;

    /** @var array<string, mixed> */
    protected $rule = [
        'ids'   => 'require|array|min:1|max:1000|is_list',
        'ids.*' => 'require|strict_pos_int|between:1,4294967295',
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
