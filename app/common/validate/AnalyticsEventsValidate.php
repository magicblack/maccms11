<?php

declare(strict_types=1);

namespace app\common\validate;

use app\common\util\SessionIdGenerator;
use think\Validate;

/**
 * `POST /api/events` 请求体形状校验（阶段 16「AI 与数据分析」计划任务包
 * 16A）。只校验最外层形状（`session_id` 格式、`events` 是非空数组）；
 * `events` 数组内部每一项的形状（`name` 是否是字符串、`properties` 是否
 * 是对象）、事件名/属性键白名单、单批条数与字节数上限，均由
 * `AnalyticsIngestService` 校验——原因见 `AnalyticsPvValidate` 类文档同一
 * 分工说明，另外 think-validate 内置规则不支持对数组元素逐项做
 * "键必须是白名单子集"这类校验，写在 Service 里更直接可读。
 *
 * `session_id` 格式判定同 `AnalyticsPvValidate`，收敛到
 * `SessionIdGenerator::isValid()`，不重复写字面量正则。
 */
final class AnalyticsEventsValidate extends Validate
{
    /** @var array<string, mixed> */
    protected $rule = [
        'session_id' => 'sessionIdFormat',
        'events'     => 'require|array',
    ];

    /** @var array<string, string> */
    protected $message = [
        'session_id.sessionIdFormat' => 'session_id 格式不合法',
        'events.require'             => 'events 不能为空',
        'events.array'               => 'events 必须是数组',
    ];

    protected function sessionIdFormat(mixed $value): bool
    {
        return is_string($value) && SessionIdGenerator::isValid($value);
    }
}
