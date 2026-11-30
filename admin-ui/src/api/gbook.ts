/**
 * 留言模块 API（v11 `/admin/gbook`）
 */
import type { GbookAdmin } from '@/api/generated/models/gbookAdmin'
import {
  adminGbookApprove,
  adminGbookDelete,
  adminGbookList,
  adminGbookReject,
  adminGbookShow,
  adminGbookUpdate,
} from '@/api/generated/endpoints/admin-gbook'
import {
  isoToUnix,
  mapPagination,
  normalizeIds,
} from '@/api/socialCommon'
import { tr } from '@/api/i18nLabels'

export type GbookRow = {
  gbook_id: number
  gbook_rid: number | string
  gbook_status: number | string
  gbook_name: string
  gbook_content: string
  gbook_reply: string
  gbook_time: number | string
  gbook_reply_time: number | string
  gbook_ip: number | string
  user_id?: number | string
  /** 留言会员当前的登录账号，游客或会员已删除时为空串；`gbook_name` 是署名快照。 */
  user_name?: string
}

export type GbookListResult = {
  list: GbookRow[]
  total: number
  page: number
  limit: number
  title?: string
}

export type GbookInfoResult = {
  info: Partial<GbookRow>
  title?: string
}

export const GBOOK_STATUS_OPTIONS = [
  { get label() { return tr('api.common.audit.pending') }, value: '0' },
  { get label() { return tr('api.common.audit.done') }, value: '1' },
]

export const GBOOK_REPLY_OPTIONS = [
  { get label() { return tr('api.gbook.unreplied') }, value: '1' },
  { get label() { return tr('api.gbook.replied') }, value: '2' },
]

export const GBOOK_TYPE_OPTIONS = [
  { get label() { return tr('api.gbook.message') }, value: '1' },
  { get label() { return tr('api.gbook.report') }, value: '2' },
]

/* v11 OpenAPI ↔ UI */

// 生成的 models 未随契约重生成（orval 在 main 上失败），`user_name`在这里补上类型。
function mapV11Gbook(item: GbookAdmin & { user_name?: string }): GbookRow {
  const row: GbookRow = {
    gbook_id: item.id,
    gbook_rid: item.rid,
    gbook_status: item.status,
    gbook_name: item.name || '',
    gbook_content: item.content || '',
    gbook_reply: item.reply || '',
    gbook_time: isoToUnix(item.created_at),
    gbook_reply_time: isoToUnix(item.replied_at as string | null | undefined),
    gbook_ip: item.ip || '',
    user_id: item.user_id,
    user_name: item.user_name || '',
  }
  return row
}

export function genreLabel(rid: number | string) {
  return Number(rid) > 0 ? tr('api.gbook.report') : tr('api.gbook.message')
}

export async function fetchGbookList(params: {
  page?: number
  limit?: number
  status?: string
  type?: string
  reply?: string
  wd?: string
  uid?: string
}) {
  const page = params.page ?? 1
  const limit = params.limit ?? 20
  const query: Record<string, string | number> = { page, per_page: limit }
  if (params.status !== undefined && params.status !== '') query.status = Number(params.status)
  const keyword = String(params.wd || '').trim()
  if (keyword) query.keyword = keyword
  const uid = Number(params.uid || 0)
  if (uid > 0) query.user_id = uid
  // ：留言/举报与回复状态由服务端在库内筛选，total 即筛选后的总数。
  if (params.type === '1' || params.type === '2') query.type = Number(params.type)
  if (params.reply === '1') query.replied = 0
  else if (params.reply === '2') query.replied = 1

  const data = (await adminGbookList(query)) as unknown as { items?: GbookAdmin[]; pagination?: { page?: number; per_page?: number; total?: number; total_pages?: number } }
  const list = (data.items || []).map(mapV11Gbook)
  const { page: respPage, limit: respLimit, total } = mapPagination(data, page, limit)
  return {
    list,
    total,
    page: respPage,
    limit: respLimit,
  } satisfies GbookListResult
}

export async function fetchGbookInfo(id: number | string) {
  const item = (await adminGbookShow(Number(id))) as unknown as GbookAdmin
  return { info: mapV11Gbook(item) } satisfies GbookInfoResult
}

/** 保存正文与回复（`PUT /admin/gbook/{id}`）；回复可留空（清空回复，回复时间不变，照 v10）。 */
export async function saveGbook(payload: { gbook_id: number; gbook_content: string; gbook_reply: string }) {
  if (!payload.gbook_id) throw new Error('missing gbook id')
  await adminGbookUpdate(payload.gbook_id, { content: payload.gbook_content, reply: payload.gbook_reply })
  return null
}

export async function deleteGbooks(ids: Array<number | string> | string, all = false) {
  if (all) {
    // ：一次 `{all: true}` 整表清空（v10 `all=1`），不再分页取 id 删除。
    await adminGbookDelete({ all: true })
    return null
  }
  const normalized = normalizeIds(ids)
  if (!normalized.length) return null
  await adminGbookDelete({ ids: normalized })
  return null
}

export async function patchGbookStatus(ids: Array<number | string> | string, status: '0' | '1') {
  const normalized = normalizeIds(ids)
  if (!normalized.length) return null
  if (status === '1') {
    await adminGbookApprove({ ids: normalized })
  } else {
    await adminGbookReject({ ids: normalized })
  }
  return null
}
