<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /api/feed/me`、`GET /api/feed/following` 查询参数形状校验（阶段 9
 * 任务包 9E「关注 + 私信 + 动态流」计划）。游标分页——`cursor` 是上一页
 * 最后一条 `dynamic.id`，不是 `offset`；缺省即从最新一条开始。
 */
final class FeedListValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'cursor' => 'integer|gt:0',
        'limit'  => 'integer|between:1,100',
    ];

    /** @var array<string, string> */
    protected $message = [
        'cursor.integer' => 'cursor 必须是整数',
        'cursor.gt'      => 'cursor 必须大于 0',
        'limit.integer'  => 'limit 必须是整数',
        'limit.between'  => 'limit 必须在 1 到 100 之间',
    ];
}
