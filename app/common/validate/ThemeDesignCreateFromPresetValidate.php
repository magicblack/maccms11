<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

final class ThemeDesignCreateFromPresetValidate extends Validate
{
    /** @var array<string, string|array<int, string>> */
    protected $rule = [
        'preset_id' => 'require|max:64',
        'new_dir'   => 'require|regex:/^[a-z][a-z0-9_-]{1,31}$/',
        'new_name'  => 'require|max:100',
        'new_intro' => 'max:500',
        'base_dir'  => 'regex:/^[a-z][a-z0-9_-]{1,31}$/',
    ];
}
