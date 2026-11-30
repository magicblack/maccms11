<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /api/chatroom/messages` 兜底拉取端点查询参数形状校验（阶段 9 任务包
 * 9D「弹幕 + 聊天室」计划，v11 取舍第 1 条：SSE 断线或客户端不支持时的
 * 降级路径）。`after_id` 缺省视为 0（拉取该房间全部历史，受 `limit` 上限
 * 约束）。`limit` 上限由 `config.chatroom.history_limit_max` 在 Service
 * 层截断。
 */
final class ChatroomPullValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'vod_id'   => 'require|integer|gt:0',
        'after_id' => 'integer|egt:0',
        'limit'    => 'integer|gt:0',
    ];

    /** @var array<string, string> */
    protected $message = [
        'vod_id.require'   => 'vod_id 不能为空',
        'vod_id.integer'   => 'vod_id 必须是整数',
        'vod_id.gt'        => 'vod_id 必须大于 0',
        'after_id.integer' => 'after_id 必须是整数',
        'after_id.egt'     => 'after_id 不能小于 0',
        'limit.integer'    => 'limit 必须是整数',
        'limit.gt'         => 'limit 必须大于 0',
    ];
}
