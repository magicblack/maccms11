<?php

declare(strict_types=1);

namespace app\common\service\mail;

use app\common\service\http\NetworkException;

/**
 * `SmtpMailer` 建立底层 socket 连接这一步的可注入接口（阶段 10「通知体系」
 * 计划任务包 10B「邮件通道」，独立审核 P0-2 返工新增）。
 *
 * 拆出本接口有两个目的：
 * 1. **测试隔离的最后一道防线搬到这里**：生产实现 `NativeSmtpSocketFactory`
 *    自带"测试环境拒绝真实出站"的护栏（同旧版 `SmtpMailer::send()` 开头
 *    那道检查语义一致，只是挪了位置）——默认构造 `SmtpMailer` 时用的就是
 *    这个工厂，所以"测试代码忘了注入假实现"时依旧会在真正连接之前被拒绝
 *    （`tests/Unit/Mail/SmtpMailerEnvironmentGuardTest.php` 断言的正是这
 *    条）。只有测试显式换成别的 `SmtpSocketFactoryInterface` 实现（如
 *    `tests/Unit/Mail/SmtpMailerConnectPinningTest.php` 用的那个），才可能
 *    绕开它——这跟"测试永远可以注入假 `MailerInterface`"是同一个道理，只
 *    是这次要验证的是 `MailerInterface` 内部（`SmtpMailer`）自己的连接钉
 *    IP 逻辑，不能再靠外层 `MailerInterface` 的假实现覆盖。
 * 2. **让"连接目标就是已校验过的 IP，不是重新对主机名做 DNS"这条 P0-2
 *    修复本身可以被断言**——用一个只记录参数、不真的发起网络连接（改用
 *    `stream_socket_pair()` 全内存双工管道模拟）的假实现，验证
 *    `SmtpMailer` 传给本接口的连接目标确实是 `connectIp` 而不是 `sniHost`。
 */
interface SmtpSocketFactoryInterface
{
    /**
     * @param string $scheme    'tcp' 或 'ssl'（隐式 TLS，连接时即握手；
     *                          STARTTLS 场景在这里始终是 'tcp'，握手动作
     *                          由 `SmtpMailer` 在协议对话中途另外触发）
     * @param string $connectIp 真正要连接的 IP（`MailHostGuard::
     *                          assertAllowedForSend()` 已校验过），不是
     *                          主机名——调用方必须把连接钉死在这个 IP 上，
     *                          不得再对 $sniHost 做一次独立 DNS 解析
     * @param string $sniHost   原始主机名，只用于 TLS 证书校验（SNI/
     *                          peer_name），不用于建立连接
     *
     * @return resource 已建立的连接（$scheme='ssl' 时已完成握手）
     *
     * @throws NetworkException connection_failed（含测试环境护栏，见类文档）
     */
    public function connect(string $scheme, string $connectIp, int $port, string $sniHost): mixed;
}
