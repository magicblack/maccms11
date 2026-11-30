<?php

declare(strict_types=1);

namespace app\common\service\seo;

use RuntimeException;

/**
 * 目标端点返回了"能拿到响应但内容不可用"的结果（阶段 13「系统设置与
 * 外部整合」计划任务包 13E，v11 取舍 9）：响应体不是合法 JSON，或 JSON
 * 合法但表达了业务失败（如百度实时推送接口返回的 `error`/`success=0`，
 * 这类失败即使 HTTP 状态码是 200 也不代表推送成功）。
 *
 * 与 `NetworkException`（网络层：根本没拿到可用响应）是两个维度——本类
 * 覆盖"请求确实成功往返了，但响应内容本身说明这次推送没有意义或不该
 * 重试"的场景，`app\common\job\Seo\PushJob` 按不可重试处理（立即
 * `markFailed()`+`delete()`），因为业务失败通常是凭据/参数错误，无脑
 * 重试不会自愈。
 */
final class SeoPushResponseInvalidException extends RuntimeException
{
    /** 响应体不是合法 JSON。 */
    public const REASON_INVALID_RESPONSE = 'invalid_response';

    /** 目标端点明确拒绝（响应里带 `error`），消息是端点给的原因原文。 */
    public const REASON_REJECTED = 'rejected';

    /** 响应合法但没有表示成功（百度 `success=0`）。 */
    public const REASON_NOT_ACCEPTED = 'not_accepted';

    /**
     * @param self::REASON_* $reason 落进 `seo_push_task.error_code` 的原因码
     */
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
