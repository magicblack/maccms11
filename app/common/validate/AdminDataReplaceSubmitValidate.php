<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /admin/data-replace` 请求体形状校验（阶段 12「后台管理全集」
 * 计划任务包 12E，v11 取舍 5）：在预览校验的基础上多两项——`replace`
 * （允许空字符串，"替换成空"是合法用例，如清空跳转地址）与 `fingerprint`
 * （64 位十六进制 sha256，必须与预览时返回的一致，否则
 * `DataReplaceTaskService::submitGeneric()` 判定为 409
 * `data_replace_fingerprint_stale`）。
 */
final class AdminDataReplaceSubmitValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'table'       => 'require|string',
        'field'       => 'require|string',
        'match_mode'  => 'require|in:exact,contains',
        'search'      => 'require|string|min:1',
        'replace'     => 'string',
        'fingerprint' => 'require|regex:/^[0-9a-f]{64}$/',
    ];

    /** @var array<string, string> */
    protected $message = [
        'table.require'       => 'table 不能为空',
        'table.string'        => 'table 必须是字符串',
        'field.require'       => 'field 不能为空',
        'field.string'        => 'field 必须是字符串',
        'match_mode.require'  => 'match_mode 不能为空',
        'match_mode.in'       => 'match_mode 必须是 exact 或 contains',
        'search.require'      => 'search 不能为空',
        'search.string'       => 'search 必须是字符串',
        'search.min'          => 'search 不能为空字符串',
        'replace.string'      => 'replace 必须是字符串',
        'fingerprint.require' => 'fingerprint 不能为空',
        'fingerprint.regex'   => 'fingerprint 必须是 64 位十六进制字符串（sha256）',
    ];
}
