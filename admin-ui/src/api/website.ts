/** 网址模块 API（`/admin/websites`） */
import { noticeLookupForbidden } from '@/composables/lookupForbiddenNotice'
import { http } from '@/adapters/http'
import { postContentBatch, type ContentBatchTask } from '@/api/contentBatch'
import { isoToUnix, mapPicFilter, normalizeIds, withI18n, withUptime } from '@/api/contentCommon'

import { fetchTypeList, type TypeRow } from '@/api/type'
import { websiteWriteBody, type WebsiteWriteCache } from '@/api/websiteWriteBody'
import { parseMacParam } from '@/utils/macParam'
import { tr } from '@/api/i18nLabels'

export type WebsiteTypeRef = {
  type_id: number
  type_name: string
  type_pid?: number
}

export type WebsiteRow = {
  website_id: number
  type_id?: number | string
  type_id_1?: number | string
  website_name: string
  website_sub?: string
  website_en?: string
  website_letter?: string
  website_status: number | string
  website_level: number | string
  website_lock?: number | string
  website_color?: string
  website_tag?: string
  website_class?: string
  website_blurb?: string
  website_area?: string
  website_lang?: string
  website_tpl?: string
  website_remarks?: string
  website_pic?: string
  website_logo?: string
  website_jumpurl?: string
  website_content?: string
  website_hits?: number | string
  website_referer?: number | string
  website_time?: number
  website_time_make?: number
  type?: WebsiteTypeRef
  ismake?: number
}

export type WebsiteTypeTreeNode = {
  type_id: number
  type_name: string
  type_mid: number
  child?: WebsiteTypeTreeNode[]
}

export type WebsiteListResult = {
  list: WebsiteRow[]
  total: number
  page: number
  limit: number
  title?: string
  type_tree?: WebsiteTypeTreeNode[]
}

export type WebsiteInfoResult = {
  info: Partial<WebsiteRow>
  type_tree?: WebsiteTypeTreeNode[]
  title?: string
  /** 详情的 `i18n`（多语言页签用，） */
  i18n?: unknown
}

export type WebsiteBatchPayload = Record<string, unknown>

export const WEBSITE_LEVEL_OPTIONS = [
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

export const WEBSITE_STATUS_OPTIONS = [
  { get label() { return tr('api.common.audit.done') }, value: 1 },
  { get label() { return tr('api.common.audit.pending') }, value: 0 },
]

/** 与 v10 view_new/website/info.html 一致 */
export const WEBSITE_LOCK_OPTIONS = [
  { get label() { return tr('api.common.lock.unlocked') }, value: 0 },
  { get label() { return tr('api.common.lock.locked') }, value: 1 },
]

export const WEBSITE_PIC_OPTIONS = [
  { get label() { return tr('api.common.pic.none') }, value: '1' },
  { get label() { return tr('api.common.pic.remote') }, value: '2' },
  { get label() { return tr('api.common.pic.syncFailed') }, value: '3' },
]

export const WEBSITE_ORDER_OPTIONS = [
  { get label() { return tr('api.common.sort.time') }, value: 'website_time' },
  { label: 'ID', value: 'website_id' },
  { get label() { return tr('api.common.sort.hits') }, value: 'website_hits' },
  { get label() { return tr('api.common.sort.hitsMonth') }, value: 'website_hits_month' },
  { get label() { return tr('api.common.sort.hitsWeek') }, value: 'website_hits_week' },
  { get label() { return tr('api.common.sort.hitsDay') }, value: 'website_hits_day' },
]

export { parseMacParam as parseWebsiteMacParam }

async function attachWebsiteTypeTree<T extends WebsiteListResult | WebsiteInfoResult>(result: T): Promise<T> {
  try {
    const types = await fetchTypeList()
    result.type_tree = typesToWebsiteTree(types.list || [])
  } catch (e) {
    noticeLookupForbidden(e)
  }
  return result
}


/* v11 OpenAPI ↔ UI */

type V11WebsiteListItem = {
  id: number
  type_id: number
  type_id_1: number
  name: string
  en: string
  status: number
  sort: number
  level: number
  is_locked: number
  jump_url: string
  pic: string
  hits: number
  hits_day: number
  hits_week: number
  hits_month: number
  updated_at: string | null
  recycled_at: string | null
}

type V11WebsiteDetail = V11WebsiteListItem & {
  sub?: string
  letter?: string
  color?: string
  pic_screenshot?: string[]
  logo?: string
  area?: string
  lang?: string
  remarks?: string
  tpl?: string
  blurb?: string
  content?: string
  tags?: string[]
  classes?: string[]
  i18n?: Record<string, Record<string, string>>
  referer?: number
  referer_day?: number
  referer_week?: number
  referer_month?: number
  made_at?: string | null
}


const websiteWriteCache = new Map<number, WebsiteWriteCache>()


function rememberWebsiteDetail(detail: V11WebsiteDetail) {
  websiteWriteCache.set(detail.id, {
    tags: detail.tags || [],
    classes: detail.classes || [],
    pic_screenshot: detail.pic_screenshot || [],
    content: detail.content || '',
    sub: detail.sub || '',
    logo: detail.logo || '',
    area: detail.area || '',
    lang: detail.lang || '',
    remarks: detail.remarks || '',
    tpl: detail.tpl || '',
    blurb: detail.blurb || '',
    color: detail.color || '',
    letter: detail.letter || '',
    en: detail.en || '',
    sort: detail.sort ?? 0,
    made_at: detail.made_at,
    is_locked: detail.is_locked ?? 0,
  })
}

export function typesToWebsiteTree(list: TypeRow[]): WebsiteTypeTreeNode[] {
  const roots = list.filter((t) => Number(t.type_mid) === 11 && Number(t.type_pid) === 0)
  return roots.map((t) => ({
    type_id: t.type_id,
    type_name: t.type_name,
    type_mid: Number(t.type_mid),
    child: (t.children || [])
      .filter((c) => Number(c.type_mid) === 11)
      .map((c) => ({
        type_id: c.type_id,
        type_name: c.type_name,
        type_mid: Number(c.type_mid),
      })),
  }))
}

export function v11WebsiteListItemToRow(item: V11WebsiteListItem): WebsiteRow {
  return {
    website_id: item.id,
    type_id: item.type_id,
    type_id_1: item.type_id_1,
    website_name: item.name,
    website_en: item.en || '',
    website_status: item.status,
    website_level: item.level ?? 0,
    website_lock: item.is_locked ?? 0,
    website_jumpurl: item.jump_url || '',
    website_pic: item.pic || '',
    website_hits: item.hits ?? 0,
    website_time: isoToUnix(item.updated_at),
  }
}

export function mapV11WebsiteList(data: {
  items: V11WebsiteListItem[]
  pagination: { page: number; per_page: number; total: number }
}): WebsiteListResult {
  return {
    list: (data.items || []).map(v11WebsiteListItemToRow),
    total: data.pagination?.total ?? 0,
    page: data.pagination?.page ?? 1,
    limit: data.pagination?.per_page ?? 20,
  }
}

export function v11WebsiteToRow(site: V11WebsiteDetail): Partial<WebsiteRow> {
  return {
    website_id: site.id,
    type_id: site.type_id,
    type_id_1: site.type_id_1,
    website_name: site.name,
    website_sub: site.sub || '',
    website_en: site.en || '',
    website_letter: site.letter || '',
    website_status: site.status,
    website_level: site.level ?? 0,
    website_lock: site.is_locked ?? 0,
    website_color: site.color || '',
    website_tag: (site.tags || []).join(','),
    website_class: (site.classes || []).join(','),
    website_blurb: site.blurb || '',
    website_remarks: site.remarks || '',
    website_pic: site.pic || '',
    website_logo: site.logo || '',
    website_jumpurl: site.jump_url || '',
    website_content: site.content || '',
    website_area: site.area || '',
    website_lang: site.lang || '',
    website_tpl: site.tpl || '',
    website_hits: site.hits ?? 0,
    website_referer: site.referer ?? 0,
    website_time: isoToUnix(site.updated_at),
  }
}

export function mapV11WebsiteDetail(site: V11WebsiteDetail): WebsiteInfoResult {
  rememberWebsiteDetail(site)
  const info = v11WebsiteToRow(site)
  return { info, i18n: site.i18n }
}

/** 页面「排序」控件的 v10 取值 → 阶段 18R 契约 `order` 枚举（`WebsiteListValidate` 白名单） */
const V11_WEBSITE_ORDER_MAP: Record<string, string> = {
  website_time: 'updated_at',
  website_id: 'id',
  website_hits: 'hits',
  website_hits_day: 'hits_day',
  website_hits_week: 'hits_week',
  website_hits_month: 'hits_month',
}

/**
 * 阶段 18R「列表筛选参数与批量操作」：把列表页筛选控件透传给
 * `GET /admin/websites`（服务端 `WebsiteListFilter` 强校验，未知参数 422）。
 *
 * 两处口径与页面控件名不是字面对应，别按字面改名：
 * - 页面「锁定」控件 → 查询参数 `status`（服务端过滤 `is_locked` 列）；
 * - 页面「状态」控件（已审核/未审核）→ 查询参数 `audit`（服务端过滤 `status` 列）。
 *
 * 服务端筛选集合含 `level`（推荐 0–9，阶段 19W 补齐）。
 * `recycle` 为真值时发 1。
 */
export function toV11WebsiteListQuery(params: {
  page?: number
  limit?: number
  /** 页面「分类」控件 → 契约 `type_id`（匹配 `type_id` 或 `type_id_1`） */
  type?: string | number
  /** 推荐级别 0–9 */
  level?: string
  /** 页面「锁定」控件 → 契约 `status`（`is_locked` 列） */
  lock?: string
  /** 页面「状态」控件 → 契约 `audit`（`website.status` 列） */
  status?: string
  pic?: string
  wd?: string
  order?: string
  recycle?: boolean
  /** 「重名网址数据」菜单（v10 `website/data?repeat=1`，#245/#1095）：只列名称重复的网址 */
  repeat?: string
}): Record<string, string | number> {
  const query: Record<string, string | number> = {
    page: params.page ?? 1,
    per_page: params.limit ?? 20,
  }
  if (params.recycle) query.recycle = 1
  if (params.repeat === '1') query.repeat = 1

  const typeId = Number(params.type)
  if (params.type !== undefined && params.type !== '' && Number.isFinite(typeId) && typeId > 0) {
    query.type_id = typeId
  }
  if (params.lock !== undefined && params.lock !== '' && Number.isFinite(Number(params.lock))) {
    query.status = Number(params.lock)
  }
  if (params.status !== undefined && params.status !== '' && Number.isFinite(Number(params.status))) {
    query.audit = Number(params.status)
  }
  if (params.level !== undefined && params.level !== '' && Number.isFinite(Number(params.level))) {
    query.level = Number(params.level)
  }
  const pic = params.pic ? mapPicFilter(params.pic) : undefined
  if (pic) query.pic = pic
  const wd = String(params.wd || '').trim()
  if (wd) query.wd = wd
  const order = params.order ? V11_WEBSITE_ORDER_MAP[params.order] : undefined
  if (order) query.order = order

  return query
}

export function rowToV11WebsiteWritePayload(payload: Record<string, unknown>): Record<string, unknown> {
  const id = Number(payload.website_id || 0)
  const cached = id > 0 ? websiteWriteCache.get(id) : undefined

  return withUptime(withI18n(websiteWriteBody(payload, cached), payload), payload)
}

export function buildV11WebsiteBatchBody(payload: Record<string, unknown>, ids: number[]) {
  const set: Record<string, unknown> = {}
  if (payload.ck_level) set.level = Number(payload.val_level ?? 0)
  if (payload.ck_status) set.status = Number(payload.val_status ?? 1)
  if (payload.ck_lock) set.is_locked = Number(payload.val_lock ?? 0)
  if (payload.ck_type) set.type_id = Number(payload.val_type ?? 1)
  if (payload.ck_hits) {
    set.hits_random = { min: Number(payload.val_hits_min ?? 0), max: Number(payload.val_hits_max ?? 0) }
  }
  if (!Object.keys(set).length) return null
  return { ids, set }
}

export const V11_WEBSITE_PATCH_FIELD: Record<string, string> = {
  website_status: 'status',
  website_lock: 'is_locked',
  website_level: 'level',
  type_id: 'type_id',
}

export async function fetchWebsiteList(params: {
  page?: number
  limit?: number
  type?: string | number
  level?: string
  status?: string
  lock?: string
  pic?: string
  wd?: string
  order?: string
  recycle?: boolean
  repeat?: string
}) {
  const data = await http.get<Parameters<typeof mapV11WebsiteList>[0]>('/admin/websites', {
    params: toV11WebsiteListQuery(params),
  })
  return attachWebsiteTypeTree(mapV11WebsiteList(data))
}

export async function fetchWebsiteInfo(id?: number | string) {
  const numId = id != null && id !== '' ? Number(id) : 0
  if (numId > 0) {
    const data = await http.get<Parameters<typeof mapV11WebsiteDetail>[0]>(`/admin/websites/${numId}`)
    return attachWebsiteTypeTree(mapV11WebsiteDetail(data))
  }
  return attachWebsiteTypeTree({
    info: { website_id: 0, website_status: 1, website_level: 0 },
  })
}

export async function saveWebsite(payload: Record<string, unknown>) {
  const id = Number(payload.website_id || 0)
  const body = rowToV11WebsiteWritePayload(payload)
  if (id > 0) {
    await http.put(`/admin/websites/${id}`, body)
  } else {
    await http.post('/admin/websites', body)
  }
  return null
}

export async function deleteWebsites(
  ids: Array<number | string> | string,
  options?: { repeat?: boolean; retain?: 'min' | 'max'; purge?: boolean },
) {
  if (options?.repeat) {
    throw new Error(tr('api.website.dedupUnsupported'))
  }
  const idList = normalizeIds(ids)
  if (!idList.length) return null
  if (options?.purge) {
    return http.delete<{ deleted: number }>('/admin/websites', { ids: idList })
  }
  return http.post<{ updated: number }>('/admin/websites/recycle', { ids: idList })
}

export async function restoreWebsites(ids: Array<number | string> | string) {
  const idList = normalizeIds(ids)
  if (!idList.length) return null
  return http.post<{ updated: number }>('/admin/websites/restore', { ids: idList })
}

export async function patchWebsiteField(
  ids: Array<number | string> | string,
  col: 'website_status' | 'website_lock' | 'website_level' | 'website_hits' | 'type_id',
  val: string | number,
  range?: { start?: string | number; end?: string | number },
) {
  const idList = normalizeIds(ids)
  if (!idList.length) return null
  if (col === 'website_hits') {
    const min = Number(range?.start ?? val)
    const max = Number(range?.end ?? val)
    await http.post('/admin/websites/batch', {
      ids: idList,
      set: { hits_random: { min, max } },
    })
    return null
  }
  const field = V11_WEBSITE_PATCH_FIELD[col]
  if (!field) return null
  await http.post('/admin/websites/batch', {
    ids: idList,
    set: { [field]: col === 'type_id' ? Number(val) : Number(val) },
  })
  return null
}

/** 批量页的筛选条件 → `WebsiteBatchFilter`（与列表同一套字段， 照 v10 按筛选批量） */
export function buildV11WebsiteBatchFilter(payload: Record<string, unknown>): Record<string, unknown> {
  const q = toV11WebsiteListQuery(payload as Parameters<typeof toV11WebsiteListQuery>[0])
  delete q.page
  delete q.per_page
  delete q.order
  return q
}

export async function runWebsiteBatch(payload: WebsiteBatchPayload, onProgress?: (task: ContentBatchTask) => void) {
  const filter = buildV11WebsiteBatchFilter(payload)
  if (payload.ck_del) {
    const res = await postContentBatch('website', { filter, delete: true }, onProgress)
    return { done: true, message: tr('api.website.deleted', { n: res.updated }) }
  }
  const body = buildV11WebsiteBatchBody(payload, [])
  if (!body) {
    throw new Error(tr('api.website.noField'))
  }
  const res = await postContentBatch('website', { filter, set: body.set }, onProgress)
  return { done: true, message: tr('api.website.updated', { n: res.updated }) }
}
