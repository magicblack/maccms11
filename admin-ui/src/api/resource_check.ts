/**
 * 资源检测日志与启停。
 */
import { http } from '@/adapters/http'

export type ResourceCheckModule = 'vod' | 'art' | 'manga'
/** 日志涉及的模块：演员/角色/网址没有检测列，只写日志，不能查看状态或启停。 */
export type ResourceCheckLogModule = ResourceCheckModule | 'actor' | 'role' | 'website'
export type ResourceCheckKind =
  | 'summary'
  | 'fail'
  | 'partial'
  | 'disable'
  | 'admin_disable'
  | 'enable'
  | 'recollect'

export type ResourceCheckLogRow = {
  id: number
  time: number
  created_at: string
  module: ResourceCheckLogModule
  content_id: number
  name: string
  kind: ResourceCheckKind
  result: string
  msg: string
}

export type ResourceCheckMeta = {
  dates: string[]
  modules: ResourceCheckLogModule[]
  progress: string
}

export type ResourceCheckRecord = {
  id: number
  name: string
  status: number
  check_state: number
  check_reason: string
  check_time: number
}

type V11List = {
  items: ResourceCheckLogRow[]
  pagination: { page: number; per_page: number; total: number }
}

export async function fetchResourceCheckLogs(params: {
  page?: number
  per_page?: number
  date?: string
  module?: string
  kind?: string
  id?: number | string
  wd?: string
}): Promise<{ items: ResourceCheckLogRow[]; total: number }> {
  const data = (await http.get<V11List>('/admin/resource-check/logs', {
    params: {
      page: params.page ?? 1,
      per_page: params.per_page ?? 50,
      date: params.date,
      module: params.module || undefined,
      kind: params.kind || undefined,
      id: params.id ? Number(params.id) : undefined,
      wd: String(params.wd || '').trim() || undefined,
    },
  })) as unknown as V11List
  return { items: data.items || [], total: Number(data.pagination?.total || 0) }
}

export async function fetchResourceCheckMeta(): Promise<ResourceCheckMeta> {
  return (await http.get<ResourceCheckMeta>('/admin/resource-check/meta')) as unknown as ResourceCheckMeta
}

export async function fetchResourceCheckRecord(module: ResourceCheckModule, id: number): Promise<ResourceCheckRecord> {
  return (await http.get<ResourceCheckRecord>('/admin/resource-check/record', {
    params: { module, id },
  })) as unknown as ResourceCheckRecord
}

export async function enableResourceCheck(mid: 1 | 2 | 12, ids: number[], reason = ''): Promise<number> {
  const data = (await http.post<{ affected?: number }>('/admin/resource-check/enable', {
    mid,
    ids,
    ...(reason ? { reason } : {}),
  })) as unknown as { affected?: number }
  return Number(data?.affected || 0)
}

export async function disableResourceCheck(mid: 1 | 2 | 12, ids: number[], reason: string): Promise<number> {
  const data = (await http.post<{ affected?: number }>('/admin/resource-check/disable', {
    mid,
    ids,
    reason,
  })) as unknown as { affected?: number }
  return Number(data?.affected || 0)
}

export const RESOURCE_CHECK_MID = { vod: 1, art: 2, manga: 12 } as const

/** 有检测列（可查看状态 / 启停）的模块，照 v10 `in_array($module, ['vod','manga','art'])`。 */
export function isCheckableModule(m: string | undefined): m is ResourceCheckModule {
  return m !== undefined && Object.prototype.hasOwnProperty.call(RESOURCE_CHECK_MID, m)
}
