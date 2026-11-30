<?php

declare(strict_types=1);

namespace app\common\service\http;

/**
 * 生产默认 DNS 解析器：用 PHP 内置 `dns_get_record()` 同时查 A/AAAA 记录，
 * 合并去重返回。失败（域名不存在、解析器超时等）不抛异常，返回空数组——
 * SafeHttpClient 据此判定为连接失败。
 *
 * 先看本机 hosts 文件：`dns_get_record()` 直接问 DNS 服务器，**不读**
 * `/etc/hosts`，而 libc（以及运维手写的 hosts 映射）都以 hosts 为准；
 * 出站传输层又按本类返回的 IP 钉死连接，两边不一致就会出现「curl 能连、
 * 应用连不上」。本地代理用 fake-IP DNS（如 Clash 的 198.18.0.0/15）时，
 * hosts 里写真实 IP 也是绕开 fake-IP 的常规做法。
 */
final class SystemDnsResolver implements DnsResolverInterface
{
    public function __construct(private readonly string $hostsFile = '/etc/hosts')
    {
    }

    public function resolve(string $host): array
    {
        $local = $this->fromHostsFile($host);
        if ($local !== []) {
            return $local;
        }

        $ips = [];

        foreach ((@dns_get_record($host, DNS_A)) ?: [] as $record) {
            if (isset($record['ip'])) {
                $ips[] = $record['ip'];
            }
        }

        foreach ((@dns_get_record($host, DNS_AAAA)) ?: [] as $record) {
            if (isset($record['ipv6'])) {
                $ips[] = $record['ipv6'];
            }
        }

        return array_values(array_unique($ips));
    }

    /**
     * `/etc/hosts` 的格式：`IP 主机名 [别名…]`，`#` 之后是注释。
     *
     * @return list<string>
     */
    private function fromHostsFile(string $host): array
    {
        $contents = @file_get_contents($this->hostsFile);
        if ($contents === false || $contents === '') {
            return [];
        }

        $needle = strtolower($host);
        $ips    = [];
        foreach (preg_split('/\R/', $contents) ?: [] as $line) {
            $line = trim((string) preg_replace('/#.*$/', '', $line));
            if ($line === '') {
                continue;
            }
            $parts = preg_split('/\s+/', $line) ?: [];
            $ip    = array_shift($parts);
            if ($ip === null || filter_var($ip, FILTER_VALIDATE_IP) === false) {
                continue;
            }
            foreach ($parts as $name) {
                if (strtolower($name) === $needle) {
                    $ips[] = $ip;
                    break;
                }
            }
        }

        return array_values(array_unique($ips));
    }
}
