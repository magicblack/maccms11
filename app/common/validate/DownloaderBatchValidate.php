<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `PATCH /admin/downloaders/batch` 入参校验（阶段 2A「播放器／播放服务器／
 * 下载器」计划）：`status`／`sort` 恰好其一由
 * `app\common\service\DownloaderService::batch()` 裁决。
 */
final class DownloaderBatchValidate extends Validate
{
    use ConcernsStrictIntegers;

    /** @var array<int, string> */
    protected $must = ['codes', 'status', 'sort', 'is_parse'];

    /** @var array<string, string> */
    protected $rule = [
        'codes'    => 'require|array|is_list|max:1000',
        'codes.*'  => 'require|string|max:64',
        'status'   => 'uint_if_present:0,1',
        'sort'     => 'uint_if_present:0,65535',
        'is_parse' => 'uint_if_present:0,1',
    ];

    /** @var array<string, string> */
    protected $message = [
        'codes.require'            => 'codes 不能为空',
        'codes.array'              => 'codes 必须是数组',
        'codes.is_list'            => 'codes 必须是数组（不能是对象）',
        'codes.max'                => 'codes 一次最多提交 1000 个',
        'codes.*.require'          => 'codes 元素不能为空',
        'codes.*.string'           => 'codes 元素必须是字符串',
        'codes.*.max'              => 'codes 元素长度不能超过 64',
        'status.uint_if_present'   => 'status 只能是 0 或 1',
        'sort.uint_if_present'     => 'sort 必须是 0-65535 之间的非负整数',
        'is_parse.uint_if_present' => 'is_parse 只能是 0 或 1',
    ];
}
