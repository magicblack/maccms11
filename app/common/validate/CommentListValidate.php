<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /api/comments` 查询参数形状校验（阶段 9 任务包 9B「评论」计划）。
 * `mid`/`rid` 均必填——评论列表恒按"某个模块下的某个内容"拉取，不支持
 * 跨内容的全站评论流。`mid` 取值照 `comment.mid` 列注释（迁移
 * `20260910000011`）：1=vod 2=art 3=topic 8=actor 9=role 11=website
 * 12=manga。
 */
final class CommentListValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'mid'      => 'require|integer|in:1,2,3,8,9,11,12',
        'rid'      => 'require|integer|gt:0',
        'page'     => 'integer|egt:1|elt:' . Pagination::PAGE_MAX,
        'per_page' => 'integer|between:1,100',
    ];

    /** @var array<string, string> */
    protected $message = [
        'mid.require'      => 'mid 不能为空',
        'mid.integer'      => 'mid 必须是整数',
        'mid.in'           => 'mid 取值不合法',
        'rid.require'      => 'rid 不能为空',
        'rid.integer'      => 'rid 必须是整数',
        'rid.gt'           => 'rid 必须大于 0',
        'page.integer'     => 'page 必须是整数',
        'page.egt'         => 'page 不能小于 1',
        'page.elt'         => 'page 不能大于 ' . Pagination::PAGE_MAX,
        'per_page.integer' => 'per_page 必须是整数',
        'per_page.between' => 'per_page 必须在 1 到 100 之间',
    ];
}
