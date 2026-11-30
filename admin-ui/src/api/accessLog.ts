/**
 * 后台访问日志（v11 `admin-access-log` 标签，阶段 17 任务包 17E）。
 *
 * 只读、**抽样**后的原始访问日志（`method`/`path`/`status_code`/`ip`/`is_admin`）。
 * 落点是「用户组 → 访问风控日志」页（`views/user_access_log/index.vue`）——
 * v10 `monitor/access` 那页的风控评分列（`access_level`/`risk_score` 等）
 * v11 无对应端点，已改接 17D 的异常访问页（`views/monitor/access.vue`）。
 *
 * 两条必须守住的契约约束（踩过同型坑）：
 * 1. `from`/`to` **必须成对**出现，且**区间不得超过 7 天**，否则 422——提交前用
 *    `rangeDays()` 自检夹住，别拿 422 当校验；
 * 2. 出现白名单外的任意查询键都 422（这里只发契约里有的参数）。
 *
 * 另注：写入走**异步缓冲**（`AccessLogSampler` → `CounterBuffer`），本地/新环境要看数据
 * 得先 `php think buffer:flush-all`，否则页面恒空——这是预期行为，不是功能坏了。
 *
 * 本模块只放取值与数据获取，**不放展示文案**。
 */
import type { AccessLogItem } from '@/api/generated/models/accessLogItem'
import { adminAccessLogList } from '@/api/generated/endpoints/admin-access-log'
import { formatDate, rangeDays, type AnalyticsRange } from '@/api/analytics'

export type { AccessLogItem }

/** 契约硬上限：`from`/`to` 跨度 ≤ 7 天（超了 422） */
export const ACCESS_LOG_MAX_RANGE_DAYS = 7

/** 默认区间：近 1 天（含今天）。日志量大，默认不铺满 7 天 */
export const ACCESS_LOG_DEFAULT_RANGE_DAYS = 1

export type AccessLogRange = AnalyticsRange

/** 近 N 天（含今天）的区间，N 被契约上限夹住 */
export function defaultAccessLogRange(days = ACCESS_LOG_DEFAULT_RANGE_DAYS): AccessLogRange {
  const span = Math.min(Math.max(1, days), ACCESS_LOG_MAX_RANGE_DAYS)
  const to = new Date()
  const from = new Date()
  from.setDate(from.getDate() - (span - 1))
  return { from: formatDate(from), to: formatDate(to) }
}

/** 跨度是否超出契约上限（用于提交前拦截 + 页面提示） */
export function isAccessLogRangeTooWide(range: AccessLogRange): boolean {
  return rangeDays(range) > ACCESS_LOG_MAX_RANGE_DAYS
}

/**
 * 契约的 `to` 是**排他上界**（2026-09-21 实测：`from=to=今天` → 0 条；
 * `to=明天` → 59 条）。页面按「用户选的闭区间」发请求，所以这里统一
 * `to = 选中结束日 + 1 天`，查询窗口正好等于选中的自然日。
 *
 * 注意与 `/admin/analytics/*` 口径不同（那边 `from`/`to` 是闭区间）——
 * 后端两处日期语义不一致，已在总账记账。
 *
 * 上限按「日期差 ≤ 7 天」判（实测 7 天差 OK、19 天 422），因此用户最多能选 7 个自然日：
 * 选 7 天 → 请求差 7 天，仍在限内。
 */
export function exclusiveEndDate(inclusiveTo: string): string {
  const d = new Date(`${inclusiveTo}T00:00:00`)
  if (Number.isNaN(d.getTime())) return inclusiveTo
  d.setDate(d.getDate() + 1)
  return formatDate(d)
}

export type AccessLogQuery = {
  page?: number
  limit?: number
  method?: string
  statusCode?: number | string
  /** 1=只看后台请求 0=只看前台请求，空=全部 */
  isAdmin?: number | ''
  range?: AccessLogRange
}

export type AccessLogPage = {
  list: AccessLogItem[]
  total: number
  page: number
  limit: number
}

export async function fetchAccessLogList(query: AccessLogQuery = {}): Promise<AccessLogPage> {
  const data = (await adminAccessLogList({
    page: query.page ?? 1,
    per_page: query.limit ?? 20,
    method: query.method || undefined,
    status_code: query.statusCode === '' || query.statusCode === undefined ? undefined : Number(query.statusCode),
    is_admin: query.isAdmin === '' || query.isAdmin === undefined ? undefined : (Number(query.isAdmin) as 0 | 1),
    from: query.range?.from,
    to: query.range ? exclusiveEndDate(query.range.to) : undefined,
  })) as unknown as { items?: AccessLogItem[]; pagination?: { total?: number; page?: number; per_page?: number } }
  return {
    list: data.items || [],
    total: data.pagination?.total ?? 0,
    page: data.pagination?.page ?? query.page ?? 1,
    limit: data.pagination?.per_page ?? query.limit ?? 20,
  }
}
