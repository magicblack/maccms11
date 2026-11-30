/**
 * 欢迎页访问涨幅（%）：v10 `application/admin/controller/Index.php:848-855` 同口径——今天对昨天的 UV 涨幅。
 *
 * v10 的按天序列由 `AnalyticsAggregator::dailyUv()`（`AnalyticsAggregator.php:110-116`）逐日补 0，
 * 所以倒数第二项恒为「昨天」；v11 `/admin/analytics/timeseries` 只返回有 `stat_day` 行的日期，
 * 不能再取倒数第二项，这里按日期取今天、昨天，缺行按 0。
 * 昨天为 0 时 v10 给整数 0（模板按 `<=0` 画下降箭头、显示 `0%`），这里同样给 `0`。
 * 否则 v10 用 `number_format(…, 2, '.', ',')` 保留两位小数（`Index.php:853`，模板 `welcome.html:482` 原样输出），
 * 这里的 `text` 同口径，见 {@link formatV10Percent}。
 * 区间不含今天（自定义区间）时没有「今天」可比，返回 null 不显示——v10 欢迎页没有自定义区间。
 *
 * 纯函数、不依赖 dayjs，供 node 测试（`tests/js/visit-change.test.mjs`）。
 */
export function visitChangePercent(
  buckets: { bucket: string; uv: number }[],
  today: string,
  rangeTo: string,
): PercentChange | null {
  if (rangeTo !== today) return null
  const yesterday = previousDay(today)
  if (yesterday === '') return null
  const uvOf = (day: string): number => Number(buckets.find((b) => b.bucket === day)?.uv ?? 0) || 0
  const todayUv = uvOf(today)
  const yesterdayUv = uvOf(yesterday)
  if (yesterdayUv === 0) return { value: 0, text: '0' }
  const value = ((todayUv - yesterdayUv) / yesterdayUv) * 100
  return { value, text: formatV10Percent(value) }
}

/** 涨幅：`value` 决定箭头方向（`> 0` 上升），`text` 是 v10 显示的数字（不含 `%`）。 */
export interface PercentChange {
  value: number
  text: string
}

/**
 * 注册涨幅：后端趋势快照已按 v10 算好 `today_change_percent`（`round(…, 2)`，
 * `DashboardTrendsService::collectRegistrations()`），这里只按 v10 格式化。昨天注册数为 0 时 v10 给整数 0
 * （`Index.php:877-879`）显示 `0`；昨天非 0 而涨幅恰为 0 时 v10 经 `number_format` 显示 `0.00`——
 * 快照里两者都是 0，所以要看昨天的计数区分。
 */
export function regChangePercent(percent: number, daily: { count: number }[]): PercentChange {
  // 快照按天补 0、最后一项是今天，倒数第二项就是昨天
  const yesterdayCount = daily.length > 1 ? Number(daily[daily.length - 2].count) || 0 : 0
  if (yesterdayCount === 0) return { value: 0, text: '0' }
  return { value: percent, text: formatV10Percent(percent) }
}

/**
 * PHP `number_format($value, 2, '.', ',')`：两位小数、四舍五入远离零、整数部分千分位逗号。
 * 先按 15 位有效数字取整再四舍五入，同 PHP 的「预舍入」（`1.005` 得 `1.01`，JS `toFixed` 会得 `1.00`）。
 * 舍入后为 0 的负数不带负号（PHP 7.2 起 `number_format` 不再输出 `-0`）。
 */
export function formatV10Percent(value: number): string {
  const cents = Math.round(Number((Math.abs(value) * 100).toPrecision(15)))
  const integer = Math.floor(cents / 100)
    .toString()
    .replace(/\B(?=(\d{3})+(?!\d))/g, ',')
  const fraction = String(cents % 100).padStart(2, '0')
  return `${value < 0 && cents > 0 ? '-' : ''}${integer}.${fraction}`
}

/** `YYYY-MM-DD` 的前一天（按 UTC 日历换算，不受本地夏令时影响）；格式不对返回空串。 */
export function previousDay(day: string): string {
  const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(day)
  if (!m) return ''
  const d = new Date(Date.UTC(Number(m[1]), Number(m[2]) - 1, Number(m[3]) - 1))
  return d.toISOString().slice(0, 10)
}
