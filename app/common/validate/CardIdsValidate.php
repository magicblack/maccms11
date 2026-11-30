<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `DELETE /admin/cards`（`ids` 形态）批量删除入参校验（阶段 19W「后台
 * 运营补齐（二）」计划）。写法照抄 `VodIdsValidate`——`card.id` 同样是
 * `integer unsigned`，上限一致。
 *
 * `all=true` 全量清空走独立的 `CardDeleteAllValidate`（阶段 19W 返工
 * 第 1 项），不是同一个校验器上加个可选 `ids`——ThinkValidate 的通配符
 * 规则（`ids.*`）即使 `ids` 整个键不存在也会补一个 `null` 元素去跑
 * `ids.*.require`（见 `Validate::checkItems()`：`getDataSet()` 命中空
 * 结果时 `$values[$name] = null`，照样进 `checkItem()`），也就是说只要
 * 规则里同时留着 `ids.*`，`ids` 就不可能真正"可选"，会在
 * `all=true`（本就没打算传 `ids`）时被误判成"ids 元素不能为空"而报
 * 422——这是本仓库第一次踩这个 ThinkValidate 行为，用两个独立校验器
 * 分流是唯一干净的绕过方式。
 */
final class CardIdsValidate extends Validate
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
