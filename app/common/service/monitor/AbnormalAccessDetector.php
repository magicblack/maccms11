<?php

declare(strict_types=1);

namespace app\common\service\monitor;

use app\common\service\ConfigService;
use app\common\service\metric\MetricsService;
use app\common\service\metric\MonitorMetricKeys;
use app\common\util\Clock;
use think\facade\Db;

/**
 * 异常访问检测：取出已结束分钟的按 IP
 * 计数（{@see AbnormalAccessBucket}），**只落库达到可疑门槛的 IP**（正常 IP 一行都不写，v10 设计红线 1），算风险分与等级
 * 写 `monitor_abnormal_access`；对**所有** IP 统计的派生指标 `sec.*`（v10 键，{@see MonitorMetricKeys}）写进该分钟的指标桶
 * （v10 设计红线 2：不另写告警逻辑，指标进时序后由告警规则按 v10 键引用，如 `sec.cc_max_hits` 取 `max`）。
 *
 * 阈值：`cc = max(10, anomaly_high_freq_threshold_count / anomaly_high_freq_window_minutes)`（单 IP 每分钟请求数；v10
 * `access_cc_threshold` 迁移时写成这对键、窗口 1 分钟，见 `OperationsConfigStep`），`err4 = max(5, anomaly_err4_threshold_count)`。
 */
final class AbnormalAccessDetector
{
    public function __construct(
        private readonly AbnormalAccessBucket $bucket,
        private readonly ConfigService $configService,
        private readonly MetricsService $metricsService,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @return array{minutes: int, suspicious: int, high: int}
     */
    public function run(): array
    {
        $now     = (int) $this->clock->now();
        $buckets = $this->bucket->drainClosed($now);
        $stat    = ['minutes' => 0, 'suspicious' => 0, 'high' => 0];
        if ($buckets === []) {
            return $stat;
        }

        /** @var array<string, mixed> $security */
        $security = $this->configService->get('security');
        $ccTh     = self::ccThreshold($security);
        $err4Th   = max(5, (int) ($security['anomaly_err4_threshold_count'] ?? 20));

        foreach ($buckets as $statMin => $ips) {
            ++$stat['minutes'];
            $rows         = [];
            $maxHits      = 0;
            $scanTotal    = 0;
            $blockedTotal = 0;
            $highCount    = 0;

            foreach ($ips as $ip => $agg) {
                $hit   = (int) ($agg['h'] ?? 0);
                $e4    = (int) ($agg['e4'] ?? 0);
                $e5    = (int) ($agg['e5'] ?? 0);
                $scan  = (int) ($agg['scan'] ?? 0);
                $badUa = (int) ($agg['bad_ua'] ?? 0);
                $blk   = (int) ($agg['blk'] ?? 0);

                $maxHits = max($maxHits, $hit);
                $scanTotal    += $scan;
                $blockedTotal += $blk;

                if (!AbnormalAccessRules::isSuspicious($hit, $e4, $scan, $blk, $ccTh, $err4Th)) {
                    continue;
                }

                $score = AbnormalAccessRules::riskScore($hit, $e4, $scan, $badUa, $blk, $ccTh, $err4Th);
                $level = AbnormalAccessRules::riskLevel($score);
                if ($level === 2) {
                    ++$highCount;
                }

                $rows[] = [
                    'access_ip'    => mb_substr((string) $ip, 0, 45),
                    'stat_min'     => (int) $statMin,
                    'hit_cnt'      => $hit,
                    'err4_cnt'     => $e4,
                    'err5_cnt'     => $e5,
                    'scan_cnt'     => $scan,
                    'bad_ua_cnt'   => $badUa,
                    'blocked_cnt'  => $blk,
                    'risk_score'   => $score,
                    'access_level' => $level,
                    'last_ua'      => mb_substr((string) ($agg['ua'] ?? ''), 0, 255),
                    'last_path'    => mb_substr((string) ($agg['path'] ?? ''), 0, 255),
                    'updated_at'   => $now,
                ];
                ++$stat['suspicious'];
            }
            $stat['high'] += $highCount;

            if ($rows !== []) {
                /** @var \think\db\Query $query */
                $query = Db::name('monitor_abnormal_access');
                $query->duplicate(['hit_cnt', 'err4_cnt', 'err5_cnt', 'scan_cnt', 'bad_ua_cnt', 'blocked_cnt', 'risk_score', 'access_level', 'last_ua', 'last_path', 'updated_at'])
                    ->insertAll($rows);
            }

            // v10 键（{@see MonitorMetricKeys}，v10 `:104-109` 四项每分钟都写、含 0），一次往返写进该分钟的桶
            $this->metricsService->recordMany([
                ['g', 'sec.cc_max_hits', '', $maxHits],
                ['g', 'sec.abnormal_ip_high', '', $highCount],
                ['c', 'sec.scan_hits', '', $scanTotal],
                ['c', 'sec.blocked', '', $blockedTotal],
            ], intdiv((int) $statMin, 60));
        }

        return $stat;
    }

    /**
     * 单 IP 每分钟请求数阈值。
     *
     * @param array<string, mixed> $security
     */
    public static function ccThreshold(array $security): int
    {
        $count  = (int) ($security['anomaly_high_freq_threshold_count'] ?? 300);
        $window = max(1, (int) ($security['anomaly_high_freq_window_minutes'] ?? 5));

        return max(10, intdiv($count, $window));
    }
}
