<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /admin/batch-player` 请求体形状校验（阶段 12「后台管理全集」
 * 计划任务包 12E，v11 取舍 5）：`new` 是替换成的新 `code`，格式同 `old`；
 * `fingerprint` 校验与 `AdminDataReplaceSubmitValidate` 同一做法。
 */
final class AdminBatchPlayerSubmitValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'field'       => 'require|in:flag,server',
        'target'      => 'in:all,play,down',
        'old'         => 'require|regex:/^[A-Za-z0-9_-]{1,30}$/',
        'new'         => 'require|regex:/^[A-Za-z0-9_-]{1,30}$/',
        'fingerprint' => 'require|regex:/^[0-9a-f]{64}$/',
    ];

    /** @var array<string, string> */
    protected $message = [
        'field.require'       => 'field 不能为空',
        'field.in'            => 'field 必须是 flag 或 server',
        'target.in'           => 'target 必须是 all、play 或 down',
        'old.require'         => 'old 不能为空',
        'old.regex'           => 'old 必须匹配 ^[A-Za-z0-9_-]{1,30}$',
        'new.require'         => 'new 不能为空',
        'new.regex'           => 'new 必须匹配 ^[A-Za-z0-9_-]{1,30}$',
        'fingerprint.require' => 'fingerprint 不能为空',
        'fingerprint.regex'   => 'fingerprint 必须是 64 位十六进制字符串（sha256）',
    ];
}
