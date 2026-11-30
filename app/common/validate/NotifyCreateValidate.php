<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /admin/notifications` 请求体形状校验（阶段 10「通知体系」计划
 * 任务包 10A）。`user_id=0` 即广播，`>0` 即定向到该会员——目标会员是否
 * 存在、`type` 是否已在 `NotifyTypeRegistry` 登记，均在
 * `app\common\service\notify\NotifyService` 判断（跨表引用/注册表校验放
 * Service，不放静态 Validate，同 `CommentCreateValidate` 既定分工）。
 * `title`/`link` 长度上限对齐 `notify` 表列宽（`varchar(255)`），`content`
 * 虽是 `text` 列，仍收紧到 2000 字防止滥用（同 `PmSendRequest.content`
 * 既有口径，9E 独立审核 P2-3 教训：这里的上限必须与 openapi 契约声明的
 * `maxLength` 一致，不能只改一边）。
 */
final class NotifyCreateValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'user_id'   => 'require|integer|egt:0',
        'type'      => 'require|max:20',
        'title'     => 'require|max:255',
        'content'   => 'require|max:2000',
        'link'      => 'max:255',
        'also_push' => 'boolean',
    ];

    /** @var array<string, string> */
    protected $message = [
        'user_id.require'   => 'user_id 不能为空',
        'user_id.integer'   => 'user_id 必须是整数',
        'user_id.egt'       => 'user_id 不能小于 0',
        'type.require'      => 'type 不能为空',
        'type.max'          => 'type 长度不能超过 20',
        'title.require'     => 'title 不能为空',
        'title.max'         => 'title 最多 255 字',
        'content.require'   => 'content 不能为空',
        'content.max'       => 'content 最多 2000 字',
        'link.max'          => 'link 最多 255 字',
        'also_push.boolean' => 'also_push 必须是布尔值',
    ];
}
