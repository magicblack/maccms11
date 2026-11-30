<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /admin/ai/editor-assist` 请求体形状校验。`system_prompt`/
 * `user_prompt` 的截断（32000 字符）与"两者皆空 422"判定在
 * `app\common\service\ai\EditorAssistService` 完成，本类只做顶层类型检查。
 */
final class AdminEditorAssistValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'system_prompt' => 'string',
        'user_prompt'   => 'string',
    ];

    /** @var array<string, string> */
    protected $message = [
        'system_prompt.string' => 'system_prompt 必须是字符串',
        'user_prompt.string'   => 'user_prompt 必须是字符串',
    ];
}
