<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /admin/theme-ai/generate-design` 请求体形状校验。
 * `spec` 必填（空串 422，v10 `ai_empty_spec` 语义）；**这里刻意不设长度上限**：
 * 超长由 Service 照 v10 静默截断到 12000（`generate:5293`，契约同），422 会发生在
 * 限流计数之后白白耗额度，也与契约矛盾。目录名
 * 只校验字符集，合法性/保留目录/已存在由产线写口判定。
 */
final class AdminThemeAiGenerateDesignValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'spec'     => 'require',
        'new_name' => 'max:60',
        'new_dir'  => 'regex:/^[a-z][a-z0-9_-]{0,31}$/',
    ];

    /** @var array<string, string> */
    protected $message = [
        'spec.require' => 'spec 必填',
        'new_name.max' => 'new_name 最长 60 字符',
        'new_dir'      => 'new_dir 只能是小写字母开头的 2-32 位字母数字下划线连字符',
    ];
}
