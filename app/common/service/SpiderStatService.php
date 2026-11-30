<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\buffer\CounterBuffer;
use think\facade\Db;

/**
 * 搜索引擎蜘蛛抓取统计。
 *
 * v10 对每天的日志文本按下列关键词 `substr_count`（区分大小写），引擎名即关键词本身；但 v10 全仓没有写那个日志文件的代码，
 * 欢迎页恒为 0。v11 在 web 应用的每个请求上按 UA 识别（命中第一个关键词即止，一次请求只计一次），计入 `spider_stat`
 * 缓冲，`buffer:flush-all` 落 `spider_stat_day`；不写节点本地文件。
 */
final class SpiderStatService
{
    /** v10 `botlist()` 的引擎与关键词（顺序即匹配优先级：`MSN` 先于 `msnbot`，与 v10 各自独立计数时的「含 MSN」口径一致）。 */
    public const BOTS = ['Google', 'Baidu', 'Sogou', 'SOSO', 'Yahoo', 'MSN', 'msnbot', 'Sohu', 'Yodao', 'Twiceler', 'Alexa'];

    public const BUFFER = 'spider_stat';

    public const DAYS = 7;

    public function __construct(private readonly CounterBuffer $buffer)
    {
    }

    /** UA 命中的引擎名；不是蜘蛛返回 null。区分大小写（同 v10 `substr_count`）。 */
    public static function match(string $userAgent): ?string
    {
        if ($userAgent === '') {
            return null;
        }
        foreach (self::BOTS as $bot) {
            if (str_contains($userAgent, $bot)) {
                return $bot;
            }
        }

        return null;
    }

    public function track(string $userAgent): void
    {
        $bot = self::match($userAgent);
        if ($bot !== null) {
            $this->buffer->incr(self::BUFFER, date('Y-m-d') . '|' . $bot, 'hits');
        }
    }

    /**
     * 近 7 天（含今天）每个引擎每天的次数，缺日为 0。
     *
     * @return array{days: list<string>, series: array<string, list<int>>}
     */
    public function recent(): array
    {
        $days = [];
        for ($i = self::DAYS - 1; $i >= 0; --$i) {
            $days[] = date('Y-m-d', strtotime("-{$i} day"));
        }

        $rows = Db::name('spider_stat_day')->where('stat_date', '>=', $days[0])->where('stat_date', '<=', end($days))
            ->field(['stat_date', 'bot', 'hits'])->select()->toArray();
        $hits = [];
        foreach ($rows as $row) {
            $hits[(string) $row['bot']][(string) $row['stat_date']] = (int) $row['hits'];
        }

        $series = [];
        foreach (self::BOTS as $bot) {
            $series[$bot] = array_map(static fn (string $day): int => $hits[$bot][$day] ?? 0, $days);
        }

        return ['days' => $days, 'series' => $series];
    }
}
