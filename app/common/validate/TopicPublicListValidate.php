<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /api/topics` 查询参数的形状/范围校验（阶段 4D「前台与计数」计划）。
 * 只做 think-validate 能表达的类型/范围校验；未知顶层键的拒绝交给
 * `app\common\service\TopicPublicService`。
 */
final class TopicPublicListValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'order'    => 'in:time,hits,hits_day,hits_week,hits_month,score',
        'level'    => 'integer|between:0,9',
        'page'     => 'integer|egt:1|elt:' . Pagination::PAGE_MAX,
        'per_page' => 'integer|between:1,100',
        // ：v10 `Topic::listCacheData()` 的 `wd`（`topic_name|topic_en|topic_sub` 包含匹配）。
        'wd' => 'max:100',
    ];

    /** @var array<string, string> */
    protected $message = [
        'order.in'         => 'order 取值不合法',
        'level.integer'    => 'level 必须是整数',
        'level.between'    => 'level 必须在 0 到 9 之间',
        'page.integer'     => 'page 必须是整数',
        'page.egt'         => 'page 不能小于 1',
        'page.elt'         => 'page 不能大于 ' . Pagination::PAGE_MAX,
        'per_page.integer' => 'per_page 必须是整数',
        'per_page.between' => 'per_page 必须在 1 到 100 之间',
        'wd.max'           => 'wd 不能超过 100 个字符',
    ];
}
