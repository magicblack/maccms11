<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /admin/push-queues` 请求体形状校验（阶段 10「通知体系」计划
 * 任务包 10D）。长度上限对齐 `push_queue` 表列宽。
 */
final class PushQueueCreateValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'title' => 'require|max:255',
        'body'  => 'require|max:255',
        'url'   => 'max:512',
        'icon'  => 'max:255',
    ];

    /** @var array<string, string> */
    protected $message = [
        'title.require' => 'title 不能为空',
        'title.max'     => 'title 最多 255 字符',
        'body.require'  => 'body 不能为空',
        'body.max'      => 'body 最多 255 字符',
        'url.max'       => 'url 最多 512 字符',
        'icon.max'      => 'icon 最多 255 字符',
    ];
}
