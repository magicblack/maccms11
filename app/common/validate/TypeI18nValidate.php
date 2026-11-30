<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `PUT /admin/types/{id}/i18n/{lang}` 请求体校验（分类切片计划）。
 * `lang` 是路由参数，由 app\common\service\TypeService::upsertI18n() 按
 * `config('lang.allow_lang_list')` 校验，不在这里重复声明枚举。
 */
final class TypeI18nValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'name'      => 'string|max:60',
        'seo_key'   => 'string|max:255',
        'seo_des'   => 'string|max:255',
        'seo_title' => 'string|max:255',
        'extend'    => 'checkExtend',
    ];

    protected function checkExtend(mixed $value): bool
    {
        return $value === null || $value instanceof \stdClass;
    }
}
