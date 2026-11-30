<?php

declare(strict_types=1);

namespace app\common\service\mail;

/**
 * 一次发信所需的 SMTP 连接参数（阶段 10「通知体系」计划任务包 10B）。
 * 每次调用 `MailerInterface::send()` 都带上完整参数、不缓存在长生命周期
 * 单例的属性上——保持无状态（规范第一条铁律），也避免 classic 模式下
 * 配置改了但已解析的服务实例还在用旧凭据发信。
 */
final class MailerConfig
{
    public function __construct(
        public readonly string $host,
        /**
         * 独立审核 10B P0-2 返工：`MailHostGuard::assertAllowedForSend()`
         * 已经校验过的连接用 IP——驱动实现必须把真正的 socket 连接钉死在
         * 这个 IP 上，`$host` 只用于协议层的 Host 头/TLS SNI，不能再对
         * `$host` 做第二次独立 DNS 解析（会重新打开 DNS rebinding /
         * TOCTOU 缺口，见 `MailHostGuard::assertAllowedForSend()` 文档）。
         * 空字符串代表调用方未配置主机（`host` 本身也是空串，不会真的去
         * 连接）。
         */
        public readonly string $connectIp,
        public readonly int $port,
        /** '' | 'ssl' | 'tls' */
        public readonly string $encryption,
        public readonly string $username,
        public readonly string $password,
        public readonly string $fromAddress,
        public readonly string $fromName,
    ) {
    }
}
