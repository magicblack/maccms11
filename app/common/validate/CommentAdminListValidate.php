<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /admin/comments` 查询参数形状校验（阶段 9 任务包 9B「评论」计划；
 * `keyword`/`user_id` 为阶段 18R「列表筛选参数与批量操作」计划 #21 节
 * 新增）。全部筛选条件可选：`mid`/`rid`/`status`/`report`/`user_id`
 * 缺省即不按该维度过滤。`report` 是布尔式筛选（`0`=只看未被举报、`1`=
 * 只看被举报过的，即 `report>0`），不是按具体举报次数筛选。`keyword`
 * 对 `content`/`name` 做 `LIKE` 模糊匹配（转义见
 * `CommentService::escapeLike()`），写法照抄 `GbookAdminListValidate`
 * （评论此前完全没有文本搜索）。
 */
final class CommentAdminListValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'mid'      => 'integer|in:1,2,3,8,9,11,12',
        'rid'      => 'integer|gt:0',
        'status'   => 'integer|in:0,1',
        'report'   => 'integer|in:0,1',
        'keyword'  => 'max:100',
        'user_id'  => 'integer|egt:0',
        'page'     => 'integer|egt:1',
        'per_page' => 'integer|between:1,100',
    ];

    /** @var array<string, string> */
    protected $message = [
        'mid.integer'      => 'mid 必须是整数',
        'mid.in'           => 'mid 取值不合法',
        'rid.integer'      => 'rid 必须是整数',
        'rid.gt'           => 'rid 必须大于 0',
        'status.integer'   => 'status 必须是整数',
        'status.in'        => 'status 只能是 0 或 1',
        'report.integer'   => 'report 必须是整数',
        'report.in'        => 'report 只能是 0 或 1',
        'keyword.max'      => 'keyword 最多 100 字',
        'user_id.integer'  => 'user_id 必须是整数',
        'user_id.egt'      => 'user_id 不能小于 0',
        'page.integer'     => 'page 必须是整数',
        'page.egt'         => 'page 不能小于 1',
        'per_page.integer' => 'per_page 必须是整数',
        'per_page.between' => 'per_page 必须在 1 到 100 之间',
    ];
}
