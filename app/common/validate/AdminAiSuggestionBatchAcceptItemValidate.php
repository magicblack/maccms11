<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /admin/ai/suggestions/batch-accept` 单条 `items[]` 元素校验，
 * 同 `app\common\validate\TypeBatchItemValidate` 既定写法（控制器逐条
 * `$this->validate((array) $item, self::class)`）。
 */
final class AdminAiSuggestionBatchAcceptItemValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'id'            => 'require|integer|egt:1',
        'confirm_token' => 'require|string|length:64',
    ];

    /** @var array<string, string> */
    protected $message = [
        'id.require'            => 'id 不能为空',
        'id.integer'            => 'id 必须是整数',
        'id.egt'                => 'id 不能小于 1',
        'confirm_token.require' => 'confirm_token 不能为空',
        'confirm_token.string'  => 'confirm_token 必须是字符串',
        'confirm_token.length'  => 'confirm_token 长度必须是 64（sha256 十六进制）',
    ];
}
