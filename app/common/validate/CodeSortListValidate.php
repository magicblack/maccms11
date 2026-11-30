<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * 播放器／播放服务器／下载器「逐条排序一次提交」入参校验：
 * `items` 是 `[{code, sort}]`，三张表共用。元素内多余的键、`sort` 越界由 `ConcernsCodeDictionary::updateSorts()`
 * 再判一次（Validate 的通配规则不检查多余键）。
 */
final class CodeSortListValidate extends Validate
{
    use ConcernsStrictIntegers;

    /** @var array<int, string> */
    protected $must = ['items'];

    /** @var array<string, string> */
    protected $rule = [
        'items'        => 'require|array|is_list|max:1000',
        'items.*'      => 'require|array',
        'items.*.code' => 'require|string|max:64',
        'items.*.sort' => 'require|strict_uint|between:0,65535',
    ];

    /** @var array<string, string> */
    protected $message = [
        'items.require'            => 'items 不能为空',
        'items.array'              => 'items 必须是数组',
        'items.is_list'            => 'items 必须是数组（不能是对象）',
        'items.max'                => 'items 一次最多提交 1000 条',
        'items.*.require'          => 'items 元素不能为空',
        'items.*.array'            => 'items 元素必须是对象',
        'items.*.code.require'     => 'code 不能为空',
        'items.*.code.string'      => 'code 必须是字符串',
        'items.*.code.max'         => 'code 长度不能超过 64',
        'items.*.sort.require'     => 'sort 不能为空',
        'items.*.sort.strict_uint' => 'sort 必须是非负整数',
        'items.*.sort.between'     => 'sort 必须在 0-65535 之间',
    ];
}
