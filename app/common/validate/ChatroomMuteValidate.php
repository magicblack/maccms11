<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /admin/chatroom/mute` 请求体形状校验（阶段 9 任务包 9D
 * 「弹幕 + 聊天室」计划）。`minutes` 缺省时 Service 层回落到
 * `config.chatroom.mute_default_minutes`。会员是否存在在 Service 判断。
 */
final class ChatroomMuteValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'user_id' => 'require|integer|gt:0',
        'minutes' => 'integer|between:1,43200',
    ];

    /** @var array<string, string> */
    protected $message = [
        'user_id.require' => 'user_id 不能为空',
        'user_id.integer' => 'user_id 必须是整数',
        'user_id.gt'      => 'user_id 必须大于 0',
        'minutes.integer' => 'minutes 必须是整数',
        'minutes.between' => 'minutes 必须在 1 到 43200 之间',
    ];
}
