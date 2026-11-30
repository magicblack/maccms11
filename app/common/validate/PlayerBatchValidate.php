<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `PATCH /admin/players/batch` 入参校验（阶段 2A「播放器／播放服务器／下载器」
 * 计划）：`status`／`sort`／`parse_url` 恰好其一由
 * `app\common\service\PlayerService::batchFields()` 裁决（这里只做类型/长度
 * 校验，出现哪个字段就校验哪个）。
 */
final class PlayerBatchValidate extends Validate
{
    use ConcernsStrictIntegers;

    /**
     * 独立审核第一轮 P3-3：`parse_url` 键存在时不允许是 `null`，理由同
     * `PlayerWriteValidate::$must`。
     *
     * @var array<int, string>
     */
    protected $must = ['codes', 'status', 'sort', 'parse_url', 'is_parse'];

    /** @var array<string, string> */
    protected $rule = [
        'codes'     => 'require|array|is_list|max:1000',
        'codes.*'   => 'require|string|max:64',
        'status'    => 'uint_if_present:0,1',
        'sort'      => 'uint_if_present:0,65535',
        'parse_url' => 'string_if_present:255',
        'is_parse'  => 'uint_if_present:0,1',
    ];

    /** @var array<string, string> */
    protected $message = [
        'codes.require'               => 'codes 不能为空',
        'codes.array'                 => 'codes 必须是数组',
        'codes.is_list'               => 'codes 必须是数组（不能是对象）',
        'codes.max'                   => 'codes 一次最多提交 1000 个',
        'codes.*.require'             => 'codes 元素不能为空',
        'codes.*.string'              => 'codes 元素必须是字符串',
        'codes.*.max'                 => 'codes 元素长度不能超过 64',
        'status.uint_if_present'      => 'status 只能是 0 或 1',
        'sort.uint_if_present'        => 'sort 必须是 0-65535 之间的非负整数',
        'parse_url.string_if_present' => 'parse_url 不能为空，且必须是字符串，长度不能超过 255',
        'is_parse.uint_if_present'    => 'is_parse 只能是 0 或 1',
    ];
}
