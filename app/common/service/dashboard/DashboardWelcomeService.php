<?php

declare(strict_types=1);

namespace app\common\service\dashboard;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\Admin;
use app\common\service\SpiderStatService;
use DateTimeImmutable;
use think\facade\Db;

/**
 * 后台欢迎页卡片与访问、蜘蛛趋势（，v10 `admin/controller/Index.php::welcome()`/`getAdminDashboardData()`/
 * `rangeDateDailyVisit()`/`botlist()`）。口径见 `docs/contracts/admin-dashboard.md`「欢迎页卡片与访问、蜘蛛趋势」。
 */
final class DashboardWelcomeService
{
    /** 访问区间最多 31 天（v10 `rangeDateDailyVisit` 零填充上限）。 */
    public const MAX_RANGE_DAYS = 31;

    public const DEFAULT_RANGE_DAYS = 7;

    public function __construct(private readonly SpiderStatService $spiderStat)
    {
    }

    /**
     * @return array{today_income: string, visits: list<array{date: string, uv: int}>, spiders: array{days: list<string>, series: array<string, list<int>>}, last_login: array{at: string|null, ip: string}}
     *
     * @throws ApiException validation_failed
     */
    public function welcome(Admin $admin, ?string $from, ?string $to): array
    {
        [$from, $to] = self::range($from, $to);

        return [
            'today_income' => $this->todayIncome(),
            'visits'       => $this->dailyUv($from, $to),
            'spiders'      => $this->spiderStat->recent(),
            'last_login'   => [
                'at' => $admin->getData('last_login_at') !== null ? (string) $admin->getData('last_login_at') : null,
                'ip' => (string) $admin->getData('last_login_ip'),
            ],
        ];
    }

    /** v10：`order_time` 落在今天且 `order_status=1` 的 `order_price` 之和，两位小数。 */
    private function todayIncome(): string
    {
        $sum = Db::name('payment_order')->where('status', 1)
            ->where('created_at', '>=', date('Y-m-d 00:00:00'))->where('created_at', '<=', date('Y-m-d 23:59:59'))
            ->sum('price');

        return number_format((float) $sum, 2, '.', '');
    }

    /**
     * 每天一项、逐日零填充：`stat_day` 有汇总行的日子取 `uv_count`，没有的日子按 `stat:rollup` 同口径从 `stat_session` 实时算
     * （v10 `cachedDailyUv()` 回退明细的同一做法）。
     *
     * 缺汇总的日子**逐天**各查一次：每条只扫当天（走 `idx_started_at`），耗时随缺的天数线性增长；
     * 不对「第一个缺的日子 ~ 最后一个缺的日子」整段一次 `GROUP BY DATE()`——那样中间不缺的日子也被扫，官网 6 天一条 55 秒，撞 Web 的 8 秒读超时整页 500。
     *
     * @return list<array{date: string, uv: int}>
     */
    private function dailyUv(string $from, string $to): array
    {
        $days = [];
        for ($day = new DateTimeImmutable($from); $day->format('Y-m-d') <= $to; $day = $day->modify('+1 day')) {
            $days[] = $day->format('Y-m-d');
        }

        /** @var array<string, int|string> $rolled */
        $rolled = Db::name('stat_day')->where('bucket_date', '>=', $from)->where('bucket_date', '<=', $to)->column('uv_count', 'bucket_date');
        $uv     = [];
        foreach ($rolled as $date => $count) {
            $uv[(string) $date] = (int) $count;
        }

        foreach ($days as $date) {
            if (array_key_exists($date, $uv)) {
                continue;
            }
            /** @var \think\db\Query $query */
            $query = Db::name('stat_session');
            /** @var array{uv: int|string|null}|null $row */
            $row = $query->where('started_at', '>=', $date . ' 00:00:00')->where('started_at', '<=', $date . ' 23:59:59')
                ->fieldRaw("COUNT(DISTINCT NULLIF(`visitor_id`, '')) AS uv")
                ->find();
            $uv[$date] = (int) ($row['uv'] ?? 0);
        }

        return array_map(static fn (string $d): array => ['date' => $d, 'uv' => $uv[$d] ?? 0], $days);
    }

    /**
     * @return array{0: string, 1: string}
     *
     * @throws ApiException validation_failed
     */
    private static function range(?string $from, ?string $to): array
    {
        if ($from === null && $to === null) {
            return [date('Y-m-d', strtotime('-' . (self::DEFAULT_RANGE_DAYS - 1) . ' day')), date('Y-m-d')];
        }
        if ($from === null || $to === null || !self::isDate($from) || !self::isDate($to) || $from > $to) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $span = (int) (new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days + 1;
        if ($span > self::MAX_RANGE_DAYS) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return [$from, $to];
    }

    private static function isDate(string $value): bool
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value;
    }
}
