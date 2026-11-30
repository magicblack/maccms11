<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /admin/data-replace/preview` 请求体形状校验（阶段 12「后台管理
 * 全集」计划任务包 12E）：只做类型/取值范围这层校验，`table`/`field`
 * 是否命中白名单由 `app\common\service\data\DataFieldWhitelist` 判定
 * （422 `data_replace_target_invalid`）——v11 取舍 5，不接受请求里任意
 * 的 `table.column`。
 */
final class AdminDataReplacePreviewValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'table'      => 'require|string',
        'field'      => 'require|string',
        'match_mode' => 'require|in:exact,contains',
        'search'     => 'require|string|min:1',
    ];

    /** @var array<string, string> */
    protected $message = [
        'table.require'      => 'table 不能为空',
        'table.string'       => 'table 必须是字符串',
        'field.require'      => 'field 不能为空',
        'field.string'       => 'field 必须是字符串',
        'match_mode.require' => 'match_mode 不能为空',
        'match_mode.in'      => 'match_mode 必须是 exact 或 contains',
        'search.require'     => 'search 不能为空',
        'search.string'      => 'search 必须是字符串',
        'search.min'         => 'search 不能为空字符串',
    ];
}
