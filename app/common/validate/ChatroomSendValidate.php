<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /api/chatroom/messages` 请求体形状校验（阶段 9 任务包 9D
 * 「弹幕 + 聊天室」计划）。影片是否存在、是否要求登录、是否被禁言、游客
 * 昵称是否必填均在 `app\common\service\social\ChatroomService` 判断，这里
 * 只做形状校验。`content` 长度上限用 `chat_message.content` 列宽度 500。
 */
final class ChatroomSendValidate extends Validate
{
    /** @var array<string, mixed> */
    protected $rule = [
        'vod_id'  => 'require|integer|gt:0',
        'content' => 'require|max:500',
        'name'    => 'max:30',
    ];

    /** @var array<string, string> */
    protected $message = [
        'vod_id.require'  => 'vod_id 不能为空',
        'vod_id.integer'  => 'vod_id 必须是整数',
        'vod_id.gt'       => 'vod_id 必须大于 0',
        'content.require' => 'content 不能为空',
        'content.max'     => 'content 最多 500 字',
        'name.max'        => 'name 最多 30 字',
    ];
}
