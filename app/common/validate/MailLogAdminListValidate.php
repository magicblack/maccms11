<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /admin/mail-logs` 查询参数形状校验（阶段 10「通知体系」计划任务包
 * 10B「邮件通道」）。`from`/`to` 的"必须成对出现且区间不超过 90 天"这类
 * 跨字段规则放在 `app\common\service\mail\MailService::adminListLogs()`
 * （同 `ConfigService::assertCommentConsistent()` 先例：跨字段校验放
 * Service，不放静态 Validate）。
 */
final class MailLogAdminListValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'target'   => 'max:120',
        'scene'    => 'max:20',
        'type'     => 'integer|in:0,1',
        'status'   => 'integer|in:0,1',
        'from'     => 'date',
        'to'       => 'date',
        'page'     => 'integer|egt:1',
        'per_page' => 'integer|between:1,100',
    ];

    /** @var array<string, string> */
    protected $message = [
        'target.max'       => 'target 长度不能超过 120',
        'scene.max'        => 'scene 长度不能超过 20',
        'type.integer'     => 'type 必须是整数',
        'type.in'          => 'type 取值只能是 0 或 1',
        'status.integer'   => 'status 必须是整数',
        'status.in'        => 'status 取值只能是 0 或 1',
        'from.date'        => 'from 必须是合法日期',
        'to.date'          => 'to 必须是合法日期',
        'page.integer'     => 'page 必须是整数',
        'page.egt'         => 'page 不能小于 1',
        'per_page.integer' => 'per_page 必须是整数',
        'per_page.between' => 'per_page 必须在 1 到 100 之间',
    ];
}
