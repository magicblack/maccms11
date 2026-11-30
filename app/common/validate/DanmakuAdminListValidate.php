<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /admin/danmaku` 查询参数形状校验（阶段 9 任务包 9D「弹幕 + 聊天室」
 * 计划；`user_id` 为阶段 18R「列表筛选参数与批量操作」计划 #21 节新增）。
 * 全部筛选条件可选：缺省即不按该维度过滤。`report` 是布尔式筛选
 * （同 `CommentAdminListValidate`：`0`=只看未被举报、`1`=只看被举报过的）。
 * `keyword` 做 `LIKE` 模糊匹配，匹配列见 `DanmakuService::adminList()`。
 */
final class DanmakuAdminListValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'vod_id'   => 'integer|gt:0',
        'sid'      => 'integer|egt:0',
        'nid'      => 'integer|egt:0',
        'status'   => 'integer|in:0,1',
        'report'   => 'integer|in:0,1',
        'keyword'  => 'max:200',
        'user_id'  => 'integer|egt:0',
        'page'     => 'integer|egt:1',
        'per_page' => 'integer|between:1,100',
    ];

    /** @var array<string, string> */
    protected $message = [
        'vod_id.integer'   => 'vod_id 必须是整数',
        'vod_id.gt'        => 'vod_id 必须大于 0',
        'sid.integer'      => 'sid 必须是整数',
        'sid.egt'          => 'sid 不能小于 0',
        'nid.integer'      => 'nid 必须是整数',
        'nid.egt'          => 'nid 不能小于 0',
        'status.integer'   => 'status 必须是整数',
        'status.in'        => 'status 只能是 0 或 1',
        'report.integer'   => 'report 必须是整数',
        'report.in'        => 'report 只能是 0 或 1',
        'keyword.max'      => 'keyword 最多 200 字',
        'user_id.integer'  => 'user_id 必须是整数',
        'user_id.egt'      => 'user_id 不能小于 0',
        'page.integer'     => 'page 必须是整数',
        'page.egt'         => 'page 不能小于 1',
        'per_page.integer' => 'per_page 必须是整数',
        'per_page.between' => 'per_page 必须在 1 到 100 之间',
    ];
}
