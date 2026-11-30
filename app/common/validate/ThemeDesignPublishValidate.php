<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /admin/theme-design/{dir}/publish` 请求体形状校验。
 * `new_dir` 的格式与保留名、`mode=new` 时 `new_name` 必填，都在
 * `ThemeDesignService::publish()`（目录名正则自带 32 位上限，不在这里重复）。
 */
final class ThemeDesignPublishValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'mode'      => 'in:update,new',
        'new_name'  => 'max:100',
        'new_intro' => 'max:500',
    ];

    /** @var array<string, string> */
    protected $message = [
        'mode.in'       => 'mode 取值只能是 update 或 new',
        'new_name.max'  => 'new_name 最多 100 字',
        'new_intro.max' => 'new_intro 最多 500 字',
    ];
}
