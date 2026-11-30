<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /admin/theme-ai/generate-apply` 请求体形状校验（，PR B1，
 * v10 `generate_apply:5435`）。`colors` 必须是数组（键级 validHex 由
 * Service 的白名单消毒判）；`font_family` 白名单在 Service（照 v10 复用
 * generate 的字体栈白名单）；`font_size` 12..22 越界不报错——由消毒忽略
 * （v10 同：消毒后没有任何字段生效才报错）。
 */
final class AdminThemeAiApplyValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'colors'      => 'array',
        'font_family' => 'max:200',
        'font_size'   => 'integer|between:12,22',
        'new_name'    => 'max:60',
        'new_dir'     => 'regex:/^[a-z][a-z0-9_-]{0,31}$/',
    ];

    /** @var array<string, string> */
    protected $message = [
        'colors'      => 'colors 必须是对象',
        'font_family' => 'font_family 最长 200 字符',
        'font_size'   => 'font_size 只能是 12..22 的整数',
        'new_name'    => 'new_name 最长 60 字符',
        'new_dir'     => 'new_dir 只能是小写字母开头的 2-32 位字母数字下划线连字符',
    ];
}
