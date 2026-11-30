/**
 * 搜索关键词日志（v11 `GET /admin/search-logs`）与刷新热词（`POST /admin/search-logs/refresh-hot`）
 */
import { http } from '@/adapters/http'
import { tr } from '@/api/i18nLabels'

export type SearchLogRow = {
  id: number
  user_id: number
  mid: number
  keyword: string
  lang: string
  created_at: string | null
}

export type SearchLogListResult = {
  list: SearchLogRow[]
  total: number
  page: number
  limit: number
}

const MID_LABEL: Record<number, string> = {
  get 0() { return tr('api.common.mod.all') },
  get 1() { return tr('api.common.mod.vod') },
  get 2() { return tr('api.common.mod.art') },
  get 12() { return tr('api.common.mod.manga') },
}

export function searchLogMidLabel(mid: number): string {
  return MID_LABEL[mid] ?? String(mid)
}

export function fetchSearchLogList(params: {
  page?: number
  limit?: number
  keyword?: string
  mid?: number | string
}) {
  const query: Record<string, string | number> = {
    page: params.page ?? 1,
    per_page: params.limit ?? 20,
  }
  const kw = String(params.keyword || '').trim()
  if (kw) query.keyword = kw
  const mid = params.mid
  if (mid !== undefined && mid !== '' && mid !== null) {
    query.mid = Number(mid)
  }
  return http
    .get<{
      items: SearchLogRow[]
      pagination: { page: number; per_page: number; total: number }
    }>('/admin/search-logs', { params: query })
    .then((data) => ({
      list: data.items || [],
      total: data.pagination?.total ?? 0,
      page: data.pagination?.page ?? 1,
      limit: data.pagination?.per_page ?? 20,
    }))
}

export type SearchHotRefreshResult = {
  locked: boolean
  batches: number
  rows: number
  aborted: boolean
}

/** 刷新热词：同步把搜索词缓冲刷进库（需要 search_log.refresh 权限） */
export function refreshSearchHot() {
  return http.post<SearchHotRefreshResult>('/admin/search-logs/refresh-hot')
}
