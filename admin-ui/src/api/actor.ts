/** 演员库 API（`/admin/actors`，字段与 OpenAPI 一致） */
import { http } from '@/adapters/http'
import { mapPicFilter, normalizeIds } from '@/api/contentCommon'
import type { Actor, ActorListItem, ActorWriteRequest } from '@/api/generated/models'
import { tr } from '@/api/i18nLabels'

export type { Actor, ActorListItem, ActorWriteRequest }

export type ActorListResult = {
  items: ActorListItem[]
  pagination: { page: number; per_page: number; total: number }
}

export const ACTOR_LEVEL_OPTIONS = [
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

export const ACTOR_STATUS_OPTIONS = [
  { get label() { return tr('api.common.audit.done') }, value: 1 },
  { get label() { return tr('api.common.audit.pending') }, value: 0 },
]

/** 与 v10 view_new/actor/info.html 一致 */
export const ACTOR_LOCK_OPTIONS = [
  { get label() { return tr('api.common.lock.unlocked') }, value: 0 },
  { get label() { return tr('api.common.lock.locked') }, value: 1 },
]

export const ACTOR_SEX_OPTIONS = [
  { get label() { return tr('api.actor.male') }, value: '男' }, // i18n-ignore：值是库里存的 v10 性别原文
  { get label() { return tr('api.actor.female') }, value: '女' }, // i18n-ignore：值是库里存的 v10 性别原文
]

export const ACTOR_PIC_OPTIONS = [
  { get label() { return tr('api.common.pic.none') }, value: '1' },
  { get label() { return tr('api.common.pic.remote') }, value: '2' },
  { get label() { return tr('api.common.pic.syncFailed') }, value: '3' },
]

export type ActorBatchField = 'status' | 'is_locked' | 'level' | 'type_id'

/**
 * 阶段 18R「列表筛选参数与批量操作」：`GET /admin/actors` 的筛选参数
 * （服务端 `ActorListFilter` 强校验，未知参数 422）。空串 / `undefined`
 * 一律不发；数值按契约要求转成整数。
 */
function listQuery(params: {
  page?: number
  limit?: number
  recycle?: boolean
  wd?: string
  type?: string
  status?: string
  level?: string
  pic?: string
}): Record<string, string | number> {
  const query: Record<string, string | number> = {
    page: params.page ?? 1,
    per_page: params.limit ?? 20,
  }
  if (params.recycle) query.recycle = 1
  const wd = String(params.wd || '').trim()
  if (wd) query.wd = wd
  const typeId = Number(params.type)
  if (params.type !== undefined && params.type !== '' && Number.isFinite(typeId) && typeId > 0) {
    query.type_id = typeId
  }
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

/** 抽屉表单 + 详情合并为 PUT 全量替换所需的写请求（保留未展示字段； 起抽屉可编辑白名单内全部标量字段） */
export function buildActorWritePayload(
  patch: Partial<ActorWriteRequest> & Pick<ActorWriteRequest, 'type_id' | 'name'>,
  base?: Actor | null,
): ActorWriteRequest {
  if (!base) {
    const { uptime: _uptime, ...rest } = patch
    return {
      ...rest,
      tags: [],
      classes: [],
    }
  }
  return {
    ...(patch.uptime === undefined ? {} : { uptime: patch.uptime }),
    type_id: patch.type_id ?? base.type_id,
    name: patch.name ?? base.name,
    status: patch.status ?? base.status,
    level: patch.level ?? base.level,
    pic: patch.pic ?? base.pic,
    blurb: patch.blurb ?? base.blurb,
    area: patch.area ?? base.area,
    en: patch.en ?? base.en,
    alias: patch.alias ?? base.alias,
    sex: patch.sex ?? base.sex,
    color: patch.color ?? base.color,
    remarks: patch.remarks ?? base.remarks,
    height: patch.height ?? base.height,
    weight: patch.weight ?? base.weight,
    birthday: patch.birthday ?? base.birthday,
    birth_area: patch.birth_area ?? base.birth_area,
    blood: patch.blood ?? base.blood,
    starsign: patch.starsign ?? base.starsign,
    school: patch.school ?? base.school,
    works: patch.works ?? base.works,
    is_locked: patch.is_locked ?? base.is_locked,
    letter: patch.letter ?? base.letter,
    tpl: patch.tpl ?? base.tpl,
    jump_url: patch.jump_url ?? base.jump_url,
    content: patch.content ?? base.content,
    made_at: base.made_at,
    tags: base.tags ?? [],
    classes: base.classes ?? [],
    // ：译文只提交多语言页签里改动过的语言，不再整份回传
    ...(patch.i18n === undefined ? {} : { i18n: patch.i18n }),
  }
}

export function fetchActorList(params: {
  page?: number
  limit?: number
  wd?: string
  type?: string
  status?: string
  level?: string
  pic?: string
  recycle?: boolean
}) {
  return http.get<ActorListResult>('/admin/actors', { params: listQuery(params) })
}

export function fetchActor(id: number) {
  return http.get<Actor>(`/admin/actors/${id}`)
}

/** @deprecated 使用 fetchActor */
export async function fetchActorInfo(id?: number | string) {
  const numId = id != null && id !== '' ? Number(id) : 0
  if (numId > 0) return fetchActor(numId)
  return null
}

export async function saveActor(id: number | undefined, body: ActorWriteRequest) {
  if (id != null && id > 0) {
    await http.put(`/admin/actors/${id}`, body)
  } else {
    await http.post('/admin/actors', body)
  }
  return null
}

export async function deleteActors(
  ids: Array<number | string> | string | number,
  options?: { purge?: boolean },
) {
  const idList = normalizeIds(typeof ids === 'number' ? [ids] : ids)
  if (!idList.length) return null
  if (options?.purge) {
    return http.delete<{ deleted: number }>('/admin/actors', { ids: idList })
  }
  return http.post<{ updated: number }>('/admin/actors/recycle', { ids: idList })
}

export async function restoreActors(ids: Array<number | string> | string) {
  const idList = normalizeIds(ids)
  if (!idList.length) return null
  return http.post<{ updated: number }>('/admin/actors/restore', { ids: idList })
}

export async function batchSetActorField(
  ids: Array<number | string> | string,
  field: ActorBatchField,
  val: string | number,
  range?: { start?: number; end?: number },
) {
  const idList = normalizeIds(ids)
  if (!idList.length) return null
  await http.post('/admin/actors/batch', {
    ids: idList,
    set: { [field]: Number(val) },
  })
  return null
}

/** @deprecated 使用 batchSetActorField('status', …) */
export async function patchActorField(
  ids: Array<number | string> | string,
  col: 'actor_status' | 'actor_lock' | 'actor_level' | 'actor_hits' | 'type_id',
  val: string | number,
  range?: { start?: number; end?: number },
) {
  const map: Record<string, ActorBatchField | 'hits'> = {
    actor_status: 'status',
    actor_lock: 'is_locked',
    actor_level: 'level',
    type_id: 'type_id',
    actor_hits: 'hits',
  }
  const field = map[col]
  if (!field) return null
  if (field === 'hits') {
    const idList = normalizeIds(ids)
    if (!idList.length) return null
    const min = Number(range?.start ?? val)
    const max = Number(range?.end ?? val)
    await http.post('/admin/actors/batch', {
      ids: idList,
      set: { hits_random: { min, max } },
    })
    return null
  }
  return batchSetActorField(ids, field, val, range)
}
