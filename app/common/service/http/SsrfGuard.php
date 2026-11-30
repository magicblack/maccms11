<?php

declare(strict_types=1);

namespace app\common\service\http;

/**
 * 出站目标地址的 SSRF 判定（私网/回环/链路本地/保留地址范围），从
 * `SafeHttpClient` 抽出的可独立调用部分（阶段 10「通知体系」计划任务包
 * 10B「邮件通道」，v11 取舍 6：「SMTP 主机必须过同一套 SSRF 地址校验……
 * 把 IP/CIDR 判定抽成可独立调用的部分」）。
 *
 * `SafeHttpClient`（阶段 8A）与本类共用同一份 CIDR 表与判定算法——两处
 * 各写一份必然漂移（IPv4-mapped/NAT64 内嵌地址、RFC 6598/2544 这类容易
 * 漏掉的地址段，8A 审核已经踩过一次坑，见下方常量注释），本次把纯粹的
 * "这个 IP 是否落在黑名单地址空间内"判定抽到这里，`SafeHttpClient::validate()`
 * 与邮件通道的 `MailHostGuard` 都只调用本类，不再各自维护地址表。
 *
 * 本类只做"给一个已经拿到手的 IP/主机字符串，判它是否被拦截"，不做协议
 * 白名单（http/https）、重定向复检这类 HTTP 特有的逻辑——那些仍然留在
 * `SafeHttpClient` 里，不属于"地址判定"的范畴。
 */
final class SsrfGuard
{
    /**
     * IPv4 私网/回环/链路本地/共享地址空间/基准测试网段/组播/保留段，显式
     * CIDR 表（2026-09-14 协调者补充要求：不单靠 `filter_var()` 的
     * `FILTER_FLAG_NO_PRIV_RANGE`/`FILTER_FLAG_NO_RES_RANGE`——这两个标志
     * 组合不覆盖 RFC 6598 共享地址空间 100.64.0.0/10、RFC 2544 网络基准
     * 测试段 198.18.0.0/15、组播 224.0.0.0/4，也不覆盖 IPv4-mapped/NAT64
     * IPv6 里内嵌的 IPv4）。每项 `[网络地址, 前缀长度]`，用 `cidrMatches()`
     * 按位比对，不依赖平台相关的标志位语义。
     *
     * @var list<array{0:string,1:int}>
     */
    private const BLOCKED_IPV4_CIDRS = [
        ['0.0.0.0', 8],       // "this" network（RFC 791）
        ['10.0.0.0', 8],      // RFC 1918 私网
        ['100.64.0.0', 10],   // RFC 6598 CGNAT 共享地址空间
        ['127.0.0.0', 8],     // 回环
        ['169.254.0.0', 16],  // 链路本地
        ['172.16.0.0', 12],   // RFC 1918 私网
        ['192.168.0.0', 16],  // RFC 1918 私网
        ['198.18.0.0', 15],   // RFC 2544 网络基准测试
        ['224.0.0.0', 4],     // 组播
        ['240.0.0.0', 4],     // 保留（含 255.255.255.255 广播）
    ];

    /**
     * IPv6 回环/未指定/链路本地/唯一本地地址(ULA)/组播，同样是显式 CIDR 表。
     * IPv4-mapped（::ffff:0:0/96）与 NAT64（64:ff9b::/96）不在这张表里——
     * 那两段外壳是 IPv6、内容是内嵌的 IPv4，判定逻辑在 `isBlockedIp()` 里
     * 单独按内嵌 IPv4 走 `BLOCKED_IPV4_CIDRS`，不能只看外层前缀。
     *
     * @var list<array{0:string,1:int}>
     */
    private const BLOCKED_IPV6_CIDRS = [
        ['::1', 128],   // 回环
        ['::', 128],    // 未指定地址
        ['fe80::', 10], // 链路本地
        ['fc00::', 7],  // RFC 4193 唯一本地地址（ULA）
        ['ff00::', 8],  // 组播
    ];

    /** IPv4-mapped IPv6：::ffff:0:0/96，内嵌 IPv4 是最后 4 字节。 */
    private const IPV4_MAPPED_PREFIX     = '::ffff:0:0';
    private const IPV4_MAPPED_PREFIX_LEN = 96;

    /** NAT64 Well-Known Prefix：64:ff9b::/96，内嵌 IPv4 同样是最后 4 字节。 */
    private const NAT64_PREFIX     = '64:ff9b::';
    private const NAT64_PREFIX_LEN = 96;

    private function __construct()
    {
    }

    /**
     * 识别 `filter_var(FILTER_VALIDATE_IP)` 判不合法、但仍可能被部分解析器/
     * 客户端库当成 IPv4 字面量处理的三类非规范写法（8A 审核遗留 P2，详见
     * `SafeHttpClient` 原实现的同名方法注释）：纯十进制整数、含 `0x`/`0X`
     * 十六进制段或前导 `0` 的八进制段、点分但少于 4 段的十进制写法。
     */
    public static function isNonCanonicalIpLiteral(string $host): bool
    {
        if (preg_match('/^[0-9]+$/', $host) === 1) {
            return true;
        }

        if (!str_contains($host, '.')) {
            return preg_match('/^0[xX][0-9a-fA-F]+$/', $host) === 1
                || preg_match('/^0[0-9]+$/', $host)           === 1;
        }

        $segments = explode('.', $host);
        if (count($segments) > 4 || in_array('', $segments, true)) {
            return false;
        }

        $hasNonDecimalSegment = false;

        foreach ($segments as $segment) {
            if (preg_match('/^0[xX][0-9a-fA-F]+$/', $segment) === 1) {
                $hasNonDecimalSegment = true;

                continue;
            }
            if (preg_match('/^0[0-9]+$/', $segment) === 1) {
                $hasNonDecimalSegment = true;

                continue;
            }
            if (preg_match('/^[0-9]+$/', $segment) === 1) {
                continue;
            }

            return false;
        }

        return $hasNonDecimalSegment || count($segments) < 4;
    }

    /**
     * 该 IP（`inet_pton()` 能解析的字符串形式）是否落在黑名单地址空间内。
     * `inet_pton()` 失败（不是合法 IP）也判定为拦截——调用方应当只对已经
     * 确认是字面量 IP 或 DNS 解析结果调用本方法。
     */
    public static function isBlockedIp(string $ip): bool
    {
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return true;
        }

        if (strlen($packed) === 4) {
            return self::isBlockedIpv4($packed);
        }

        // IPv4-mapped IPv6（::ffff:a.b.c.d）与 NAT64（64:ff9b::a.b.c.d）都是
        // "外壳是 IPv6、内容是内嵌 IPv4"的编码——必须按内嵌的 IPv4 地址判定，
        // 只看外层 IPv6 前缀会放过 ::ffff:10.0.0.1 这类地址。
        $mappedPrefix = (string) inet_pton(self::IPV4_MAPPED_PREFIX);
        if (self::cidrMatches($packed, $mappedPrefix, self::IPV4_MAPPED_PREFIX_LEN)) {
            return self::isBlockedIpv4(substr($packed, 12, 4));
        }

        $nat64Prefix = (string) inet_pton(self::NAT64_PREFIX);
        if (self::cidrMatches($packed, $nat64Prefix, self::NAT64_PREFIX_LEN)) {
            return self::isBlockedIpv4(substr($packed, 12, 4));
        }

        foreach (self::BLOCKED_IPV6_CIDRS as [$network, $prefixLen]) {
            if (self::cidrMatches($packed, (string) inet_pton($network), $prefixLen)) {
                return true;
            }
        }

        return false;
    }

    private static function isBlockedIpv4(string $packed): bool
    {
        foreach (self::BLOCKED_IPV4_CIDRS as [$network, $prefixLen]) {
            if (self::cidrMatches($packed, (string) inet_pton($network), $prefixLen)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 按位比对 `$packedIp` 是否落在 `$packedNetwork/$prefixLen` 这个 CIDR
     * 网段内。两端都必须是同族（IPv4 4 字节或 IPv6 16 字节）的
     * `inet_pton()` 结果，长度不一致（如拿 IPv4 地址去比 IPv6 网段）直接
     * 判不匹配，不做隐式转换。
     */
    private static function cidrMatches(string $packedIp, string $packedNetwork, int $prefixLen): bool
    {
        if (strlen($packedIp) !== strlen($packedNetwork)) {
            return false;
        }

        $fullBytes     = intdiv($prefixLen, 8);
        $remainingBits = $prefixLen % 8;

        if ($fullBytes > 0 && substr($packedIp, 0, $fullBytes) !== substr($packedNetwork, 0, $fullBytes)) {
            return false;
        }

        if ($remainingBits === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remainingBits)) & 0xFF;

        return (ord($packedIp[$fullBytes]) & $mask) === (ord($packedNetwork[$fullBytes]) & $mask);
    }
}
