<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /admin/links/check-back-link` 的入参校验。
 * 长度上限同 `link.url` 列（255）；协议与目标地址的安全校验由 `SafeHttpClient` 负责，不在这里重复。
 */
final class LinkCheckBackLinkValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'url' => 'require|string|max:255',
    ];

    /** @var array<string, string> */
    protected $message = [
        'url.require' => 'url 不能为空',
        'url.string'  => 'url 必须是字符串',
        'url.max'     => 'url 最长 255 个字符',
    ];
}
