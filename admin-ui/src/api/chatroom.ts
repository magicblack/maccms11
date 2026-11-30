/**
 * 聊天室模块 API（v11 `/admin/chatroom/messages`）
 */
import type { ChatMessageAdmin } from '@/api/generated/models/chatMessageAdmin'
import type { ChatroomMuteRequest } from '@/api/generated/models/chatroomMuteRequest'
import type { ChatroomMuteResponse } from '@/api/generated/models/chatroomMuteResponse'
import type { ChatroomUnmuteResponse } from '@/api/generated/models/chatroomUnmuteResponse'
import type { V11Data } from '@/api/generated/helpers'
import {
  adminChatroomAudit,
  adminChatroomBlock,
  adminChatroomDelete,
  adminChatroomList,
  adminChatroomMute,
  adminChatroomUnmute,
} from '@/api/generated/endpoints/admin-chatroom'
import {
  isoToUnix,
  mapPagination,
  mapReportFilter,
  normalizeIds,
} from '@/api/socialCommon'
import { tr } from '@/api/i18nLabels'

export type ChatroomRow = {
  chat_id: number
  vod_id: number | string
  user_id?: number | string
  user_name: string
  chat_content: string
  chat_time: number | string
  chat_ip: number | string
  chat_report: number | string
  chat_status: number | string
}

export type ChatroomListResult = {
  list: ChatroomRow[]
  total: number
  page: number
  limit: number
  title?: string
}

export const CHATROOM_STATUS_OPTIONS = [
  { get label() { return tr('api.common.status.disabled') }, value: '0' },
  { get label() { return tr('api.common.status.normal') }, value: '1' },
]

export const CHATROOM_REPORT_OPTIONS = [
  { get label() { return tr('api.common.report.no') }, value: '1' },
  { get label() { return tr('api.common.report.yes') }, value: '2' },
]

/* v11 OpenAPI ↔ UI */

function mapV11Chat(item: ChatMessageAdmin): ChatroomRow {
  return {
    chat_id: item.id,
    vod_id: item.vod_id,
    user_id: item.user_id,
    user_name: item.user_name || '',
    chat_content: item.content || '',
    chat_time: isoToUnix(item.created_at),
    chat_ip: item.ip || '',
    chat_report: item.report,
    chat_status: item.status,
  }
}

export async function fetchChatroomList(params: {
  page?: number
  limit?: number
  status?: string
  report?: string
  vod_id?: string
  uid?: string
  wd?: string
}) {
  const page = params.page ?? 1
  const limit = params.limit ?? 20
  const query: Record<string, string | number> = { page, per_page: limit }
  if (params.status !== undefined && params.status !== '') query.status = Number(params.status)
  const report = mapReportFilter(params.report)
  if (report !== undefined) query.report = report
  if (params.vod_id) query.vod_id = Number(params.vod_id)
  const keyword = String(params.wd || '').trim()
  if (keyword) query.keyword = keyword

  const uid = Number(params.uid || 0)
  if (uid > 0) query.user_id = uid

  const data = (await adminChatroomList(query)) as unknown as V11Data<{
    items: ChatMessageAdmin[]
    pagination: { page: number; per_page: number; total: number; total_pages?: number }
  }>
  const list = (data.items || []).map(mapV11Chat)

  const { page: respPage, limit: respLimit, total } = mapPagination(data, page, limit)
  return {
    list,
    total,
    page: respPage,
    limit: respLimit,
  } satisfies ChatroomListResult
}

export async function deleteChatrooms(ids: Array<number | string> | string, all = false) {
  if (all) {
    // ：一次 `{all: true}` 整表清空（v10 `all=1`），不再分页取 id 删除。
    await adminChatroomDelete({ all: true })
    return null
  }
  const normalized = normalizeIds(ids)
  if (!normalized.length) return null
  await adminChatroomDelete({ ids: normalized })
  return null
}

export async function patchChatroomStatus(ids: Array<number | string> | string, status: '0' | '1') {
  const normalized = normalizeIds(ids)
  if (!normalized.length) return null
  if (status === '1') {
    await adminChatroomAudit({ ids: normalized })
  } else {
    await adminChatroomBlock({ ids: normalized })
  }
  return null
}

/**
 * 禁言会员（`POST /admin/chatroom/mute`）。权威状态是 Valkey 带 TTL 的 key，
 * 到期自动失效；`chat_mute` 表只是审计台账。
 *
 * `minutes` 省略时**不提交该键**，由服务端取 `config.chatroom.mute_default_minutes`
 * （契约里 `minutes` 的 `minimum` 是 1，提交 0 会被 422 拒掉）。
 */
export async function muteChatroomUser(userId: number, minutes?: number) {
  const body: ChatroomMuteRequest = { user_id: userId }
  if (minutes !== undefined) body.minutes = minutes
  return (await adminChatroomMute(body)) as unknown as V11Data<ChatroomMuteResponse>
}

/**
 * 手动解禁（`DELETE /admin/chatroom/mutes/{userId}`）：删 Valkey key，立即生效，
 * 不必等 TTL 自然过期。对当前并未被禁言的会员调用同样 200（幂等）。
 */
export async function unmuteChatroomUser(userId: number) {
  return (await adminChatroomUnmute(userId)) as unknown as V11Data<ChatroomUnmuteResponse>
}
