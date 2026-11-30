<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /api/sse/stream` 查询参数的形状校验（阶段 9 任务包 9A）。只校验
 * `channels` 是非空字符串；拆分成频道列表后逐个校验格式/鉴权是
 * `app\common\service\sse\SseHub::authorizeChannels()` 的职责（与
 * `UserRecordListValidate` 的既定分工一致：Validate 只管形状，业务规则在
 * Service）。
 */
final class SseStreamValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'channels' => 'require|max:512',
    ];

    /** @var array<string, string> */
    protected $message = [
        'channels.require' => 'channels 不能为空',
        'channels.max'     => 'channels 长度超出限制',
    ];
}
