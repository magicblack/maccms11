<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `DELETE /api/push/subscribe` 请求体形状校验（阶段 10「通知体系」计划
 * 任务包 10D）：只需要 `endpoint` 定位要删除的那一行，`(user_id, endpoint)`
 * 唯一确定，不需要 `p256dh`/`auth`。
 */
final class PushUnsubscribeValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'endpoint' => 'require|url|max:512',
    ];

    /** @var array<string, string> */
    protected $message = [
        'endpoint.require' => 'endpoint 不能为空',
        'endpoint.url'     => 'endpoint 必须是合法 URL',
        'endpoint.max'     => 'endpoint 最多 512 字符',
    ];
}
