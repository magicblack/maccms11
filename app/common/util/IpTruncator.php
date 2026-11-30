<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * 埋点入库前的 IP 截断（阶段 16「AI 与数据分析」计划任务包 16A，取舍 8：
 * 「不采集可直接识别个人的信息，IP 入库前按配置粒度截断（默认 IPv4 掩掉
 * 末段、IPv6 掩掉后 80 位）」）。
 *
 * 本类只实现计划原文给出的**默认粒度**，不做成可调配置项——粒度本身
 * 做成运行时可调，意味着还要为「调粗粒度后已经落库的历史明细要不要
 * 补截断」这类问题给出答案（明细本来就有 `stat:prune` 保留期，重新定义
 * 历史数据的截断粒度没有实际意义），本包判断不值得为此增加一个 config
 * 字段与相应的迁移语义讨论，属于有意收窄，见交付报告「有意不做的计划内
 * 功能」。
 *
 * IPv4：末段（第 4 字节）置 0，如 `1.2.3.4` → `1.2.3.0`。
 * IPv6：保留前 48 位（3 组），后 80 位全部置 0，如 `2001:db8:85a3::1`
 * → `2001:db8:85a3::`（`inet_ntop()` 对全零尾段会用 `::` 折叠表示，这是
 * 标准 IPv6 展示形式，不是本类额外处理）。
 * 非法输入（无法被 `inet_pton()` 解析）原样返回空串——不让一个解析失败
 * 的畸形 IP 意外把未截断的原始输入存进库。
 */
final class IpTruncator
{
    public static function truncate(string $ip): string
    {
        $bin = @inet_pton($ip);

        if ($bin === false) {
            return '';
        }

        $len = strlen($bin);

        if ($len === 4) {
            // IPv4：4 字节，末段（最后 1 字节）置 0。
            $bin[3] = "\0";
        } elseif ($len === 16) {
            // IPv6：16 字节 = 128 位，保留前 48 位（6 字节），后 80 位
            // （10 字节）置 0。
            for ($i = 6; $i < 16; $i++) {
                $bin[$i] = "\0";
            }
        } else {
            return '';
        }

        $result = inet_ntop($bin);

        return $result === false ? '' : $result;
    }

    /**
     * `truncate()` 的结果本身就代表一个网段（IPv4 掩掉末段＝/24，IPv6
     * 掩掉后 80 位＝/48），但返回值只是一个裸地址字符串（如 `1.2.3.0`），
     * 不带 CIDR 后缀。阶段 17「监控与安全」计划任务包 17D 新增：
     * `AnomalyDetector` 把 `access_log.ip`/`admin_audit.ip_truncated`
     * （均已是本类截断后的值）写入 `ip_block.ip_or_cidr`/
     * `access_anomaly.ip_or_segment` 时，必须带上正确的 CIDR 后缀——
     * 否则 `ip_block` 表里存的是一个裸地址，`ClientIp::ipMatches()`
     * 会退化成"精确字符串相等"而不是"落在这个网段内"，实际生效范围只有
     * 那一个被截断出来的地址本身，与检测时"这一整个网段在高频访问"的
     * 判断范围不一致（真正命中的其它地址反而不会被这条封禁挡住）。
     * 非法输入原样透传 `truncate()` 的"失败返回空串"语义。
     */
    public static function truncateToCidr(string $ip): string
    {
        $truncated = self::truncate($ip);
        if ($truncated === '') {
            return '';
        }

        $bin = @inet_pton($truncated);
        if ($bin === false) {
            return '';
        }

        return $truncated . '/' . (strlen($bin) === 4 ? '24' : '48');
    }
}
