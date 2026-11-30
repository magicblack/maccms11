<?php

declare(strict_types=1);

namespace app\common\service\monitor;

use app\common\service\ConfigService;
use app\common\service\security\IpBlockService;
use app\common\util\Clock;
use think\facade\Db;

/**
 * `GET /admin/monitor/access`：最近 N 小时的
 * `monitor_abnormal_access` 按 IP 汇总——一个 IP 在多个分钟里都可疑时，后台关心的是「这个 IP 总共干了什么」，不是逐分钟流水。
 */
final class AbnormalAccessQueryService
{
    public const PER_PAGE = 30;

    public function __construct(
        private readonly IpBlockService $ipBlockService,
        private readonly ConfigService $configService,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @return array{items: list<array<string, mixed>>, pagination: array{page: int, per_page: int, total: int, total_pages: int}, banned_count: int, track_enabled: bool}
     */
    public function list(int $hours, ?int $level, int $page): array
    {
        $now   = (int) $this->clock->now();
        $where = ['stat_min >= ?'];
        $bind  = [$now - $hours * 3600];
        if ($level !== null) {
            $where[] = 'access_level = ?';
            $bind[]  = $level;
        }
        $whereSql = implode(' AND ', $where);
        $table    = Db::name('monitor_abnormal_access')->getTable();

        /** @var list<array{c: int|string}> $countRow */
        $countRow = $this->connection()->query("SELECT COUNT(DISTINCT access_ip) AS c FROM {$table} WHERE {$whereSql}", $bind);
        $total    = (int) ($countRow[0]['c'] ?? 0);

        /** @var list<array<string, int|string>> $rows */
        $rows = $this->connection()->query(
            'SELECT access_ip, SUM(hit_cnt) AS hit_cnt, SUM(err4_cnt) AS err4_cnt, SUM(err5_cnt) AS err5_cnt, SUM(scan_cnt) AS scan_cnt,'
            . ' SUM(bad_ua_cnt) AS bad_ua_cnt, SUM(blocked_cnt) AS blocked_cnt, MAX(risk_score) AS risk_score, MAX(access_level) AS access_level,'
            . " MAX(updated_at) AS updated_at FROM {$table} WHERE {$whereSql}"
            . ' GROUP BY access_ip ORDER BY risk_score DESC, hit_cnt DESC, access_ip ASC LIMIT ?, ?',
            [...$bind, ($page - 1) * self::PER_PAGE, self::PER_PAGE],
        );

        $ips    = array_map(static fn (array $row): string => (string) $row['access_ip'], $rows);
        $latest = $this->latestMeta($table, $ips, $whereSql, $bind);
        $banned = $this->ipBlockService->activeBlockIdsFor($ips);

        $items = [];
        foreach ($rows as $row) {
            $ip      = (string) $row['access_ip'];
            $items[] = [
                'access_ip'    => $ip,
                'hit_cnt'      => (int) $row['hit_cnt'],
                'err4_cnt'     => (int) $row['err4_cnt'],
                'err5_cnt'     => (int) $row['err5_cnt'],
                'scan_cnt'     => (int) $row['scan_cnt'],
                'bad_ua_cnt'   => (int) $row['bad_ua_cnt'],
                'blocked_cnt'  => (int) $row['blocked_cnt'],
                'risk_score'   => (int) $row['risk_score'],
                'access_level' => (int) $row['access_level'],
                'last_ua'      => $latest[$ip]['last_ua']   ?? '',
                'last_path'    => $latest[$ip]['last_path'] ?? '',
                'updated_at'   => (int) $row['updated_at'],
                'is_banned'    => array_key_exists($ip, $banned),
            ];
        }

        return [
            'items'         => $items,
            'pagination'    => ['page' => $page, 'per_page' => self::PER_PAGE, 'total' => $total, 'total_pages' => (int) ceil($total / self::PER_PAGE)],
            'banned_count'  => $this->manualBannedCount($now),
            'track_enabled' => ($this->configService->get('security')['anomaly_track_enabled'] ?? false) === true,
        ];
    }

    /**
     * 每个 IP 在筛选范围内最近一分钟的 UA 与路径（v10 用 `GROUP_CONCAT … ORDER BY stat_min DESC` 取第一段；这里用窗口函数，
     * 路径里出现换行也不会被截断）。
     *
     * @param list<string>     $ips
     * @param list<int|string> $bind
     *
     * @return array<string, array{last_ua: string, last_path: string}>
     */
    private function latestMeta(string $table, array $ips, string $whereSql, array $bind): array
    {
        if ($ips === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($ips), '?'));
        /** @var list<array{access_ip: string, last_ua: string, last_path: string}> $rows */
        $rows = $this->connection()->query(
            'SELECT access_ip, last_ua, last_path FROM (SELECT access_ip, last_ua, last_path,'
            . ' ROW_NUMBER() OVER (PARTITION BY access_ip ORDER BY stat_min DESC) AS rn'
            . " FROM {$table} WHERE {$whereSql} AND access_ip IN ({$in})) t WHERE rn = 1",
            [...$bind, ...$ips],
        );

        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row['access_ip']] = ['last_ua' => (string) $row['last_ua'], 'last_path' => (string) $row['last_path']];
        }

        return $out;
    }

    private function connection(): \think\db\PDOConnection
    {
        /** @var \think\db\PDOConnection $connection */
        $connection = Db::connect();

        return $connection;
    }

    /** v10 页面的「封禁总数」是封禁名单（`black_ip_list`）条数；v11 对应生效中的手动封禁。 */
    private function manualBannedCount(int $now): int
    {
        return (int) Db::name('ip_block')->where('source', 'manual')->whereNull('revoked_at')->where('expires_at', '>', date('Y-m-d H:i:s', $now))->count();
    }
}
