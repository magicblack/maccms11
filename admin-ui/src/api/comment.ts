/**
 * 评论模块 API（v11 `/admin/comments`）
 */
import type { CommentAdmin } from '@/api/generated/models/commentAdmin'
import type { CommentAdminListItem } from '@/api/generated/models/commentAdminListItem'
import type { AdminCommentListParams } from '@/api/generated/models/adminCommentListParams'
import {
  adminCommentAudit,
  adminCommentBlock,
  adminCommentDelete,
  adminCommentList,
  adminCommentShow,
  adminCommentUpdate,
} from '@/api/generated/endpoints/admin-comment'
import {
  isoToUnix,
  mapPagination,
  mapReportFilter,
  normalizeIds,
} from '@/api/socialCommon'
import { tr } from '@/api/i18nLabels'

/** 所属内容；内容已不存在时为 `null`。 */
export type CommentTarget = { name: string; url: string }

export type CommentRow = {
  comment_id: number
  comment_mid: number | string
  comment_rid: number | string
  comment_pid?: number | string
  comment_name: string
  comment_content: string
  comment_time: number | string
  comment_ip: number | string
  comment_up: number | string
  comment_down: number | string
  comment_report: number | string
  comment_status: number | string
  user_id?: number | string
  /** 发表者当前的登录账号，游客或会员已删除时为空串；`comment_name` 是署名快照。 */
  user_name?: string
  target?: CommentTarget | null
}

export type CommentListResult = {
  list: CommentRow[]
  total: number
  page: number
  limit: number
  title?: string
}

export type CommentInfoResult = {
  info: Partial<CommentRow>
  title?: string
}

export const COMMENT_MID_OPTIONS = [
  { get label() { return tr('api.common.mod.vod') }, value: 1 },
  { get label() { return tr('api.common.mod.art') }, value: 2 },
  { get label() { return tr('api.common.mod.topic') }, value: 3 },
  { get label() { return tr('api.common.mod.actor') }, value: 8 },
  { get label() { return tr('api.common.mod.role') }, value: 9 },
  { get label() { return tr('api.common.mod.website') }, value: 11 },
]

export const COMMENT_STATUS_OPTIONS = [
  { get label() { return tr('api.common.audit.pending') }, value: '0' },
  { get label() { return tr('api.common.audit.done') }, value: '1' },
]

export const COMMENT_REPORT_OPTIONS = [
  { get label() { return tr('api.common.report.no') }, value: '1' },
  { get label() { return tr('api.common.report.yes') }, value: '2' },
]

const rowCache = new Map<number, CommentRow>()

/* v11 OpenAPI ↔ UI */

// 生成的 models 未随契约重生成（orval 在 main 上失败），`user_name`在这里补上类型。
function mapV11Comment(item: (CommentAdmin | CommentAdminListItem) & { user_name?: string }): CommentRow {
  const row: CommentRow = {
    comment_id: item.id,
    comment_mid: item.mid,
    comment_rid: item.rid,
    comment_pid: item.pid,
    comment_name: item.name || '',
    comment_content: item.content || '',
    comment_time: isoToUnix(item.created_at),
    comment_ip: item.ip || '',
    comment_up: item.up,
    comment_down: item.down,
    comment_report: item.report,
    comment_status: item.status,
    user_id: item.user_id,
    user_name: item.user_name || '',
    target: 'target' in item ? item.target : null,
  }
  rowCache.set(item.id, row)
  return row
}

export function midLabel(mid: number | string) {
  const n = Number(mid)
  return COMMENT_MID_OPTIONS.find((o) => o.value === n)?.label || String(mid)
}

export async function fetchCommentList(params: {
  page?: number
  limit?: number
  status?: string
  mid?: string
  report?: string
  wd?: string
  uid?: string
}) {
  const page = params.page ?? 1
  const limit = params.limit ?? 20
  const query: AdminCommentListParams = { page, per_page: limit }
  if (params.status !== undefined && params.status !== '') {
    query.status = Number(params.status) as AdminCommentListParams['status']
  }
  if (params.mid) query.mid = Number(params.mid) as AdminCommentListParams['mid']
  const report = mapReportFilter(params.report)
  if (report !== undefined) query.report = report
  // 关键词与会员维筛选都由服务端做（契约已支持），客户端不再过滤——
  // 否则分页 total 只能拿本页长度凑，翻页与总数都会错。
  const keyword = String(params.wd || '').trim()
  if (keyword) query.keyword = keyword
  const uid = Number(params.uid || 0)
  if (uid > 0) query.user_id = uid

  const data = await adminCommentList(query) as unknown as { items?: CommentAdminListItem[]; pagination?: { page?: number; per_page?: number; total?: number; total_pages?: number } }
  const list = (data.items || []).map(mapV11Comment)

  const { page: respPage, limit: respLimit, total } = mapPagination(data, page, limit)
  return {
    list,
    total,
    page: respPage,
    limit: respLimit,
  } satisfies CommentListResult
}

export async function fetchCommentInfo(id: number | string) {
  const numId = Number(id)
  const cached = rowCache.get(numId)
  if (cached) {
    return { info: { ...cached } } satisfies CommentInfoResult
  }
  const item = (await adminCommentShow(numId)) as unknown as CommentAdmin
  const info = mapV11Comment(item)
  rowCache.set(numId, info)
  return { info } satisfies CommentInfoResult
}

/** 编辑评论：PUT /admin/comments/{id}，可改 content/up/down */
export async function saveComment(payload: Record<string, unknown>) {
  const id = Number(payload.comment_id)
  const body: { content?: string; up?: number; down?: number } = {}
  if (payload.comment_content !== undefined) body.content = String(payload.comment_content)
  if (payload.comment_up !== undefined) body.up = Number(payload.comment_up) || 0
  if (payload.comment_down !== undefined) body.down = Number(payload.comment_down) || 0
  const item = (await adminCommentUpdate(id, body)) as unknown as CommentAdmin
  const info = mapV11Comment(item)
  rowCache.set(id, info)
  return null
}

export async function deleteComments(ids: Array<number | string> | string, all = false) {
  if (all) {
    // ：一次 `{all: true}` 整表清空（v10 `all=1`），不再分页取 id 删除。
    await adminCommentDelete({ all: true })
    rowCache.clear()
    return null
  }
  const normalized = normalizeIds(ids)
  if (!normalized.length) return null
  await adminCommentDelete({ ids: normalized })
  normalized.forEach((id) => rowCache.delete(id))
  return null
}

export async function patchCommentStatus(ids: Array<number | string> | string, status: '0' | '1') {
  const normalized = normalizeIds(ids)
  if (!normalized.length) return null
  if (status === '1') {
    await adminCommentAudit({ ids: normalized })
  } else {
    await adminCommentBlock({ ids: normalized })
  }
  return null
}
