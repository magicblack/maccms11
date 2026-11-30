/**
 * 动态流（v11 `GET/DELETE /admin/feed`）
 */
import { adminFeedBatchDelete, adminFeedList } from '@/api/generated/endpoints/admin-feed'
import type { DynamicAdmin } from '@/api/generated/models/dynamicAdmin'
import { isoToUnix, mapPagination } from '@/api/socialCommon'
import { tr } from '@/api/i18nLabels'

export type FeedRow = {
  feed_id: number
  user_id: number
  user_name: string
  user_portrait: string
  type: string
  mid: number
  rid: number
  pid: number
  text: string
  created_at: number
}

export type FeedListResult = {
  list: FeedRow[]
  total: number
  page: number
  limit: number
}

export const FEED_TYPE_OPTIONS = [
  { get label() { return tr('api.feed.fav') }, value: 'fav' },
  { get label() { return tr('api.feed.comment') }, value: 'comment' },
  { get label() { return tr('api.feed.reply') }, value: 'reply' },
  { get label() { return tr('api.feed.follow') }, value: 'follow' },
  { get label() { return tr('api.feed.share') }, value: 'share' },
  { get label() { return tr('api.feed.danmaku') }, value: 'danmaku' },
  { get label() { return tr('api.feed.chat') }, value: 'chat' },
]

const FEED_BATCH_DELETE_MAX = 1000

function mapV11Feed(item: DynamicAdmin): FeedRow {
  return {
    feed_id: item.id,
    user_id: item.user_id,
    user_name: item.user_name || '',
    user_portrait: item.user_portrait || '',
    type: item.type,
    mid: item.mid,
    rid: item.rid,
    pid: item.pid,
    text: item.text || '',
    created_at: isoToUnix(item.created_at),
  }
}

export function feedTypeLabel(type: string) {
  return FEED_TYPE_OPTIONS.find((o) => o.value === type)?.label || type
}

export async function fetchFeedList(params: {
  page?: number
  limit?: number
  user_id?: string
  type?: string
  mid?: string
  rid?: string
}) {
  const page = params.page ?? 1
  const limit = params.limit ?? 20
  const query: Record<string, number | string> = { page, per_page: limit }
  if (params.user_id) query.user_id = Number(params.user_id)
  if (params.type) query.type = params.type
  if (params.mid !== undefined && params.mid !== '') query.mid = Number(params.mid)
  if (params.rid) query.rid = Number(params.rid)
  const data = (await adminFeedList(query)) as unknown as {
    items?: unknown[]
    pagination?: { page?: number; per_page?: number; total?: number; total_pages?: number }
  }
  const { page: respPage, limit: respLimit, total } = mapPagination(data, page, limit)
  return {
    list: (data.items || []).map(mapV11Feed),
    total,
    page: respPage,
    limit: respLimit,
  } satisfies FeedListResult
}

export function normalizeFeedIds(ids: Array<number | string>): number[] {
  const out: number[] = []
  for (const raw of ids) {
    const n = Math.trunc(Number(raw))
    if (!Number.isFinite(n) || n <= 0) continue
    if (!out.includes(n)) out.push(n)
  }
  return out.slice(0, FEED_BATCH_DELETE_MAX)
}

/** 批量物理删除动态记录（body `ids`）；返回实际删除条数 */
export async function deleteFeeds(ids: Array<number | string>): Promise<{ deleted: number }> {
  const normalized = normalizeFeedIds(ids)
  if (!normalized.length) return { deleted: 0 }
  const data = (await adminFeedBatchDelete({ ids: normalized })) as unknown as { deleted?: number }
  return { deleted: Number(data?.deleted ?? 0) }
}

/** 清空全部动态（DELETE /admin/feed {all: true}，，v10 `Dynamics::del()` 的 `all=1`） */
export async function clearFeeds(): Promise<{ deleted: number }> {
  const data = (await adminFeedBatchDelete({ all: true })) as unknown as { deleted?: number }
  return { deleted: Number(data?.deleted ?? 0) }
}
