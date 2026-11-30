<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /api/search/hot` 查询参数校验（阶段 5C「关键词日志与热搜」计划）。
 * 两个参数都可选，缺省值由 `SearchService::hotWords()` 自身的方法默认值
 * 提供。与 `SearchListValidate`/`SearchSuggestValidate` 不同，本端点不拒绝
 * 校验范围之外的未知查询键——热搜是简单只读端点，口径同后台分页列表
 * （如 `LiveCategoryListValidate`），不比照 `api-search` 那两个端点的严格
 * 校验。
 */
final class SearchHotValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'limit' => 'integer|between:1,50',
        'days'  => 'integer|between:1,365',
    ];

    /** @var array<string, string> */
    protected $message = [
        'limit.integer' => 'limit 必须是整数',
        'limit.between' => 'limit 必须在 1 到 50 之间',
        'days.integer'  => 'days 必须是整数',
        'days.between'  => 'days 必须在 1 到 365 之间',
    ];
}
