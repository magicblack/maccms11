<?php

declare(strict_types=1);

namespace app\common\service\ai;

use RuntimeException;

/**
 * AI 服务商返回了"能拿到 HTTP 响应但内容不可用"的结果（阶段 16「AI 与
 * 数据分析」计划任务包 16C）：响应体不是合法 JSON，或 JSON 合法但缺少
 * 期望的字段（`choices[0].message.content`）。同
 * `app\common\service\seo\SeoPushResponseInvalidException` 的既定思路——
 * 与 `NetworkException`（网络层：根本没拿到可用响应）是两个维度，本类
 * 覆盖"请求确实成功往返了，但响应内容本身说明这次调用没有意义"的场景，
 * `app\common\job\Ai\TaskJob` 按不可重试处理（立即标记失败），因为格式
 * 错误的响应通常是接口约定/凭据问题，无脑重试不会自愈。
 */
final class AiResponseInvalidException extends RuntimeException
{
}
