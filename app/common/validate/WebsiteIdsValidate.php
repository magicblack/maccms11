<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /admin/websites/recycle`、`POST /admin/websites/restore`、
 * `DELETE /admin/websites` 共用的 `ids` 入参校验（阶段 4B「专题与网址导航
 * 后台」计划，与 `ActorIdsValidate` 同一口径：body `ids` ≤ 1000；`website.id`
 * 是 `integer unsigned`，上限按该列宽）。
 */
final class WebsiteIdsValidate extends Validate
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
