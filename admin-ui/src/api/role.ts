/** 角色库 API（`/admin/roles`） */
import { http } from '@/adapters/http'
import { hitsRandomRange, isoToUnix, mapPicFilter, normalizeIds, withI18n, withUptime } from '@/api/contentCommon'
import { tr } from '@/api/i18nLabels'
import { roleWriteText } from '@/api/roleWriteText'

export type RoleRow = {
  role_id: number
  role_rid?: number | string
  role_name: string
  role_en?: string
  role_status: number | string
  role_level: number | string
  role_lock?: number | string
  role_pic?: string
  role_blurb?: string
  role_remarks?: string
  role_actor?: string
  role_hits?: number | string
  role_hits_month?: number | string
  role_hits_week?: number | string
  role_hits_day?: number | string
  role_time?: number
  vod_name?: string
  vod_link?: string | null
}

export type RoleListResult = {
  list: RoleRow[]
  total: number
  page: number
  limit: number
  title?: string
}

export type RoleInfoResult = {
  info: Partial<RoleRow>
  vod?: { vod_id: number }
  title?: string
  /** 详情的 `i18n` 与默认语言正文（多语言页签用，；正文抽屉里不可编辑） */
  i18n?: unknown
  content?: string
}

export const ROLE_LEVEL_OPTIONS = [
  { get label() { return tr('api.common.level.select') }, value: 0 },
  { get label() { return tr('api.common.level.slide') }, value: 9 },
  { get label() { return tr('api.common.level.n', { n: 1 }) }, value: 1 },
  { get label() { return tr('api.common.level.n', { n: 2 }) }, value: 2 },
  { get label() { return tr('api.common.level.n', { n: 3 }) }, value: 3 },
  { get label() { return tr('api.common.level.n', { n: 4 }) }, value: 4 },
  { get label() { return tr('api.common.level.n', { n: 5 }) }, value: 5 },
  { get label() { return tr('api.common.level.n', { n: 6 }) }, value: 6 },
  { get label() { return tr('api.common.level.n', { n: 7 }) }, value: 7 },
  { get label() { return tr('api.common.level.n', { n: 8 }) }, value: 8 },
]

export const ROLE_STATUS_OPTIONS = [
  { get label() { return tr('api.common.audit.done') }, value: 1 },
  { get label() { return tr('api.common.audit.pending') }, value: 0 },
]

/** 与 v10 view_new/role/info.html 一致 */
export const ROLE_LOCK_OPTIONS = [
  { get label() { return tr('api.common.lock.unlocked') }, value: 0 },
  { get label() { return tr('api.common.lock.locked') }, value: 1 },
]

export const ROLE_PIC_OPTIONS = [
  { get label() { return tr('api.common.pic.none') }, value: '1' },
  { get label() { return tr('api.common.pic.remote') }, value: '2' },
  { get label() { return tr('api.common.pic.syncFailed') }, value: '3' },
]


/* v11 OpenAPI ↔ UI */

type V11RoleListItem = {
  id: number
  vod_id: number
  /** 所属影片名与前台详情链接 */
  vod_name?: string
  vod_link?: string | null
  actor_id: number
  actor_name: string
  name: string
  en: string
  status: number
  is_locked: number
  pic: string
  sort: number
  level: number
  hits: number
  updated_at: string | null
  recycled_at: string | null
}

type V11RoleDetail = V11RoleListItem & {
  remarks?: string
  content?: string
  color?: string
  tpl?: string
  jump_url?: string
  letter?: string
  made_at?: string | null
  hits_day?: number
  hits_week?: number
  hits_month?: number
  i18n?: Record<string, Record<string, string>>
}

type RoleWriteCache = {
  content: string
  remarks: string
  color: string
  tpl: string
  jump_url: string
  en: string
  letter: string
  sort: number
  made_at: string | null | undefined
  is_locked: number
  actor_id: number
}

const roleWriteCache = new Map<number, RoleWriteCache>()

function rememberRoleDetail(detail: V11RoleDetail) {
  roleWriteCache.set(detail.id, {
    content: detail.content || '',
    remarks: detail.remarks || '',
    color: detail.color || '',
    tpl: detail.tpl || '',
    jump_url: detail.jump_url || '',
    en: detail.en || '',
    letter: detail.letter || '',
    sort: detail.sort ?? 0,
    made_at: detail.made_at,
    is_locked: detail.is_locked ?? 0,
    actor_id: detail.actor_id ?? 0,
  })
}

export function v11RoleListItemToRow(item: V11RoleListItem): RoleRow {
  return {
    role_id: item.id,
    role_rid: item.vod_id,
    role_name: item.name,
    role_en: item.en || '',
    role_actor: item.actor_name || '',
    role_status: item.status,
    role_level: item.level ?? 0,
    role_lock: item.is_locked ?? 0,
    role_pic: item.pic || '',
    role_hits: item.hits ?? 0,
    role_time: isoToUnix(item.updated_at),
    vod_name: item.vod_name || '',
    vod_link: item.vod_link ?? null,
  }
}

export function mapV11RoleList(data: {
  items: V11RoleListItem[]
  pagination: { page: number; per_page: number; total: number }
}): RoleListResult {
  return {
    list: (data.items || []).map(v11RoleListItemToRow),
    total: data.pagination?.total ?? 0,
    page: data.pagination?.page ?? 1,
    limit: data.pagination?.per_page ?? 20,
  }
}

export function v11RoleToRow(role: V11RoleDetail): Partial<RoleRow> {
  return {
    role_id: role.id,
    role_rid: role.vod_id,
    role_name: role.name,
    role_en: role.en || '',
    role_actor: role.actor_name || '',
    role_status: role.status,
    role_level: role.level ?? 0,
    role_lock: role.is_locked ?? 0,
    role_pic: role.pic || '',
    role_blurb: role.remarks || '',
    role_remarks: role.remarks || '',
    role_hits: role.hits ?? 0,
    role_hits_day: role.hits_day ?? 0,
    role_hits_week: role.hits_week ?? 0,
    role_hits_month: role.hits_month ?? 0,
    role_time: isoToUnix(role.updated_at),
    vod_name: role.vod_name || '',
    vod_link: role.vod_link ?? null,
  }
}

export function mapV11RoleDetail(role: V11RoleDetail): RoleInfoResult {
  rememberRoleDetail(role)
  return {
    info: v11RoleToRow(role),
    vod: { vod_id: role.vod_id },
    i18n: role.i18n,
    content: role.content || '',
  }
}

/**
 * 阶段 18R「列表筛选参数与批量操作」：`GET /admin/roles` 的筛选参数
 * （服务端 `RoleListFilter` 强校验，未知参数 422；`vod_id` 是独立参数）。
 * 空串 / `undefined` 一律不发；角色没有 `type_id` 列，故无分类筛选。
 */
export function toV11RoleListQuery(params: {
  page?: number
  limit?: number
  rid?: string
  wd?: string
  status?: string
  level?: string
  pic?: string
  recycle?: boolean
}): Record<string, string | number> {
  const query: Record<string, string | number> = {
    page: params.page ?? 1,
    per_page: params.limit ?? 20,
  }
  if (params.recycle) query.recycle = 1
  const vodId = Number(params.rid || 0)
  if (vodId > 0) query.vod_id = vodId
  const wd = String(params.wd || '').trim()
  if (wd) query.wd = wd
  if (params.status !== undefined && params.status !== '' && Number.isFinite(Number(params.status))) {
    query.status = Number(params.status)
  }
  if (params.level !== undefined && params.level !== '' && Number.isFinite(Number(params.level))) {
    query.level = Number(params.level)
  }
  const pic = params.pic ? mapPicFilter(params.pic) : undefined
  if (pic) query.pic = pic
  return query
}

export function rowToV11RoleWritePayload(payload: Record<string, unknown>): Record<string, unknown> {
  const id = Number(payload.role_id || 0)
  const cached = id > 0 ? roleWriteCache.get(id) : undefined

  const vodId = Number(payload.role_rid || payload.vod_id || 0)
  const { remarks, en } = roleWriteText(payload, cached)
  const body: Record<string, unknown> = {
    vod_id: vodId,
    name: String(payload.role_name || '').trim(),
    actor_name: String(payload.role_actor || ''),
    status: Number(payload.role_status ?? 1),
    level: Number(payload.role_level ?? 0),
    is_locked: Number(payload.role_lock ?? cached?.is_locked ?? 0),
    pic: String(payload.role_pic || ''),
    remarks,
    en,
    actor_id: cached?.actor_id && cached.actor_id > 0 ? cached.actor_id : null,
    sort: cached?.sort ?? 0,
  }

  if (cached) {
    // ：译文不再整份回传，只提交多语言页签里改动过的语言（见 withI18n）
    body.content = cached.content
    body.color = cached.color
    body.tpl = cached.tpl
    body.jump_url = cached.jump_url
    body.letter = cached.letter
    if (cached.made_at !== undefined) body.made_at = cached.made_at
    if (cached.actor_id > 0) body.actor_id = cached.actor_id
  }

  return withUptime(withI18n(body, payload), payload)
}

export const V11_ROLE_PATCH_FIELD: Record<string, string> = {
  role_status: 'status',
  role_lock: 'is_locked',
  role_level: 'level',
}

export function fetchRoleList(params: {
  page?: number
  limit?: number
  wd?: string
  status?: string
  level?: string
  pic?: string
  rid?: string
  order?: string
  recycle?: boolean
}) {
  return http
    .get<Parameters<typeof mapV11RoleList>[0]>('/admin/roles', {
      params: toV11RoleListQuery(params),
    })
    .then(mapV11RoleList)
}

export async function fetchRoleInfo(id?: number | string) {
  const numId = id != null && id !== '' ? Number(id) : 0
  if (numId > 0) {
    const data = await http.get<Parameters<typeof mapV11RoleDetail>[0]>(`/admin/roles/${numId}`)
    return mapV11RoleDetail(data)
  }
  return { info: { role_id: 0, role_rid: 0, role_status: 1, role_level: 0 } } satisfies RoleInfoResult
}

export async function saveRole(payload: Record<string, unknown>) {
  const id = Number(payload.role_id || 0)
  const body = rowToV11RoleWritePayload(payload)
  if (id > 0) {
    await http.put(`/admin/roles/${id}`, body)
  } else {
    await http.post('/admin/roles', body)
  }
  return null
}

export async function deleteRoles(
  ids: Array<number | string> | string,
  options?: { purge?: boolean },
) {
  const idList = normalizeIds(ids)
  if (!idList.length) return null
  if (options?.purge) {
    return http.delete<{ deleted: number }>('/admin/roles', { ids: idList })
  }
  return http.post<{ updated: number }>('/admin/roles/recycle', { ids: idList })
}

export async function restoreRoles(ids: Array<number | string> | string) {
  const idList = normalizeIds(ids)
  if (!idList.length) return null
  return http.post<{ updated: number }>('/admin/roles/restore', { ids: idList })
}

export async function patchRoleField(
  ids: Array<number | string> | string,
  col: 'role_status' | 'role_lock' | 'role_level' | 'role_hits',
  val: string | number,
  range?: { start?: string | number; end?: string | number },
) {
  const idList = normalizeIds(ids)
  if (!idList.length) return null
  if (col === 'role_hits') {
    await http.post('/admin/roles/batch', {
      ids: idList,
      set: { hits_random: hitsRandomRange(val, range) },
    })
    return null
  }
  const field = V11_ROLE_PATCH_FIELD[col]
  if (!field) return null
  await http.post('/admin/roles/batch', {
    ids: idList,
    set: { [field]: Number(val) },
  })
  return null
}
