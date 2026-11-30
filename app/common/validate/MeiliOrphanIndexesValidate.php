<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `DELETE /admin/meili/orphan-indexes` 请求体校验（阶段 5D-3「后台管理与
 * 自检」计划）：`uids` 是 Meili 索引 uid 数组，字符集同 `MeiliIndexNaming`
 * 的清洗规则 `[a-z0-9_-]`；是否真的是「本站命名家族里的孤儿索引」由
 * `MeiliOrphanIndexService::deleteOrphans()` 二次校验，这里只做形状校验。
 */
final class MeiliOrphanIndexesValidate extends Validate
{
    use ConcernsStrictIntegers;

    /** @var array<string, string> */
    protected $rule = [
        'uids'   => 'require|array|min:1|max:100|is_list',
        'uids.*' => 'require|string|max:100|regex:/^[a-z0-9_-]+$/',
    ];

    /** @var array<string, string> */
    protected $message = [
        'uids.require'   => 'uids 不能为空',
        'uids.array'     => 'uids 必须是数组',
        'uids.min'       => 'uids 不能为空数组',
        'uids.max'       => 'uids 一次最多提交 100 个',
        'uids.is_list'   => 'uids 必须是数组（不能是对象）',
        'uids.*.require' => 'uids 元素不能为空',
        'uids.*.string'  => 'uids 元素必须是字符串',
        'uids.*.max'     => 'uids 元素长度不能超过 100',
        'uids.*.regex'   => 'uids 元素只能包含小写字母、数字、下划线与连字符',
    ];
}
