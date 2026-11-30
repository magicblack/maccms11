/**
 * 仪表板聚合数据（v11 `GET /admin/dashboard/summary`，阶段 12B「仪表板」）。
 *
 * 服务端只读缓存快照，真正的计算由定时命令完成，所以有两个「不确定」维度，
 * 展示时必须分开处理：
 * - `stale` —— 读到的是上一次算出来的值，不保证新鲜；
 * - 某项 `available=false` —— 该项**从未统计成功过**，此时 `value` 是 `null`。
 *   契约明确要求不能把 null 渲染成 0（会把「还没统计」误读成「站点是空的」）。
 */
import { http } from '@/adapters/http'
import { adminDashboardTrends } from '@/api/generated/endpoints/admin-dashboard'
import type { DashboardTrends } from '@/api/generated/models/dashboardTrends'
import { tr } from '@/api/i18nLabels'

export type { DashboardTrends }

/** 带可用性标记的指标：`available=false` 时 `value` 必为 `null` */
export type DashboardMetric = {
  value: number | null
  available: boolean
}

export type DashboardContentCounts = {
  vod: DashboardMetric
  art: DashboardMetric
  manga: DashboardMetric
  actor: DashboardMetric
  topic: DashboardMetric
}

export type DashboardMeili = {
  available: boolean
  enabled?: boolean
  index_uid?: string | null
  health?: { ok: boolean; message?: string | null } | null
  stats?: { number_of_documents?: number | null; is_indexing?: boolean } | null
  orphan_index_count?: number | null
  reindexing?: boolean
}

export type DashboardObjectStorage = {
  available: boolean
  object_count: number | null
  bytes: number | null
  approximate?: boolean
}

export type DashboardSummary = {
  generated_at: string | null
  stale: boolean
  content_counts: DashboardContentCounts
  member: {
    total: DashboardMetric
    new_today: DashboardMetric
  }
  queue_backlog: {
    available: boolean
    /**
     * 形状是 `{ 连接名: { 队列名: 积压数 } }`，两层都是服务端现场发现的，
     * 契约只保证「对象」，不保证 key 穷举。**注意空值**：PHP 空关联数组
     * 序列化成 JSON 是 `[]` 不是 `{}`（实测 `{"redis":[],"db":[]}`），
     * 所以每一项既可能是对象也可能是空数组。
     */
    connections: Record<string, Record<string, number> | unknown[]> | null
  }
  collect_running: DashboardMetric
  meili: DashboardMeili
  object_storage: DashboardObjectStorage
}

/** 内容计数项的顺序与文案（与后台各列表默认口径一致：不含回收站） */
export const DASHBOARD_CONTENT_ITEMS = [
  { key: 'vod', get label() { return tr('api.common.mod.vod') } },
  { key: 'art', get label() { return tr('api.common.mod.art') } },
  { key: 'manga', get label() { return tr('api.common.mod.manga') } },
  { key: 'actor', get label() { return tr('api.common.mod.actor') } },
  { key: 'topic', get label() { return tr('api.common.mod.topic') } },
] as const

export type DashboardContentKey = (typeof DASHBOARD_CONTENT_ITEMS)[number]['key']

export async function fetchDashboardSummary(): Promise<DashboardSummary> {
  return (await http.get<DashboardSummary>('/admin/dashboard/summary')) as DashboardSummary
}

/** 欢迎页趋势聚合（`GET /admin/dashboard/trends`，与 summary 同一快照；各块独立 `available`） */
export async function fetchDashboardTrends(days = 7): Promise<DashboardTrends> {
  return (await adminDashboardTrends({ days })) as unknown as DashboardTrends
}

/** 未统计成功（或不可用）的指标一律返回 null，由调用方决定怎么显示 */
export function metricValue(metric?: DashboardMetric | null): number | null {
  if (!metric || !metric.available) return null
  return metric.value
}

/** 队列积压合计；无可用数据时返回 null（而不是 0） */
export function sumQueueBacklog(backlog?: DashboardSummary['queue_backlog'] | null): number | null {
  if (!backlog || !backlog.available || !backlog.connections) return null
  let total = 0
  for (const queues of Object.values(backlog.connections)) {
    if (!queues || typeof queues !== 'object') continue
    for (const count of Object.values(queues as Record<string, unknown>)) {
      const num = Number(count)
      if (Number.isFinite(num)) total += num
    }
  }
  return total
}

/** 字节数转可读单位；`approximate` 为真时调用方加「约」 */
export function formatBytes(bytes?: number | null): string | null {
  if (bytes === null || bytes === undefined || !Number.isFinite(bytes)) return null
  const units = ['B', 'KB', 'MB', 'GB', 'TB']
  let value = Number(bytes)
  let unit = 0
  while (value >= 1024 && unit < units.length - 1) {
    value /= 1024
    unit += 1
  }
  return `${unit === 0 ? value : Math.round(value * 100) / 100} ${units[unit]}`
}

/** 欢迎页卡片与访问、蜘蛛趋势 */
export type DashboardWelcome = {
  today_income: string
  visits: Array<{ date: string; uv: number }>
  spiders: { days: string[]; series: Record<string, number[]> }
  last_login: { at: string | null; ip: string }
}

/** `range` 缺省为近 7 天（含今天）；跨度 1–31 天 */
export async function fetchDashboardWelcome(range?: { from: string; to: string }): Promise<DashboardWelcome> {
  return http.get<DashboardWelcome>('/admin/dashboard/welcome', { params: range ? { from: range.from, to: range.to } : undefined })
}
