<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /admin/theme-ai/generate-image` 请求体形状校验。
 * `kind` 只能是 logo|avatar（v10 `gen_image:5859` 白名单，拒绝式 422）；`message` 可选，
 * 超过 600 字符 422（v10 是静默截断，改拒绝属安全收紧，见契约）。
 */
final class AdminThemeAiGenerateImageValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'kind'    => 'require|in:logo,avatar',
        'message' => 'max:600',
    ];

    /** @var array<string, string> */
    protected $message = [
        'kind'        => 'kind 只能是 logo 或 avatar',
        'message.max' => 'message 最长 600 字符',
    ];
}
