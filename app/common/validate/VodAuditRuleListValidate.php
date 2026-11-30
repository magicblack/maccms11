<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /admin/vod-audit-rules` 查询参数：分页 + `status`（0/1）、
 * `type`（三种规则类型）、`wd`（≤100 字）。未知查询键由控制器拦截 422。
 */
final class VodAuditRuleListValidate extends Validate
{
    use ConcernsStrictIntegers;

    /** @var array<string, string> */
    protected $rule = [
        'page'     => 'integer|egt:1',
        'per_page' => 'integer|between:1,100',
        'status'   => 'strict_uint|in:0,1',
        'type'     => 'in:title_keyword,pic_empty,pic_invalid',
        'wd'       => 'max:100',
    ];

    /** @var array<string, string> */
    protected $message = [
        'page.integer'       => 'page 必须是整数',
        'page.egt'           => 'page 必须大于等于 1',
        'per_page.integer'   => 'per_page 必须是整数',
        'per_page.between'   => 'per_page 必须在 1 到 100 之间',
        'status.strict_uint' => 'status 只能是 0 或 1',
        'status.in'          => 'status 只能是 0 或 1',
        'type.in'            => 'type 取值不合法',
        'wd.max'             => 'wd 长度不能超过 100',
    ];
}
