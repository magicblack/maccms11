<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /api/push/subscribe` 请求体形状校验（阶段 10「通知体系」计划
 * 任务包 10D）。字段对应浏览器 `PushSubscription.toJSON()` 的形状：
 * `endpoint` 是推送服务地址，`keys.p256dh`/`keys.auth` 是订阅公钥/认证
 * 密钥（均为 base64url）。长度上限对齐 `push_subscription` 表列宽。
 */
final class PushSubscribeValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'endpoint' => 'require|url|max:512',
        'p256dh'   => 'require|max:255',
        'auth'     => 'require|max:255',
    ];

    /** @var array<string, string> */
    protected $message = [
        'endpoint.require' => 'endpoint 不能为空',
        'endpoint.url'     => 'endpoint 必须是合法 URL',
        'endpoint.max'     => 'endpoint 最多 512 字符',
        'p256dh.require'   => 'p256dh 不能为空',
        'p256dh.max'       => 'p256dh 最多 255 字符',
        'auth.require'     => 'auth 不能为空',
        'auth.max'         => 'auth 最多 255 字符',
    ];
}
