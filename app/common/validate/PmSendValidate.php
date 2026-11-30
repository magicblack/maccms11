<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /api/pm/messages` 请求体形状校验（阶段 9 任务包 9E）。目标用户是否
 * 存在、是否拉黑/关闭陌生人私信均在 `app\common\service\social\PmService`
 * 判断（同 `CommentCreateValidate` 既定分工）。`content` 上限 500 字与
 * `user_pm.content` 列宽（`varchar(500)`）一致。
 */
final class PmSendValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'to_uid'  => 'require|integer|gt:0',
        'content' => 'require|max:500',
    ];

    /** @var array<string, string> */
    protected $message = [
        'to_uid.require'  => 'to_uid 不能为空',
        'to_uid.integer'  => 'to_uid 必须是整数',
        'to_uid.gt'       => 'to_uid 必须大于 0',
        'content.require' => 'content 不能为空',
        'content.max'     => 'content 最多 500 字',
    ];
}
