<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /admin/search-logs` 查询参数校验（阶段 5C「关键词日志与热搜」计划）。
 * `keyword` 精确匹配、`mid` 精确匹配，均可选；`mid` 允许 `0`（`module=all`
 * 的扩展值，见 `SearchService` 类注释）。
 */
final class SearchLogListValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'page'     => 'integer|egt:1',
        'per_page' => 'integer|between:1,100',
        'keyword'  => 'max:128',
        'mid'      => 'integer|egt:0',
    ];

    /** @var array<string, string> */
    protected $message = [
        'page.integer'     => 'page 必须是整数',
        'page.egt'         => 'page 不能小于 1',
        'per_page.integer' => 'per_page 必须是整数',
        'per_page.between' => 'per_page 必须在 1 到 100 之间',
        'keyword.max'      => 'keyword 长度不能超过 128',
        'mid.integer'      => 'mid 必须是整数',
        'mid.egt'          => 'mid 不能小于 0',
    ];
}
