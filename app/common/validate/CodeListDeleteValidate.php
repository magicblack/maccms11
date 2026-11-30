<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * 播放器／播放服务器／下载器批量删除入参校验（阶段 2A「播放器／播放服务器／
 * 下载器」计划）：主键是字符串 `code`（不是自增 id），三张表共用同一个形状，
 * 不需要分别各写一份。
 */
final class CodeListDeleteValidate extends Validate
{
    use ConcernsStrictIntegers;

    /** @var array<int, string> */
    protected $must = ['codes'];

    /** @var array<string, string> */
    protected $rule = [
        'codes'   => 'require|array|is_list|max:1000',
        'codes.*' => 'require|string|max:64',
    ];

    /** @var array<string, string> */
    protected $message = [
        'codes.require'   => 'codes 不能为空',
        'codes.array'     => 'codes 必须是数组',
        'codes.is_list'   => 'codes 必须是数组（不能是对象）',
        'codes.max'       => 'codes 一次最多提交 1000 个',
        'codes.*.require' => 'codes 元素不能为空',
        'codes.*.string'  => 'codes 元素必须是字符串',
        'codes.*.max'     => 'codes 元素长度不能超过 64',
    ];
}
