<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `PUT /admin/links/batch` 请求体形状校验（阶段 19W「后台运营补齐
 * （二）」计划，照抄 v10 `Link::batch()` 的表格式整行提交语义：管理员在
 * 一个可编辑表格里改多行，一次性提交）。
 *
 * 这里只校验形状（`items` 是非空数组、每项含正整数 `id`），字段级校验
 * （`name`/`url`/`logo`/`sort`/`type` 的长度、格式、XSS 字符集）复用
 * `LinkService::buildAttributes()`——同单条 `PUT /admin/links/:id` 的
 * 既定分工，不在这里重复实现一遍。
 */
final class LinkBatchUpdateValidate extends Validate
{
    use ConcernsStrictIntegers;

    /** @var array<string, mixed> */
    protected $rule = [
        'items'      => 'require|array|min:1|max:1000|is_list',
        'items.*'    => 'require|array',
        'items.*.id' => 'require|strict_pos_int|between:1,65535',
    ];

    /** @var array<string, string> */
    protected $message = [
        'items.require'             => 'items 不能为空',
        'items.array'               => 'items 必须是数组',
        'items.min'                 => 'items 不能为空数组',
        'items.max'                 => 'items 最多 1000 项',
        'items.is_list'             => 'items 必须是数组（不能是对象）',
        'items.*.require'           => 'items 元素不能为空',
        'items.*.array'             => 'items 元素必须是对象',
        'items.*.id.require'        => 'items 元素的 id 不能为空',
        'items.*.id.strict_pos_int' => 'items 元素的 id 必须是正整数',
        'items.*.id.between'        => 'items 元素的 id 超出范围',
    ];
}
