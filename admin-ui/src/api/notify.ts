/**
 * 站内通知（v11 `admin-notify` 标签，后端阶段 10 任务包 10A；/#811 照 v10 补齐）
 *
 * 契约：`docs/contracts/openapi.yaml`
 * - `GET    /admin/notifications`       列表（`user_id` / `type` / `is_read` / `keyword` / `page` / `per_page`）
 * - `POST   /admin/notifications`       发送（`user_id=0` 即广播，`type` 只能是 `announce`/`activity`，可带 `also_push`）
 * - `DELETE /admin/notifications`       批量删除 `{ids}` / 删除全部广播 `{all:true}`
 * - `PATCH  /admin/notifications/{id}`  设为（全站）已读 `{read}`
 * - `DELETE /admin/notifications/{id}`  单条删除（物理删除）
 *
 * 唯一 HTTP 入口为 `adapters/http`（经 Orval 生成的 `openapiMutator`）。
 *
 * `/* v11 OpenAPI ↔ UI *\/`
 * 本模块把 v11 `NotifyAdmin`（`id/type/title/link/is_read/created_at`）映射成页面使用的行结构。
 */
import { isoToUnix } from '@/api/contentCommon'
import {
  adminNotificationBatchDelete,
  adminNotificationCreate,
  adminNotificationList,
  adminNotificationUpdate,
} from '@/api/generated/endpoints/admin-notify'
import type { V11Data } from '@/api/generated/helpers'
import type { NotifyAdmin } from '@/api/generated/models/notifyAdmin'

/* v11 OpenAPI ↔ UI */

/**
 * 列表类型筛选：v10 后台 `notify/index` 的短名（后端按会员侧同一张别名表解析，见 `NotifyTypeRegistry::LIST_ALIASES`）。
 * `labelKey` 是 `views.notify.*` 的文案键。
 */
export const NOTIFY_FILTER_TYPES = [
  { value: 'announce', labelKey: 'typeAnnounce' },
  { value: 'system', labelKey: 'typeSystem' },
  { value: 'order', labelKey: 'typeOrder' },
  { value: 'vip', labelKey: 'typeVip' },
  { value: 'activity', labelKey: 'typeActivity' },
  { value: 'reply', labelKey: 'typeReply' },
]

/** 广播类型：v10 只允许公告 / 活动（`admin/controller/Notify.php:77`）。 */
export const BROADCAST_TYPES = [
  { value: 'announce', labelKey: 'typeAnnounce' },
  { value: 'activity', labelKey: 'typeActivity' },
]

/** 落库类型 → 文案键（列表里显示用；迁移保留原值的 v10 短名也在这里）。 */
export const NOTIFY_TYPE_LABEL_KEYS: Record<string, string> = {
  'system.broadcast': 'typeAnnounce',
  'system.activity': 'typeActivity',
  'comment.reply': 'commentReply',
  'comment.approved': 'commentApproved',
  'gbook.reply': 'gbookReply',
  'pm.new': 'privateMsg',
  'follow.new': 'followNew',
  'user.vip_expiring': 'typeVip',
  'trade.vip': 'typeVip',
  'trade.order': 'typeOrder',
  announce: 'typeAnnounce',
  system: 'typeSystem',
  order: 'typeOrder',
  vip: 'typeVip',
  activity: 'typeActivity',
  reply: 'typeReply',
}

export type NotifyRow = {
  notify_id: number
  notify_user_id: number
  notify_type: string
  notify_title: string
  notify_content: string
  notify_link: string
  /** unix 秒（对齐页面既有 `formatMacTime` 口径） */
  notify_time: number
  is_broadcast: boolean
  is_read: boolean
}

export type NotifyListResult = {
  list: NotifyRow[]
  total: number
  page: number
  limit: number
}

/** unix 秒 → 本地时间字符串（与旧 mac 页 `formatMacTime` 输出一致）。 */
export function formatNotifyTime(ts: number | string): string {
  const n = Number(ts)
  if (!n) return '—'
  const d = new Date(n * 1000)
  const pad = (v: number) => String(v).padStart(2, '0')
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}:${pad(d.getSeconds())}`
}

function v11NotifyToRow(item: NotifyAdmin): NotifyRow {
  return {
    notify_id: item.id,
    notify_user_id: item.user_id,
    notify_type: item.type,
    notify_title: item.title,
    notify_content: item.content,
    notify_link: item.link,
    notify_time: isoToUnix(item.created_at),
    is_broadcast: Boolean(item.is_broadcast),
    is_read: Boolean(item.is_read),
  }
}

/** 分页列表。本后台页只管理**全员广播**（`user_id=0`），与 v10 `notify/index` 一致；标题搜索在服务端做。 */
export async function fetchNotifyList(params: {
  page?: number
  limit?: number
  type?: string
  wd?: string
}): Promise<NotifyListResult> {
  const page = params.page ?? 1
  const limit = params.limit ?? 20
  const query: { user_id: number; page: number; per_page: number; type?: string; keyword?: string } = {
    user_id: 0,
    page,
    per_page: limit,
  }
  if (params.type) query.type = params.type
  const wd = (params.wd || '').trim()
  if (wd) query.keyword = wd

  const data = (await adminNotificationList(query)) as unknown as V11Data<{
    items: NotifyAdmin[]
    pagination?: { page?: number; per_page?: number; total?: number }
  }>

  const list = (data.items || []).map(v11NotifyToRow)

  return {
    list,
    total: data.pagination?.total ?? list.length,
    page: data.pagination?.page ?? page,
    limit: data.pagination?.per_page ?? limit,
  }
}

/** 发送广播（`user_id=0`）。`type` 为 `announce` / `activity`。 */
export async function broadcastNotify(payload: {
  type: string
  title: string
  content: string
  link?: string
  alsoPush?: boolean
}): Promise<number> {
  const data = (await adminNotificationCreate({
    user_id: 0,
    type: payload.type,
    title: payload.title,
    content: payload.content,
    link: payload.link ?? '',
    also_push: Boolean(payload.alsoPush),
  })) as unknown as V11Data<{ id: number }>

  return data.id
}

/** 按 id 批量删除，返回实际删除数。 */
export async function deleteNotifies(ids: Array<number | string>): Promise<number> {
  const list = ids.map(Number).filter((n) => Number.isInteger(n) && n > 0)
  if (!list.length) return 0
  const data = (await adminNotificationBatchDelete({ ids: list })) as unknown as V11Data<{ deleted: number }>
  return data.deleted ?? 0
}

/** 删除全部广播（定向通知不受影响）。 */
export async function clearAllNotifies(): Promise<number> {
  const data = (await adminNotificationBatchDelete({ all: true })) as unknown as V11Data<{ deleted: number }>
  return data.deleted ?? 0
}

/** 设为（全站）已读 / 未读。 */
export async function setNotifyRead(id: number, read: boolean): Promise<void> {
  await adminNotificationUpdate(id, { read: read ? 1 : 0 })
}
