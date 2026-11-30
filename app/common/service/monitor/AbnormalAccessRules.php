<?php

declare(strict_types=1);

namespace app\common\service\monitor;

/**
 * 异常访问的判定规则，逐字照 v10：扫描路径与坏 UA 特征（`application/common/behavior/MonitorRequest.php:203-251`）、
 * 可疑门槛、风险分与等级（`application/common/util/AbnormalAccessDetector.php:126-171`）。纯函数，无 I/O。
 */
final class AbnormalAccessRules
{
    /** v10 `MonitorRequest::isScanPath()` 的 23 个子串。 */
    private const SCAN_NEEDLES = [
        '.env', '.git/', '.svn', '.ds_store',
        'wp-login', 'wp-admin', 'wp-content', 'xmlrpc.php',
        'phpmyadmin', 'pma/', 'adminer',
        '/config.php', '.sql', '.bak', '.zip', '.tar.gz',
        'actuator', 'druid', 'solr/', 'jenkins',
        'eval-stdin', 'shell.php', 'webshell',
    ];

    /** v10 `MonitorRequest::isBadUa()` 的 14 个扫描器特征（另加空 UA）。 */
    private const BAD_UA_NEEDLES = [
        'sqlmap', 'nikto', 'nmap', 'masscan', 'zgrab', 'nuclei',
        'httpx', 'dirbuster', 'gobuster', 'wpscan', 'acunetix',
        'netsparker', 'x-scan', 'hydra',
    ];

    private function __construct()
    {
    }

    /** @param string $path 已小写的路径（v10 `strtolower($req->pathinfo())`） */
    public static function isScanPath(string $path): bool
    {
        if ($path === '') {
            return false;
        }
        foreach (self::SCAN_NEEDLES as $needle) {
            if (str_contains($path, $needle)) {
                return true;
            }
        }

        return false;
    }

    /** 空 UA 也算——正经浏览器一定会带 UA（v10 注释）。 */
    public static function isBadUa(string $ua): bool
    {
        $ua = strtolower(trim($ua));
        if ($ua === '') {
            return true;
        }
        foreach (self::BAD_UA_NEEDLES as $needle) {
            if (str_contains($ua, $needle)) {
                return true;
            }
        }

        return false;
    }

    /** 是否达到落库门槛：命中扫描路径或被拦截过，哪怕只有一次也记下来。 */
    public static function isSuspicious(int $hit, int $e4, int $scan, int $blk, int $ccTh, int $err4Th): bool
    {
        return $hit >= $ccTh || $scan >= 1 || $blk >= 1 || $e4 >= $err4Th;
    }

    /** 风险分 0-100：请求量 40、扫描路径 30（每次 10）、4xx 20、坏 UA 10、被拦截 10。 */
    public static function riskScore(int $hit, int $e4, int $scan, int $badUa, int $blk, int $ccTh, int $err4Th): int
    {
        $ccTh   = max(1, $ccTh);
        $err4Th = max(1, $err4Th);

        $score = 0.0;
        $score += min(40.0, ($hit / $ccTh) * 40.0);
        $score += min(30.0, $scan * 10.0);
        $score += min(20.0, ($e4 / $err4Th) * 20.0);
        $score += $badUa > 0 ? 10.0 : 0.0;
        $score += $blk   > 0 ? 10.0 : 0.0;

        return min(100, max(0, (int) round($score)));
    }

    /** 0 低 / 1 中 / 2 高。 */
    public static function riskLevel(int $score): int
    {
        if ($score >= 60) {
            return 2;
        }

        return $score >= 35 ? 1 : 0;
    }
}
