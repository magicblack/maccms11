<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * 扩展分类创建/更新入参校验（阶段 1「配置入库」计划）。唯一键 `(mid, name)`
 * 的判重在 app\common\service\KlassService。
 *
 * 独立审核第一轮 P3-3：`name` 的真正业务上限（60）按规范化之后的长度判断，
 * 放在 `KlassService::assertNameValid()`（规范化本身复用
 * `TagService::normalizeName()`），这里只留一个宽松上限，理由同
 * `TagWriteValidate`。
 */
final class ClassWriteValidate extends Validate
{
    use ConcernsStrictIntegers;

    /** @var array<string, string> */
    protected $rule = [
        'name' => 'require|string|max:500',
        'mid'  => 'require|strict_uint|in:0,1,2,3,8,9,11,12',
    ];

    /** @var array<string, string> */
    protected $message = [
        'name.require'    => 'name 不能为空',
        'name.max'        => 'name 长度不能超过 500',
        'mid.require'     => 'mid 不能为空',
        'mid.strict_uint' => 'mid 必须是非负整数',
        'mid.in'          => 'mid 取值非法',
    ];
}
