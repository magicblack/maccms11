/**
 * 页面缓存预热（v11 `admin-page-cache` 标签，阶段 18U「静态生成」）。
 *
 * 交付形态是**缓存预热**（把页型对应的页面先算好塞进页面缓存），不是 v10 那种
 * 落盘 HTML。三个端点：触发 → 任务列表 → 任务详情（异步，要轮询）。
 *
 * 触发前置：`config.static.enabled=false` 时服务端直接 422 `static_disabled`，
 * 前端要把它当「功能被站长关了」提示，而不是错误弹窗。
 *
 * 本模块只放枚举、取值与数据获取，**不放展示文案**。
 */
import type { StaticWarmTask } from '@/api/generated/models/staticWarmTask'
import type { Pagination } from '@/api/generated/models/pagination'
import type { V11Data } from '@/api/generated/helpers'
import {
  adminPageCacheWarmCreate,
  adminPageCacheWarmList,
  adminPageCacheWarmShow,
} from '@/api/generated/endpoints/admin-page-cache'

export type { StaticWarmTask }

/** 可预热的页型（契约 enum，顺序即前端展示顺序） */
export const PAGE_CACHE_WARM_TYPES = [
  'home',
  'type',
  'vod',
  'art',
  'manga',
  'actor',
  'role',
  'topic',
  'website',
  'live',
] as const

export type PageCacheWarmType = (typeof PAGE_CACHE_WARM_TYPES)[number]

export function isWarmBusy(status: string | undefined | null): boolean {
  return status === 'queued' || status === 'running'
}

/** 站点范围：`0` 代表默认站点，其余是 `site.id`；缺省（undefined）＝全部站点 */
export type WarmSiteScope = { siteIds?: number[] }

export async function startPageCacheWarm(payload: {
  pageTypes: PageCacheWarmType[]
  forceRefresh?: boolean
} & WarmSiteScope): Promise<StaticWarmTask> {
  return (await adminPageCacheWarmCreate({
    page_types: payload.pageTypes,
    ...(payload.forceRefresh === undefined ? {} : { force_refresh: payload.forceRefresh }),
    ...(payload.siteIds === undefined || payload.siteIds.length === 0 ? {} : { site_ids: payload.siteIds }),
  })) as unknown as StaticWarmTask
}

/** 任务行上的站点范围（登记时快照；`null` = 全部站点，含改造前的旧行） */
export function warmSiteIdsOf(task: StaticWarmTask | null): number[] | null {
  const raw = task?.site_ids
  return Array.isArray(raw) ? raw : null
}

/** 任务卡上的站点范围文案辅助：`null` → 全部站点 */
export function warmSiteScopeLabel(task: StaticWarmTask | null, allLabel: string, defaultLabel: string): string {
  const ids = warmSiteIdsOf(task)
  if (ids === null) return allLabel
  if (ids.length === 0) return allLabel
  return ids.map((id) => (id === 0 ? defaultLabel : `#${id}`)).join('、')
}

export async function fetchWarmTasks(params?: { page?: number; per_page?: number }): Promise<{
  items: StaticWarmTask[]
  pagination: Pagination
}> {
  const data = (await adminPageCacheWarmList(params)) as unknown as V11Data<{
    items?: StaticWarmTask[]
    pagination?: Pagination
  }>
  return {
    items: Array.isArray(data?.items) ? data.items : [],
    pagination: data?.pagination ?? { page: 1, per_page: 20, total: 0, total_pages: 1 },
  }
}

export async function fetchWarmTask(id: number): Promise<StaticWarmTask> {
  return (await adminPageCacheWarmShow(id)) as unknown as StaticWarmTask
}
