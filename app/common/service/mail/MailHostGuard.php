<?php

declare(strict_types=1);

namespace app\common\service\mail;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\http\BlockedUrlException;
use app\common\service\http\DnsResolverInterface;
use app\common\service\http\NetworkException;
use app\common\service\http\SsrfGuard;
use app\common\service\http\SystemDnsResolver;

/**
 * SMTP 主机的 SSRF 地址校验（阶段 10「通知体系」计划任务包 10B「邮件通道」，
 * v11 取舍 6：「SMTP 不经 SafeHttpClient（它是 HTTP 客户端），但 SMTP 主机
 * 必须过同一套 SSRF 地址校验……把 IP/CIDR 判定抽成可独立调用的部分」）。
 *
 * 本类只做"这个主机名/IP 允不允许连"的判定，复用 `app\common\service\http\
 * SsrfGuard`（`SafeHttpClient` 也用同一个类）——两处各写一份地址黑名单必然
 * 漂移，是 8A 审核明确提过的教训。字面量 IP 直接判定；域名先用可注入的
 * `DnsResolverInterface`（默认 `SystemDnsResolver`，与 `SafeHttpClient`
 * 默认解析器同一个类）解析，解析出的candidates 任意一个命中黑名单即拒绝
 * （不是挑一个公网的就放行，同 `SafeHttpClient::validate()` 口径）。
 *
 * 两处调用：`ConfigService::update('mail', …)` 保存配置时（防止站长把
 * SMTP 主机配成内网探测口）、`SmtpMailer`/`MailService` 真正发信前的复检
 * （防止配置保存之后域名解析结果发生变化的 DNS rebinding，纵深防御）。
 */
final class MailHostGuard
{
    public function __construct(private readonly DnsResolverInterface $resolver = new SystemDnsResolver())
    {
    }

    /**
     * @throws ApiException mail_host_blocked
     */
    public function assertAllowed(string $host): void
    {
        if ($host === '') {
            return;
        }

        $literalIp = filter_var($host, FILTER_VALIDATE_IP);

        if ($literalIp === false && SsrfGuard::isNonCanonicalIpLiteral($host)) {
            throw new ApiException(ErrorCode::MailHostBlocked);
        }

        $candidates = $literalIp !== false ? [$host] : $this->resolver->resolve($host);

        if ($candidates === []) {
            // DNS 解析失败：不是"确认安全"，但也不属于本类职责范围内的
            // SSRF 拦截——留给真正发信时的连接失败处理（`NetworkErrorKind
            // ::ConnectionFailed`），这里不重复判定，直接放行由上层决定。
            return;
        }

        foreach ($candidates as $ip) {
            if (SsrfGuard::isBlockedIp($ip)) {
                throw new ApiException(ErrorCode::MailHostBlocked);
            }
        }
    }

    /**
     * `MailService::deliver()` 真正投递前调用：语义同 `assertAllowed()`，
     * 但抛的异常类型换成队列 Job 已经在消费的网络错误分类体系——
     * `BlockedUrlException`（SSRF 命中，`app\common\job\Mail\SendJob` 按
     * 「立即 markFailed+delete」处理）、`NetworkException::connectionFailed()`
     * （DNS 解析失败，按可重试分类处理）——而不是面向 HTTP 请求的
     * `ApiException`：这里没有 HTTP 响应可返回，异常是给 Job 的
     * `catch` 分支消费的，不是给控制器的。
     *
     * 独立审核 10B P0-2 返工：原先返回 `void`，把解析出的 IP 丢在方法里，
     * 调用方（`MailService::deliver()`）只把**主机名**传给
     * `MailerInterface::send()`，`SmtpMailer` 对同一主机名做了第二次独立
     * DNS 解析——攻击者控制的权威 DNS 完全可以对校验查询答公网 IP、对紧
     * 随的连接查询答内网地址（DNS rebinding / TOCTOU），校验形同虚设。
     * 现在改为返回本方法实际校验过的那个 IP，调用方必须拿这个 IP 去连接
     * （`$host` 只用于 Host 头/SNI），做法照抄
     * `app\common\service\http\SafeHttpClient::validate()`——同样返回
     * `$candidates[0]`，同样"任意候选命中黑名单即拒绝，不是挑一个公网的
     * 就放行"。
     *
     * 空主机名（未配置）同 `assertAllowed()`：不算 SSRF 违规，直接放行——
     * 交由调用方后续真正建连接时按"连不上"处理（`testConnection()` 场景：
     * 站长还没填 SMTP host 就点"测试连接"，应该拿到 `connection_failed`，
     * 不该被判成 SSRF 拦截）。
     *
     * @return string 已通过校验、供调用方直接连接用的 IP（字面量 IP 时就是
     *                该 IP 本身；域名时是 DNS 解析候选里的第一个；空主机名
     *                时是空字符串，调用方据此得到的连接会自然失败）
     *
     * @throws BlockedUrlException
     * @throws NetworkException connection_failed
     */
    public function assertAllowedForSend(string $host): string
    {
        if ($host === '') {
            return '';
        }

        $literalIp = filter_var($host, FILTER_VALIDATE_IP);

        if ($literalIp === false && SsrfGuard::isNonCanonicalIpLiteral($host)) {
            throw new BlockedUrlException($host, (string) lang('http.noncanonical_ip'));
        }

        $candidates = $literalIp !== false ? [$host] : $this->resolver->resolve($host);

        if ($candidates === []) {
            throw NetworkException::connectionFailed($host, (string) lang('http.dns_failed'));
        }

        foreach ($candidates as $ip) {
            if (SsrfGuard::isBlockedIp($ip)) {
                throw new BlockedUrlException($host, (string) lang('http.private_ip', ['ip' => $ip]));
            }
        }

        return $candidates[0];
    }
}
