<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /api/topics/{id}` 查询参数的形状/范围校验（阶段 4D「前台与计数」
 * 计划任务 4D-2）：`page`/`limit` 控制专题「关联内容合并」结果的分页，
 * `limit` 上限 50（计划正文字面），与 5 个模块统一列表分页的 `per_page`
 * 字段名故意不同。
 */
final class TopicDetailValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'page'  => 'integer|egt:1|elt:' . Pagination::PAGE_MAX,
        'limit' => 'integer|between:1,50',
    ];

    /** @var array<string, string> */
    protected $message = [
        'page.integer'  => 'page 必须是整数',
        'page.egt'      => 'page 不能小于 1',
        'page.elt'      => 'page 不能大于 ' . Pagination::PAGE_MAX,
        'limit.integer' => 'limit 必须是整数',
        'limit.between' => 'limit 必须在 1 到 50 之间',
    ];
}
