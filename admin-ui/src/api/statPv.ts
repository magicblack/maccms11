/**
 * PV 埋点明细（v11 `admin-stat-pv` 标签，）：`GET /admin/stat-pv`。
 *
 * 相对 `admin-analytics`「不扫明细」的明确只读例外，直接扫 `stat_pv` 原始
 * 明细表，因此强制带时间窗：`from`/`to`（`YYYY-MM-DD`，闭区间）必须成对，
 * 都缺省时默认「今日」（站点时区日界），跨度 ≤ 31 天（超了 422）。默认
 * `id DESC`。本模块只放取值与数据获取，**不放展示文案**——文案走
 * `views.stat_pv.*` 九语词条。
 */
import type { StatPvAdmin } from '@/api/generated/models/statPvAdmin'
import type { V11Data } from '@/api/generated/helpers'
import { adminStatPvIndex } from '@/api/generated/endpoints/admin-stat-pv'

export type StatPvRow = StatPvAdmin

/** 契约硬上限：`from`/`to` 跨度 ≤ 31 天（超了 422，拒绝式） */
export const STAT_PV_MAX_RANGE_DAYS = 31

export type StatPvRange = { from: string; to: string }

export type StatPvQuery = {
  page?: number
  limit?: number
  /** 会员 ID，0 = 游客，空 = 不筛 */
  userId?: number | string
  /** 匿名访客标识，空 = 不筛 */
  visitorId?: string
  /** 前台自报路由标识，空 = 不筛 */
  route?: string
  /** 按 `created_at` 的闭区间起止（`YYYY-MM-DD`），**必须成对**，缺省 = 今日 */
  from?: string
  to?: string
}

export type StatPvPage = {
  list: StatPvRow[]
  total: number
  page: number
  limit: number
}

/** `YYYY-MM-DD`（本地时区，不用 toISOString 免得跨时区偏一天） */
export function formatDate(d: Date): string {
  const pad = (n: number) => String(n).padStart(2, '0')
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`
}

/** 默认「今日」单日窗（站点时区日界） */
export function defaultStatPvRange(): StatPvRange {
  const today = formatDate(new Date())
  return { from: today, to: today }
}

/** 区间天数（含首尾）；用于提交前自检跨度，避免拿 422 当校验 */
export function statPvRangeDays(range: StatPvRange): number {
  const from = new Date(`${range.from}T00:00:00`)
  const to = new Date(`${range.to}T00:00:00`)
  if (Number.isNaN(from.getTime()) || Number.isNaN(to.getTime())) return 0
  return Math.round((to.getTime() - from.getTime()) / 86400000) + 1
}

/**
 * 非负整数筛选值 → 数字；空/非数字 → undefined（即不下发该键）。
 * 注意：空串必须走 undefined，不能用 `Number('') === 0` 把空筛选误变成
 * `user_id=0`。只有显式输入 0 才筛选游客。
 */
function nonNegativeInt(value: number | string | undefined): number | undefined {
  const s = String(value ?? '').trim()
  if (s === '') return undefined
  const n = Number(s)
  return Number.isFinite(n) && n >= 0 ? Math.trunc(n) : undefined
}

export async function fetchStatPvList(query: StatPvQuery = {}): Promise<StatPvPage> {
  const page = query.page ?? 1
  const limit = Math.min(Math.max(1, query.limit ?? 20), 100)
  const data = (await adminStatPvIndex({
    from: query.from || undefined,
    to: query.to || undefined,
    user_id: nonNegativeInt(query.userId),
    visitor_id: query.visitorId || undefined,
    route: query.route || undefined,
    page,
    per_page: limit,
  })) as unknown as V11Data<{ items?: StatPvRow[]; pagination?: { page?: number; per_page?: number; total?: number } }>
  return {
    list: data.items || [],
    total: data.pagination?.total ?? 0,
    page: data.pagination?.page ?? page,
    limit: data.pagination?.per_page ?? limit,
  }
}
