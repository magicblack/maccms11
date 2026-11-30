/**
 * 私信（v11 `GET /admin/pm`，只读）
 */
import { adminPmList } from '@/api/generated/endpoints/admin-pm'
import type { PmAdmin } from '@/api/generated/models/pmAdmin'
import { formatLegacyIp, isoToUnix, mapPagination } from '@/api/socialCommon'

export type PmRow = {
  pm_id: number
  from_uid: number
  from_name: string
  from_portrait: string
  to_uid: number
  to_name: string
  to_portrait: string
  content: string
  ip: string
  is_read: boolean
  status: number
  deleted_by_from: boolean
  deleted_by_to: boolean
  created_at: number
}

export type PmListResult = {
  list: PmRow[]
  total: number
  page: number
  limit: number
}

function mapV11Pm(item: PmAdmin): PmRow {
  return {
    pm_id: item.id,
    from_uid: item.from_uid,
    from_name: item.from_name || '',
    from_portrait: item.from_portrait || '',
    to_uid: item.to_uid,
    to_name: item.to_name || '',
    to_portrait: item.to_portrait || '',
    content: item.content || '',
    ip: formatLegacyIp(item.ip),
    is_read: Boolean(item.is_read),
    status: item.status,
    deleted_by_from: Boolean(item.deleted_by_from),
    deleted_by_to: Boolean(item.deleted_by_to),
    created_at: isoToUnix(item.created_at),
  }
}

export async function fetchPmList(params: {
  page?: number
  limit?: number
  from_uid?: string
  to_uid?: string
  is_read?: string
  status?: string
}) {
  const page = params.page ?? 1
  const limit = params.limit ?? 20
  const query: Record<string, number> = { page, per_page: limit }
  if (params.from_uid) query.from_uid = Number(params.from_uid)
  if (params.to_uid) query.to_uid = Number(params.to_uid)
  if (params.is_read === '0' || params.is_read === '1') query.is_read = Number(params.is_read)
  if (params.status !== undefined && params.status !== '') query.status = Number(params.status)
  const data = await adminPmList(query) as unknown as { items?: unknown[]; pagination?: { page?: number; per_page?: number; total?: number; total_pages?: number } }
  const { page: respPage, limit: respLimit, total } = mapPagination(data, page, limit)
  return {
    list: (data.items || []).map(mapV11Pm),
    total,
    page: respPage,
    limit: respLimit,
  } satisfies PmListResult
}
