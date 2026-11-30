<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `PUT /api/pm/settings` 请求体形状校验（阶段 9 任务包 9E）。
 */
final class PmSettingsValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'allow_stranger' => 'require|boolean',
    ];

    /** @var array<string, string> */
    protected $message = [
        'allow_stranger.require' => 'allow_stranger 不能为空',
        'allow_stranger.boolean' => 'allow_stranger 必须是布尔值',
    ];
}
