<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /admin/content-i18n/translate` 请求体形状校验。`to`/`from` 是否在九种语言内、
 * `text` 长度上限与 `content_type` 字符白名单的取值校验在
 * `app\common\service\ai\ContentTranslateService::assertInput()`（唯一一份，不在此重复）；本类只管必填与类型。
 */
final class AdminContentI18nTranslateValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'text'         => 'require|string',
        'to'           => 'require|string|max:10',
        'from'         => 'string|max:10',
        'content_type' => 'string|max:64',
    ];

    /** @var array<string, string> */
    protected $message = [
        'text.require' => 'text 不能为空',
        'to.require'   => 'to 不能为空',
    ];
}
