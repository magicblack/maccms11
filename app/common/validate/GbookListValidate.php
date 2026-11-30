<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /api/gbook` 查询参数形状校验（阶段 9 任务包 9C「留言板 + 分享」
 * 计划）。`rid`（留言板分区）可选，缺省即默认分区 0——不像 `comment` 的
 * `mid`+`rid` 是恒必填的"某个内容下的评论"，留言板本身就可以是单一全站
 * 留言板，只有站长真的划分多个分区时才需要显式传 `rid`。
 */
final class GbookListValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'rid'      => 'integer|egt:0',
        'page'     => 'integer|egt:1|elt:' . Pagination::PAGE_MAX,
        'per_page' => 'integer|between:1,100',
    ];

    /** @var array<string, string> */
    protected $message = [
        'rid.integer'      => 'rid 必须是整数',
        'rid.egt'          => 'rid 不能小于 0',
        'page.integer'     => 'page 必须是整数',
        'page.egt'         => 'page 不能小于 1',
        'page.elt'         => 'page 不能大于 ' . Pagination::PAGE_MAX,
        'per_page.integer' => 'per_page 必须是整数',
        'per_page.between' => 'per_page 必须在 1 到 100 之间',
    ];
}
