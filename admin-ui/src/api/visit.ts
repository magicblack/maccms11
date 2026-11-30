/**
 * 来路访问记录。
 */
import { http } from '@/adapters/http'

export type VisitRow = {
  id: number
  user_id: number
  ip: string
  referer: string
  created_at: string
  /** v10 listData 附加：会员 6，游客 11 */
  visit_mid: number
}

export type VisitQuery = {
  page?: number
  limit?: number
  userId?: number
  /** N 天前当日 0 点起，0 = 今天 */
  days?: number
  /** 来路前缀（http/https 都匹配） */
  referer?: string
}

export async function fetchVisitList(params: VisitQuery = {}) {
  const query: Record<string, string | number> = { page: params.page ?? 1, per_page: params.limit ?? 20 }
  if (params.userId) query.user_id = params.userId
  if (params.days != null) query.days = params.days
  if (params.referer?.trim()) query.referer = params.referer.trim()
  const data = await http.get<{ items: VisitRow[]; pagination: { page: number; per_page: number; total: number } }>(
    '/admin/visits',
    { params: query },
  )
  return { list: data.items ?? [], total: data.pagination?.total ?? 0 }
}

export async function deleteVisits(ids: number[]) {
  return http.delete<{ deleted: number }>('/admin/visits', { ids })
}

export async function clearVisits() {
  return http.delete<{ deleted: number }>('/admin/visits', { all: true })
}
