<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /admin/theme-design/{dir}/rollback` 请求体形状校验。
 * `ts` 必须是 17 位数字的格式判断在 `ThemeDesignService::rollback()`。
 */
final class ThemeDesignRollbackValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'ts' => 'require|max:30',
    ];

    /** @var array<string, string> */
    protected $message = [
        'ts.require' => 'ts 不能为空',
        'ts.max'     => 'ts 最多 30 字',
    ];
}
