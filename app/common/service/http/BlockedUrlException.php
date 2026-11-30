<?php

declare(strict_types=1);

namespace app\common\service\http;

use RuntimeException;

/**
 * SafeHttpClient 出站安全拦截（阶段 8「采集与数据交换」计划 8A，v11 取舍 4）：
 * 协议不在 http/https 白名单、目标 IP（含 DNS 解析结果、重定向目标）落在
 * 私网/回环/链路本地/保留地址范围内时抛出。
 */
final class BlockedUrlException extends RuntimeException
{
    public function __construct(string $url, string $reason)
    {
        parent::__construct((string) lang('http.blocked', ['reason' => $reason, 'url' => CredentialMask::mask($url)]));
    }
}
