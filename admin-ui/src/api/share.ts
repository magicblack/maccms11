/**
 * 分享日志（v11 `GET /admin/share-logs`，只读）
 */
import { adminShareLogDelete, adminShareLogList } from '@/api/generated/endpoints/admin-share'
import type { ShareLogAdmin } from '@/api/generated/models/shareLogAdmin'
import { formatLegacyIp, isoToUnix, mapPagination } from '@/api/socialCommon'
import { tr } from '@/api/i18nLabels'

export type ShareRow = {
  share_id: number
  user_id: number
  user_name: string
  user_portrait: string
  mid: number
  rid: number
  platform: string
  ip: string
  share_date: string
  created_at: number
}

export type ShareListResult = {
  list: ShareRow[]
  total: number
  page: number
  limit: number
}

export const SHARE_MID_OPTIONS = [
  { get label() { return tr('api.common.mod.vod') }, value: 1 },
  { get label() { return tr('api.common.mod.art') }, value: 2 },
  { get label() { return tr('api.common.mod.manga') }, value: 12 },
]

function mapV11Share(item: ShareLogAdmin): ShareRow {
  return {
    share_id: item.id,
    user_id: item.user_id,
    user_name: item.user_name || '',
    user_portrait: item.user_portrait || '',
    mid: item.mid,
    rid: item.rid,
    platform: item.platform || '',
    ip: formatLegacyIp(item.ip),
    share_date: item.share_date || '',
    created_at: isoToUnix(item.created_at),
  }
}

export async function fetchShareList(params: {
  page?: number
  limit?: number
  mid?: string
  rid?: string
  platform?: string
  user_id?: string
}) {
  const page = params.page ?? 1
  const limit = params.limit ?? 20
  const query: Record<string, number | string> = { page, per_page: limit }
  if (params.mid) query.mid = Number(params.mid)
  if (params.rid) query.rid = Number(params.rid)
  if (params.platform) query.platform = params.platform
  if (params.user_id) query.user_id = Number(params.user_id)
  const data = await adminShareLogList(query) as unknown as { items?: unknown[]; pagination?: { page?: number; per_page?: number; total?: number; total_pages?: number } }
  const { page: respPage, limit: respLimit, total } = mapPagination(data, page, limit)
  return {
    list: (data.items || []).map(mapV11Share),
    total,
    page: respPage,
    limit: respLimit,
  } satisfies ShareListResult
}

/** 删除选中（DELETE /admin/share-logs {ids}，v10 `ShareLog::del()`） */
export async function deleteShares(ids: number[]): Promise<{ deleted: number }> {
  const data = (await adminShareLogDelete({ ids })) as unknown as { deleted?: number }
  return { deleted: Number(data?.deleted ?? 0) }
}

/** 按当前筛选清空（DELETE /admin/share-logs {all: true, ...筛选}；没有筛选即清空全部） */
export async function clearShares(filters: { mid?: string; rid?: string; platform?: string; user_id?: string }): Promise<{ deleted: number }> {
  const body: { all: true; mid?: number; rid?: number; platform?: string; user_id?: number } = { all: true }
  if (filters.mid) body.mid = Number(filters.mid)
  if (filters.rid) body.rid = Number(filters.rid)
  if (filters.platform) body.platform = filters.platform
  if (filters.user_id) body.user_id = Number(filters.user_id)
  const data = (await adminShareLogDelete(body as Parameters<typeof adminShareLogDelete>[0])) as unknown as { deleted?: number }
  return { deleted: Number(data?.deleted ?? 0) }
}
