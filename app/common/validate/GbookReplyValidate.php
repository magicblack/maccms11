<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /admin/gbook/{id}/reply` 请求体形状校验（阶段 9 任务包 9C
 * 「留言板 + 分享」计划）。`reply` 上限对齐 `gbook.reply` 列宽度 1000。
 */
final class GbookReplyValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'reply' => 'require|max:1000',
    ];

    /** @var array<string, string> */
    protected $message = [
        'reply.require' => 'reply 不能为空',
        'reply.max'     => 'reply 最多 1000 字',
    ];
}
