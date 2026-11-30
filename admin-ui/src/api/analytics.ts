/**
 * 数据分析（v11 `admin-analytics` 标签，阶段 16「AI 与数据分析」任务包 16B）。
 *
 * 四个端点都读**预计算聚合**（`stat_hour`/`stat_day`/`stat_retention`，由
 * `php think stat:rollup*`/`stat:retention` 写入）——**没跑聚合就恒空**，
 * 页面空不代表没流量。命令本身不在业务库里做即席扫描（取舍 6/9）。
 *
 * 两个必须守住的口径（契约明写，页面文案与 tooltip 都不能违背）：
 * - `overview.uv_count` 是**逐日 UV 之和**，不是区间去重后的独立访客数；
 * - UV 与留存的「访客」是 `(截断 IP, 设备类别)` 组合去重的**近似值**，不是精确的人（16A 取舍 8 的隐私裁剪）。
 *
 *  起另有 v10 运营统计报表（`GET /admin/analytics/report`：概览、六个维度、行为路径、内容热冷榜）
 * 与注册会员留存（`cohort_type=register`），同样读 `stat:rollup` 日汇总的结果。
 *
 * 本模块只放数值/枚举与取数，**不放展示文案**——文案走 `views.analytics.*` 九语词条。
 */
import type { AnalyticsOverview } from '@/api/generated/models/analyticsOverview'
import type { AnalyticsTimeseriesItem } from '@/api/generated/models/analyticsTimeseriesItem'
import type { AnalyticsEventsItem } from '@/api/generated/models/analyticsEventsItem'
import type { AnalyticsRetentionItem } from '@/api/generated/models/analyticsRetentionItem'
import type { AnalyticsReport } from '@/api/generated/models/analyticsReport'
import type { AnalyticsReportOverview } from '@/api/generated/models/analyticsReportOverview'
import type { AnalyticsContentItem } from '@/api/generated/models/analyticsContentItem'
import type { V11Data } from '@/api/generated/helpers'
import {
  adminAnalyticsEvents,
  adminAnalyticsOverview,
  adminAnalyticsReport,
  adminAnalyticsRetention,
  adminAnalyticsTimeseries,
} from '@/api/generated/endpoints/admin-analytics'

export type { AnalyticsOverview, AnalyticsTimeseriesItem, AnalyticsEventsItem, AnalyticsRetentionItem, AnalyticsReport, AnalyticsContentItem }

/**
 * ：日报概览新增身份分组。PV 三类互斥可回加；UV 按会话
 * `visitor_id` 去重，会员/游客可能共用同一访客标识，分组不可相加；
 * 空值 UV 不是一个人，固定为 null，由页面显示「无法识别」。
 * `trend_identity_counted[i]=false` 表示该日旧聚合没有 identity 桶，
 * 同下标的所有分组值均为 null（未统计），不能当成 0。
 */
export type AnalyticsReportOverviewWithIdentity = AnalyticsReportOverview & {
  trend_pv_member: Array<number | null>
  trend_pv_visitor: Array<number | null>
  trend_pv_empty: Array<number | null>
  trend_uv_member: Array<number | null>
  trend_uv_visitor: Array<number | null>
  trend_uv_empty: Array<number | null>
  trend_identity_counted: boolean[]
}

export type AnalyticsReportWithIdentity = Omit<AnalyticsReport, 'overview'> & {
  overview: AnalyticsReportOverviewWithIdentity
}

/** 报表维度（v10 `Analytics::index()` 的 `$allowDims`，缺省 device） */
export const ANALYTICS_DIM_TYPES = ['device', 'region', 'category', 'channel', 'os', 'browser'] as const
export type AnalyticsDimType = (typeof ANALYTICS_DIM_TYPES)[number]

/** 留存口径：visitor=首访访客（stat:retention）、register=注册会员（v10，日汇总写入，间隔只有 1/7/30） */
export const ANALYTICS_COHORT_TYPES = ['visitor', 'register'] as const
export type AnalyticsCohortType = (typeof ANALYTICS_COHORT_TYPES)[number]
export const ANALYTICS_REGISTER_INTERVALS = [1, 7, 30] as const

/** 粒度：hour=按小时、day=按天（契约枚举，不提供默认值，必须显式传） */
export const ANALYTICS_GRANULARITIES = ['day', 'hour'] as const
export type AnalyticsGranularity = (typeof ANALYTICS_GRANULARITIES)[number]

/** 留存间隔可选值（天）。契约 `interval_days` 下限 1、无上限，这里只给常用档位 */
export const ANALYTICS_RETENTION_INTERVALS = [1, 3, 7, 14, 30] as const

/**
 * 时间范围跨度上限（天）：**按粒度不同**——`day` 366 天、`hour` **31 天**
 * （契约：hour 最多 744 个桶）。超了后端直接 422（拒绝式），前端必须先自检。
 */
export const ANALYTICS_MAX_RANGE_DAYS: Record<AnalyticsGranularity, number> = { day: 366, hour: 31 }

export function maxRangeDays(granularity: AnalyticsGranularity): number {
  return ANALYTICS_MAX_RANGE_DAYS[granularity] ?? ANALYTICS_MAX_RANGE_DAYS.day
}

/** 默认查询近 N 天（含今天）。`from`/`to` 必填，前端算好再请求，否则首屏就 422 */
export const ANALYTICS_DEFAULT_RANGE_DAYS = 7

export type AnalyticsRange = { from: string; to: string }

/** `YYYY-MM-DD`（本地时区，不用 toISOString 免得跨时区偏一天） */
export function formatDate(d: Date): string {
  const pad = (n: number) => String(n).padStart(2, '0')
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`
}

/** 近 N 天（含今天）的区间；N 上限收在契约的 366 天内 */
export function defaultAnalyticsRange(days = ANALYTICS_DEFAULT_RANGE_DAYS): AnalyticsRange {
  const span = Math.min(Math.max(1, days), ANALYTICS_MAX_RANGE_DAYS.day)
  const to = new Date()
  const from = new Date()
  from.setDate(from.getDate() - (span - 1))
  return { from: formatDate(from), to: formatDate(to) }
}

/** 区间天数（含首尾）；用于提交前自检跨度，避免拿 422 当校验 */
export function rangeDays(range: AnalyticsRange): number {
  const from = new Date(`${range.from}T00:00:00`)
  const to = new Date(`${range.to}T00:00:00`)
  if (Number.isNaN(from.getTime()) || Number.isNaN(to.getTime())) return 0
  return Math.round((to.getTime() - from.getTime()) / 86400000) + 1
}

export async function fetchAnalyticsOverview(range: AnalyticsRange): Promise<AnalyticsOverview> {
  const data = (await adminAnalyticsOverview({ from: range.from, to: range.to })) as unknown as V11Data<AnalyticsOverview>
  return data
}

export async function fetchAnalyticsTimeseries(
  range: AnalyticsRange,
  granularity: AnalyticsGranularity,
): Promise<AnalyticsTimeseriesItem[]> {
  const data = (await adminAnalyticsTimeseries({
    from: range.from,
    to: range.to,
    granularity,
  })) as unknown as V11Data<{ items: AnalyticsTimeseriesItem[] }>
  return data.items || []
}

export async function fetchAnalyticsEvents(
  range: AnalyticsRange,
  granularity: AnalyticsGranularity,
  eventName?: string,
): Promise<AnalyticsEventsItem[]> {
  const query: { from: string; to: string; granularity: AnalyticsGranularity; event_name?: string } = {
    from: range.from,
    to: range.to,
    granularity,
  }
  const name = String(eventName || '').trim()
  if (name) query.event_name = name
  const data = (await adminAnalyticsEvents(query)) as unknown as V11Data<{ items: AnalyticsEventsItem[] }>
  return data.items || []
}

/**
 * 留存格子的 `from`/`to` 界定的是**首访日（cohort_date）**，而一行的成立条件是
 * `cohort_date + interval_days = 参照日`（参照日默认「昨天」，见契约）。
 * 所以选了「近 7 天 + 间隔 7 天」时交集**必然为空**——不是没数据，是窗口没覆盖到。
 * 这里按间隔自动把 `from` 往前放宽到「能容下至少一天 cohort」的位置。
 */
export function retentionRange(range: AnalyticsRange, intervalDays: number): AnalyticsRange {
  const need = new Date(`${range.to}T00:00:00`)
  if (Number.isNaN(need.getTime())) return range
  need.setDate(need.getDate() - (Math.max(1, intervalDays) + 1))
  const widened = formatDate(need)
  return { from: widened < range.from ? widened : range.from, to: range.to }
}

export async function fetchAnalyticsRetention(
  range: AnalyticsRange,
  intervalDays = 7,
  cohortType: AnalyticsCohortType = 'visitor',
): Promise<AnalyticsRetentionItem[]> {
  const query = retentionRange(range, intervalDays)
  const data = (await adminAnalyticsRetention({
    from: query.from,
    to: query.to,
    interval_days: intervalDays,
    cohort_type: cohortType,
  })) as unknown as V11Data<{ items: AnalyticsRetentionItem[] }>
  return data.items || []
}

export async function fetchAnalyticsReport(range: AnalyticsRange, dimType: AnalyticsDimType): Promise<AnalyticsReportWithIdentity> {
  const data = (await adminAnalyticsReport({ from: range.from, to: range.to, dim_type: dimType })) as unknown as V11Data<AnalyticsReportWithIdentity>
  return data
}
