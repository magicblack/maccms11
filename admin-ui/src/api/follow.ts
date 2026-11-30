/**
 * 关注关系（v11 `GET/DELETE /admin/follows`）
 */
import {
  adminFollowBatchDelete,
  adminFollowList,
  adminFollowSetStatus,
} from '@/api/generated/endpoints/admin-follow'
import type { FollowAdmin } from '@/api/generated/models/followAdmin'
import { isoToUnix, mapPagination } from '@/api/socialCommon'

export type FollowRow = {
  follow_id: string
  user_id: number
  user_name: string
  user_portrait: string
  follow_uid: number
  follow_user_name: string
  follow_portrait: string
  status: number
  mutual: boolean
  created_at: number
}

export type FollowListResult = {
  list: FollowRow[]
  total: number
  page: number
  limit: number
}

export type FollowPair = { user_id: number; follow_uid: number }

const FOLLOW_BATCH_DELETE_MAX = 1000

function mapV11Follow(item: FollowAdmin): FollowRow {
  return {
    follow_id: `${item.user_id}-${item.follow_uid}`,
    user_id: item.user_id,
    user_name: item.user_name || '',
    user_portrait: item.user_portrait || '',
    follow_uid: item.follow_uid,
    follow_user_name: item.follow_user_name || '',
    follow_portrait: item.follow_portrait || '',
    status: item.status,
    mutual: Boolean(item.mutual),
    created_at: isoToUnix(item.created_at),
  }
}

export async function fetchFollowList(params: {
  page?: number
  limit?: number
  user_id?: string
  follow_uid?: string
  status?: string
  mutual?: string
}) {
  const page = params.page ?? 1
  const limit = params.limit ?? 20
  const query: Record<string, number> = { page, per_page: limit }
  if (params.user_id) query.user_id = Number(params.user_id)
  if (params.follow_uid) query.follow_uid = Number(params.follow_uid)
  if (params.status !== undefined && params.status !== '') query.status = Number(params.status)
  if (params.mutual === '0' || params.mutual === '1') query.mutual = Number(params.mutual)
  const data = (await adminFollowList(query)) as unknown as {
    items?: unknown[]
    pagination?: { page?: number; per_page?: number; total?: number; total_pages?: number }
  }
  const { page: respPage, limit: respLimit, total } = mapPagination(data, page, limit)
  return {
    list: (data.items || []).map(mapV11Follow),
    total,
    page: respPage,
    limit: respLimit,
  } satisfies FollowListResult
}

/** 复合主键对去重，上限与契约一致（1–1000） */
export function normalizeFollowPairs(pairs: FollowPair[]): FollowPair[] {
  const seen = new Set<string>()
  const out: FollowPair[] = []
  for (const p of pairs) {
    const userId = Math.trunc(Number(p.user_id))
    const followUid = Math.trunc(Number(p.follow_uid))
    if (!Number.isFinite(userId) || userId <= 0) continue
    if (!Number.isFinite(followUid) || followUid <= 0) continue
    const key = `${userId}-${followUid}`
    if (seen.has(key)) continue
    seen.add(key)
    out.push({ user_id: userId, follow_uid: followUid })
    if (out.length >= FOLLOW_BATCH_DELETE_MAX) break
  }
  return out
}

/** 批量启停（PATCH /admin/follows/status：0=等同取关，1=恢复关注）；返回实际变化条数 */
export async function setFollowStatus(pairs: FollowPair[], status: 0 | 1): Promise<{ changed: number }> {
  const data = (await adminFollowSetStatus({ pairs, status })) as unknown as { changed?: number }
  return { changed: Number(data.changed) || 0 }
}

/** 批量物理删除关注记录（body `pairs`）；返回实际删除条数 */
export async function deleteFollows(pairs: FollowPair[]): Promise<{ deleted: number }> {
  const normalized = normalizeFollowPairs(pairs)
  if (!normalized.length) return { deleted: 0 }
  const data = (await adminFollowBatchDelete({ pairs: normalized })) as unknown as { deleted?: number }
  return { deleted: Number(data?.deleted ?? 0) }
}
