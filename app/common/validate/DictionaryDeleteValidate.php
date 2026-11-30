<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * 标签/扩展分类批量删除入参校验（阶段 1「配置入库」计划），复用分类切片踩过
 * 的坑：`ids` 必须是 list（拒绝 JSON 对象）、元素严格正整数（think-validate
 * 内置 `integer` 规则不严格，见 ConcernsStrictIntegers 的类注释）。
 *
 * 独立审核第一轮 P2-3：`tag`/`class` 的主键是 `integer unsigned`（INT，上限
 * 4294967295），不是分类切片 `type.id` 那种 `smallint`（上限 65535）——沿用
 * 65535 会把一个本来合法、只是数字比较大的 id 提前挡在校验层，得等真的用到
 * 超大 id 的场景才会发现上限抄错了表。上限对齐 INT unsigned 的真实取值范围；
 * 另加 `max:1000` 防一次提交塞进不合理数量的 id（`max` 规则对数组是按元素个数
 * 判断，见 think-validate `Validate::max()`）。重复 id（如 `[5,5]`）不在这里
 * 挡——那不是"值不合法"，是业务层的去重问题，交给 Service 的
 * `array_unique()`（同 `TypeService::normalizeIds()` 的先例）。
 */
final class DictionaryDeleteValidate extends Validate
{
    use ConcernsStrictIntegers;

    /** @var array<int, string> */
    protected $must = ['ids'];

    /** @var array<string, string> */
    protected $rule = [
        'ids'   => 'require|array|is_list|max:1000',
        'ids.*' => 'require|strict_pos_int|between:1,4294967295',
    ];

    /** @var array<string, string> */
    protected $message = [
        'ids.require'          => 'ids 不能为空',
        'ids.array'            => 'ids 必须是数组',
        'ids.is_list'          => 'ids 必须是数组（不能是对象）',
        'ids.max'              => 'ids 一次最多提交 1000 个',
        'ids.*.require'        => 'ids 元素不能为空',
        'ids.*.strict_pos_int' => 'ids 元素必须是正整数',
        'ids.*.between'        => 'ids 元素必须在 1-4294967295 之间',
    ];
}
