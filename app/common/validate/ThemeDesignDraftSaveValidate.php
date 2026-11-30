<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `PUT /admin/theme-design/{dir}/draft` 请求体形状校验。
 * `step` 的取值白名单与 `data` 的内容消毒都在
 * `app\common\service\themedesign\ThemeDesignService::saveStep()`，这里只管形状——
 * 同一个白名单不在两层各写一份，避免删掉其中一层时另一层悄悄兜底、让回归用例失去敏感性。
 * `data` 允许为空对象，所以不用 `require`（TP 的 `require` 会把空数组判为缺失），
 * 是否出现、是否为对象由控制器检查。
 */
final class ThemeDesignDraftSaveValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'step' => 'require|max:30',
    ];

    /** @var array<string, string> */
    protected $message = [
        'step.require' => 'step 不能为空',
        'step.max'     => 'step 最多 30 字',
    ];
}
