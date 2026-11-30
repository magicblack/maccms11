<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * 埋点会话 id 生成与格式校验（阶段 16「AI 与数据分析」计划任务包 16A，
 * 取舍 8：「session id 是随机值，不由 uid 派生」）。
 *
 * `generate()` 恒用 `random_bytes()`，不接受任何调用方传入的种子（如
 * user id）——这是取舍 8 的字面要求，同一会员两次调用得到的 session id
 * 之间没有任何可推导关系，`AnalyticsIngestService` 也从未把 uid 传给
 * 本类。格式固定 32 位小写十六进制（`bin2hex(random_bytes(16))`），
 * `isValid()` 供 `POST /api/pv`/`POST /api/events` 校验前台回传的
 * `session_id` 是否是本类曾经可能签发的格式（不做真实性验证——前台传入
 * 的 session_id 本身就是不可信输入，本类只保证"服务端生成的一定是这个
 * 格式"，格式校验只是防御性的形状检查，不是身份认证）。
 */
final class SessionIdGenerator
{
    private const PATTERN = '/^[0-9a-f]{32}$/D';

    public static function generate(): string
    {
        return bin2hex(random_bytes(16));
    }

    public static function isValid(string $sessionId): bool
    {
        return preg_match(self::PATTERN, $sessionId) === 1;
    }
}
