/**
 * 文章模块 API（MSW / mac 或 v11 `/admin/arts`）
 */
import { noticeLookupForbidden } from '@/composables/lookupForbiddenNotice'
import { http } from '@/adapters/http'
import { relationsFromFields, relationsToFields, type ContentRelation } from '@/utils/contentRelations'
import { postContentBatch, type ContentBatchTask } from '@/api/contentBatch'
import { enqueueAiSuggestions } from '@/api/aiSuggestion'
import {
  V11_CONTENT_ORDER_MAP,
  hitsRandomRange,
  isoToUnix,
  joinCsv,
  mapPicFilter,
  normalizeIds,
  splitCsv,
  screenshotsToText,
  screenshotsFromText,
  type ScreenshotEntry, withI18n, withUptime } from '@/api/contentCommon'

import { fetchTypeList, type TypeRow } from '@/api/type'
import { batchUpdateMessage, tr } from '@/api/i18nLabels'

export type ArtTypeRef = {
  type_id: number
  type_name: string
  type_pid?: number
}

export type ArtPageItem = {
  page: number
  title: string
  note: string
  content: string
}

export type ArtRow = {
  art_id: number
  type_id?: number | string
  type_id_1?: number | string
  art_name: string
  art_sub?: string
  art_en?: string
  art_letter?: string
  art_status: number | string
  art_level: number | string
  art_lock?: number | string
  art_color?: string
  art_tag?: string
  art_class?: string
  art_blurb?: string
  art_remarks?: string
  art_pic?: string
  art_pic_thumb?: string
  art_pic_slide?: string
  art_pic_screenshot?: string
  art_rel_vod?: string
  art_rel_art?: string
  art_hits?: number | string
  art_hits_month?: number | string
  art_hits_week?: number | string
  art_hits_day?: number | string
  art_score?: number | string
  art_score_all?: number | string
  art_score_num?: number | string
  art_up?: number | string
  art_down?: number | string
  art_points?: number | string
  art_points_detail?: number | string
  art_tpl?: string
  art_author?: string
  art_from?: string
  art_jumpurl?: string
  art_pwd?: string
  art_pwd_url?: string
  art_time?: number
  art_time_make?: number
  art_recycle_time?: number
  type?: ArtTypeRef
  ismake?: number
  seo_ai_status?: number
  check_state?: number
  check_reason?: string
  check_time?: number
}

export type ArtTypeTreeNode = {
  type_id: number
  type_name: string
  type_mid: number
  child?: ArtTypeTreeNode[]
}

export type ArtListResult = {
  list: ArtRow[]
  total: number
  page: number
  limit: number
  title?: string
  type_tree?: ArtTypeTreeNode[]
}

export type ArtInfoResult = {
  info: Partial<ArtRow>
  art_page_list?: ArtPageItem[]
  seo_ai_status?: number
  type_tree?: ArtTypeTreeNode[]
  title?: string
  /** 详情的 `i18n`（多语言页签用，） */
  i18n?: unknown
}

export type ArtBatchPayload = Record<string, unknown>

export const ART_LEVEL_OPTIONS = [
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

/** 与 v10 view_new/art/info.html select 文案一致 */
export const ART_STATUS_OPTIONS = [
  { get label() { return tr('api.common.audit.done') }, value: 1 },
  { get label() { return tr('api.common.audit.pending') }, value: 0 },
]

export const ART_LOCK_OPTIONS = [
  { get label() { return tr('api.common.lock.unlocked') }, value: 0 },
  { get label() { return tr('api.common.lock.locked') }, value: 1 },
]

export const ART_PIC_OPTIONS = [
  { get label() { return tr('api.common.pic.none') }, value: '1' },
  { get label() { return tr('api.common.pic.remote') }, value: '2' },
  { get label() { return tr('api.common.pic.syncFailed') }, value: '3' },
]

export const ART_ORDER_OPTIONS = [
  { get label() { return tr('api.common.sort.time') }, value: 'art_time' },
  { label: 'ID', value: 'art_id' },
  { get label() { return tr('api.common.sort.hits') }, value: 'art_hits' },
  { get label() { return tr('api.common.sort.hitsMonth') }, value: 'art_hits_month' },
  { get label() { return tr('api.common.sort.hitsWeek') }, value: 'art_hits_week' },
  { get label() { return tr('api.common.sort.hitsDay') }, value: 'art_hits_day' },
]

export const ART_BATCH_REPLACE_FIELDS = [
  { get label() { return tr('api.common.field.name') }, value: 'art_name' },
  { get label() { return tr('api.common.field.sub') }, value: 'art_sub' },
  { get label() { return tr('api.common.field.en') }, value: 'art_en' },
  { get label() { return tr('api.art.author') }, value: 'art_author' },
  { get label() { return tr('api.art.from') }, value: 'art_from' },
  { get label() { return tr('api.common.field.blurb') }, value: 'art_blurb' },
  { get label() { return tr('api.common.field.remarks') }, value: 'art_remarks' },
  { get label() { return tr('api.common.field.content') }, value: 'art_content' },
]

/** 解析菜单 macParam（如 lock=1&status=0） */
export function parseArtMacParam(param?: string): Record<string, string> {
  if (!param) return {}
  const out: Record<string, string> = {}
  for (const part of param.split('&')) {
    const [k, v] = part.split('=')
    if (k) out[k] = v ?? ''
  }
  return out
}

async function attachArtTypeTree(result: ArtListResult): Promise<ArtListResult> {
  try {
    const types = await fetchTypeList()
    result.type_tree = typesToArtTree(types.list || [])
  } catch (e) {
    noticeLookupForbidden(e)
  }
  return result
}

async function v11DedupeRepeatArts(retain: 'min' | 'max') {
  const all: ArtRow[] = []
  let page = 1
  while (page <= 50) {
    const data = await http.get<Parameters<typeof mapV11ArtList>[0]>('/admin/arts', {
      params: { repeat: 1, page, per_page: 100, recycle: 0 },
    })
    all.push(...(data.items || []).map(v11ArtListItemToRow))
    const totalPages =
      (data.pagination as { total_pages?: number } | undefined)?.total_pages ??
      (Math.ceil((data.pagination?.total || 0) / (data.pagination?.per_page || 100)) || 1)
    if (page >= totalPages) break
    page += 1
  }
  const grouped = new Map<string, number[]>()
  for (const row of all) {
    const name = String(row.art_name || '')
    if (!grouped.has(name)) grouped.set(name, [])
    grouped.get(name)!.push(row.art_id)
  }
  const toRemove: number[] = []
  for (const ids of grouped.values()) {
    if (ids.length < 2) continue
    const sorted = [...ids].sort((a, b) => a - b)
    const keep = retain === 'max' ? sorted[sorted.length - 1] : sorted[0]
    for (const id of sorted) {
      if (id !== keep) toRemove.push(id)
    }
  }
  if (!toRemove.length) return null
  for (let i = 0; i < toRemove.length; i += 500) {
    const chunk = toRemove.slice(i, i + 500)
    await http.post<{ updated: number }>('/admin/arts/recycle', { ids: chunk })
    await http.delete<{ deleted: number }>('/admin/arts', { ids: chunk })
  }
  return null
}


/* v11 OpenAPI ↔ UI */
type V11ArtListItem = {
  id: number
  seo_ai_status?: number
  type_id: number
  type_id_1: number
  name: string
  sub: string
  status: number
  level: number
  is_locked: number
  pic: string
  author: string
  hits: number
  hits_day: number
  hits_week: number
  hits_month: number
  score?: number
  page_count: number
  updated_at: string | null
  recycled_at: string | null
  check_state?: number
  check_reason?: string
  check_time?: number
}

type V11ArtPage = { title: string; note: string; content: string }

type V11ArtDetail = V11ArtListItem & {
  /** ：关联内容（content_relation） */
  relations?: ContentRelation[]
  group_id?: number
  en?: string
  letter?: string
  color?: string
  source_name?: string
  pic_thumb?: string
  pic_slide?: string
  pic_screenshot?: ScreenshotEntry[]
  blurb?: string
  remarks?: string
  jump_url?: string
  tpl?: string
  points?: number
  points_detail?: number
  pwd?: string
  pwd_url?: string
  created_at?: string
  pages?: V11ArtPage[]
  tags?: string[]
  classes?: string[]
}

export function typesToArtTree(list: TypeRow[]): ArtTypeTreeNode[] {
  const roots = list.filter((t) => Number(t.type_mid) === 2 && Number(t.type_pid) === 0)
  return roots.map((t) => ({
    type_id: t.type_id,
    type_name: t.type_name,
    type_mid: Number(t.type_mid),
    child: (t.children || [])
      .filter((c) => Number(c.type_mid) === 2)
      .map((c) => ({
        type_id: c.type_id,
        type_name: c.type_name,
        type_mid: Number(c.type_mid),
      })),
  }))
}

export function v11ArtListItemToRow(item: V11ArtListItem): ArtRow {
  return {
    art_id: item.id,
    type_id: item.type_id,
    type_id_1: item.type_id_1,
    art_name: item.name,
    art_sub: item.sub || '',
    art_status: item.status,
    art_level: item.level ?? 0,
    art_lock: item.is_locked ?? 0,
    art_pic: item.pic || '',
    art_author: item.author || '',
    art_hits: item.hits ?? 0,
    art_hits_day: item.hits_day ?? 0,
    art_hits_week: item.hits_week ?? 0,
    art_hits_month: item.hits_month ?? 0,
    art_score: item.score ?? 0,
    art_time: isoToUnix(item.updated_at),
    art_recycle_time: item.recycled_at ? isoToUnix(item.recycled_at) : 0,
    seo_ai_status: item.seo_ai_status ?? 0,
    check_state: item.check_state ?? 0,
    check_reason: item.check_reason || '',
    check_time: item.check_time ?? 0,
  }
}

export function mapV11ArtList(data: {
  items: V11ArtListItem[]
  pagination: { page: number; per_page: number; total: number }
}): ArtListResult {
  return {
    list: (data.items || []).map(v11ArtListItemToRow),
    total: data.pagination?.total ?? 0,
    page: data.pagination?.page ?? 1,
    limit: data.pagination?.per_page ?? 20,
  }
}


/** ：文章编辑页两个关联字段 → 目标模块（1 影片 / 2 文章），对应 v10 `art_rel_vod` / `art_rel_art`。 */
const ART_RELATION_FIELDS = { art_rel_vod: 1, art_rel_art: 2 }

/** 读回时的关联原值（保存时名称项原样回传，见 `relationsFromFields()`）。 */
const artRelationCache = new Map<number, ContentRelation[]>()

export function v11ArtToRow(art: V11ArtDetail): Partial<ArtRow> {
  artRelationCache.set(art.id, art.relations || [])
  return {
    ...relationsToFields(art.relations, ART_RELATION_FIELDS),
    art_id: art.id,
    type_id: art.type_id,
    type_id_1: art.type_id_1,
    art_name: art.name,
    art_sub: art.sub || '',
    art_en: art.en || '',
    art_letter: art.letter || '',
    art_status: art.status,
    art_level: art.level ?? 0,
    art_lock: art.is_locked ?? 0,
    art_color: art.color || '',
    art_from: art.source_name || '',
    art_author: art.author || '',
    art_pic: art.pic || '',
    art_pic_thumb: art.pic_thumb || '',
    art_pic_slide: art.pic_slide || '',
    art_pic_screenshot: screenshotsToText(art.pic_screenshot),
    art_blurb: art.blurb || '',
    art_remarks: art.remarks || '',
    art_jumpurl: art.jump_url || '',
    art_tpl: art.tpl || '',
    art_tag: joinCsv(art.tags),
    art_class: joinCsv(art.classes),
    art_points: art.points ?? 0,
    art_points_detail: art.points_detail ?? 0,
    art_pwd: art.pwd || '',
    art_pwd_url: art.pwd_url || '',
    art_time: isoToUnix(art.updated_at),
    art_recycle_time: art.recycled_at ? isoToUnix(art.recycled_at) : 0,
  }
}

export function mapV11ArtDetail(art: V11ArtDetail): ArtInfoResult {
  const art_page_list: ArtPageItem[] = (art.pages || []).map((p, i) => ({
    page: i + 1,
    title: p.title || '',
    note: p.note || '',
    content: p.content || '',
  }))
  return {
    info: v11ArtToRow(art),
    art_page_list,
    i18n: (art as { i18n?: unknown }).i18n,
  }
}

function collectPages(payload: Record<string, unknown>): V11ArtPage[] {
  const titles = payload['art_title[]']
  const notes = payload['art_note[]']
  const contents = payload['art_content[]']
  if (Array.isArray(titles) || Array.isArray(notes) || Array.isArray(contents)) {
    const tArr = Array.isArray(titles) ? titles.map(String) : []
    const nArr = Array.isArray(notes) ? notes.map(String) : []
    const cArr = Array.isArray(contents) ? contents.map(String) : []
    const len = Math.max(tArr.length, nArr.length, cArr.length, 1)
    const pages: V11ArtPage[] = []
    for (let i = 0; i < len; i += 1) {
      pages.push({
        title: tArr[i] ?? '',
        note: nArr[i] ?? '',
        content: cArr[i] ?? '',
      })
    }
    return pages
  }
  const list = payload.art_page_list as ArtPageItem[] | undefined
  if (list?.length) {
    return list.map((p) => ({
      title: p.title || '',
      note: p.note || '',
      content: p.content || '',
    }))
  }
  return [{ title: '', note: '', content: '' }]
}

export function rowToV11ArtWritePayload(payload: Record<string, unknown>): Record<string, unknown> {
  const body: Record<string, unknown> = {
    type_id: Number(payload.type_id || 0),
    name: String(payload.art_name || '').trim(),
    sub: String(payload.art_sub || ''),
    en: String(payload.art_en || ''),
    letter: String(payload.art_letter || ''),
    color: String(payload.art_color || ''),
    source_name: String(payload.art_from || ''),
    author: String(payload.art_author || ''),
    pic: String(payload.art_pic || ''),
    pic_thumb: String(payload.art_pic_thumb || ''),
    pic_slide: String(payload.art_pic_slide || ''),
    pic_screenshot: screenshotsFromText(payload.art_pic_screenshot),
    blurb: String(payload.art_blurb || ''),
    remarks: String(payload.art_remarks || ''),
    jump_url: String(payload.art_jumpurl || ''),
    tpl: String(payload.art_tpl || ''),
    level: Number(payload.art_level ?? 0),
    is_locked: Number(payload.art_lock ?? 0),
    points: Number(payload.art_points ?? 0),
    points_detail: Number(payload.art_points_detail ?? 0),
    pwd: String(payload.art_pwd || ''),
    pwd_url: String(payload.art_pwd_url || ''),
    status: Number(payload.art_status ?? 1),
    pages: collectPages(payload),
    tags: splitCsv(payload.art_tag),
    classes: splitCsv(payload.art_class),
  }
  const relations = relationsFromFields(payload, ART_RELATION_FIELDS, artRelationCache.get(Number(payload.art_id || 0)))
  if (relations) body.relations = relations
  return withUptime(withI18n(body, payload), payload)
}

export function toV11ArtListQuery(
  params: {
    type?: string | number
    level?: string | number
    status?: string
    lock?: string
    pic?: string
    wd?: string
    repeat?: string | number
    order?: string
    check?: string
  },
  page: number,
  perPage: number,
  recycle: number,
): Record<string, string | number | boolean | null | undefined> {
  const q: Record<string, string | number | boolean | null | undefined> = { page, per_page: perPage, recycle }
  if (params.type) q.type_id = Number(params.type)
  if (params.level !== undefined && params.level !== '') q.level = Number(params.level)
  if (params.status !== undefined && params.status !== '') q.status = Number(params.status)
  if (params.lock !== undefined && params.lock !== '') q.is_locked = Number(params.lock)
  const pic = mapPicFilter(params.pic)
  if (pic) q.pic = pic
  if (params.wd?.trim()) q.wd = params.wd.trim()
  if (params.repeat === '1' || params.repeat === 1) q.repeat = 1
  const orderKey = params.order ? V11_CONTENT_ORDER_MAP[params.order] : undefined
  if (orderKey) q.order = orderKey
  if (params.check != null && params.check !== '') q.check = Number(params.check)
  return q
}

export const ART_REPLACE_FIELD_MAP: Record<string, string> = {
  art_name: 'name',
  art_sub: 'sub',
  art_en: 'en',
  art_author: 'author',
  art_from: 'source_name',
  art_blurb: 'blurb',
  art_remarks: 'remarks',
  art_content: 'content',
}

export function mapArtReplaceField(fieldKey: string): string | undefined {
  return ART_REPLACE_FIELD_MAP[fieldKey]
}

export function buildV11ArtBatchFilter(payload: Record<string, unknown>, recycle?: number): Record<string, unknown> {
  const filter: Record<string, unknown> = {}
  if (payload.type) filter.type_id = Number(payload.type)
  if (payload.status !== undefined && payload.status !== '') filter.status = Number(payload.status)
  if (payload.level !== undefined && payload.level !== '') filter.level = Number(payload.level)
  if (payload.lock !== undefined && payload.lock !== '') filter.is_locked = Number(payload.lock)
  const pic = mapPicFilter(String(payload.pic || ''))
  if (pic) filter.pic = pic
  if (String(payload.wd || '').trim()) filter.wd = String(payload.wd).trim()
  if (recycle != null) filter.recycle = recycle
  return filter
}

export function buildV11ArtBatchBody(payload: Record<string, unknown>): Record<string, unknown> {
  const ckDel = payload.ck_del
  if (ckDel === 1 || ckDel === '1') {
    return { filter: buildV11ArtBatchFilter(payload, 0), recycle: true }
  }
  if (ckDel === 4 || ckDel === '4') {
    return { filter: buildV11ArtBatchFilter(payload, 1), delete: true }
  }

  const body: Record<string, unknown> = {
    filter: buildV11ArtBatchFilter(payload, 0),
  }
  const set: Record<string, unknown> = {}
  if (payload.ck_level) set.level = Number(payload.val_level ?? 0)
  if (payload.ck_status) set.status = Number(payload.val_status ?? 1)
  if (payload.ck_lock) set.is_locked = Number(payload.val_lock ?? 0)
  if (payload.ck_type) set.type_id = Number(payload.val_type ?? 1)
  if (Object.keys(set).length) body.set = set

  if (payload.ck_replace) {
    const fieldKey = String(payload.replace_field || 'art_name')
    const field = mapArtReplaceField(fieldKey)
    const search = String(payload.replace_search || '').trim()
    if (field && search) {
      body.replace = {
        field,
        search,
        replace: String(payload.replace_with ?? ''),
      }
    }
  }
  return body
}


export async function fetchArtList(params: {
  page?: number
  limit?: number
  type?: string | number
  level?: string | number
  status?: string
  lock?: string
  pic?: string
  wd?: string
  recycle?: string | number
  repeat?: string | number
  order?: string
  check?: string
}) {

const recycle = params.recycle === '1' ? 1 : 0
const page = params.page ?? 1
const limit = params.limit ?? 20
const data = await http.get<Parameters<typeof mapV11ArtList>[0]>('/admin/arts', {
  params: toV11ArtListQuery(params, page, limit, recycle),
})
return attachArtTypeTree(mapV11ArtList(data))
  

}
export async function fetchArtInfo(id?: number | string): Promise<ArtInfoResult> {

const numId = id != null && id !== '' ? Number(id) : 0
if (numId > 0) {
  const data = await http.get<Parameters<typeof mapV11ArtDetail>[0]>(`/admin/arts/${numId}`)
  const result = mapV11ArtDetail(data)
  try {
    const types = await fetchTypeList()
    result.type_tree = typesToArtTree(types.list || [])
  } catch (e) {
    noticeLookupForbidden(e)
  }
  return result
}
return Promise.resolve({
  info: { art_id: 0, art_status: 1 },
  art_page_list: [{ page: 1, title: '', note: '', content: '' }],
} satisfies ArtInfoResult)
  

}
export async function saveArt(payload: Record<string, unknown>) {

const id = Number(payload.art_id || 0)
const body = rowToV11ArtWritePayload(payload)
if (id > 0) {
  await http.put(`/admin/arts/${id}`, body)
} else {
  await http.post('/admin/arts', body)
}

return null
  

}

export function generateArtSeo(id: number | string) {
  return http.post<Record<string, unknown>>(`/admin/ai/content/2/${Number(id)}/seo`, {})
}
export async function deleteArts(
  ids: Array<number | string> | string,
  options?: { purge?: boolean; repeat?: boolean; retain?: 'min' | 'max' },
) {

if (options?.repeat) {
  return v11DedupeRepeatArts(options.retain || 'min')
}
const idList = normalizeIds(ids)
if (!idList.length) return null
if (options?.purge) {
  return http.delete<{ deleted: number }>('/admin/arts', { ids: idList })
}
return http.post<{ updated: number }>('/admin/arts/recycle', { ids: idList })
  

}
export async function restoreArts(ids: Array<number | string> | string) {

const idList = normalizeIds(ids)
if (!idList.length) return null
return http.post<{ updated: number }>('/admin/arts/restore', { ids: idList })
  

}
export const V11_ART_PATCH_FIELD: Record<string, string> = {
  art_status: 'status',
  art_lock: 'is_locked',
  art_level: 'level',
  type_id: 'type_id',
}

export async function patchArtField(
  ids: Array<number | string> | string,
  col: 'art_status' | 'art_lock' | 'art_level' | 'art_hits' | 'type_id',
  val: string | number,
  range?: { start?: string | number; end?: string | number },
) {

const idList = normalizeIds(ids)
if (!idList.length) return null
if (col === 'art_hits') {
  await http.post('/admin/arts/batch', {
    ids: idList,
    set: { hits_random: hitsRandomRange(val, range) },
  })
  return null
}
const field = V11_ART_PATCH_FIELD[col]
if (!field) throw new Error(tr('api.common.err.fieldUnsupported'))
await http.post('/admin/arts/batch', {
  ids: idList,
  set: { [field]: Number(val) },
})
return null
  

}
export async function runArtBatch(payload: ArtBatchPayload, onProgress?: (task: ContentBatchTask) => void) {
  void payload.page
  void payload.limit
  const body = buildV11ArtBatchBody(payload)
  const res = await postContentBatch('art', body, onProgress)
  return {
    done: true,
    message: batchUpdateMessage(res),
  }
}

/**
 * 文章的「AI SEO」动作：16D 起走统一建议队列（`POST /admin/ai/suggestions`）。
 *
 * v11 是**字段级建议 + 待确认**模型：这里只入队（`type=seo_title`），AI 异步产出后
 * 由「AI标注」队列页确认采纳——不再像 v10 那样点一下直接写内容。
 */
export function seoAiGenerateArt(id: number | string) {
  const rid = Number(id)
  if (!Number.isFinite(rid) || rid <= 0) {
    return Promise.reject(new Error('invalid art id'))
  }
  return enqueueAiSuggestions({ mid: 2, type: 'seo_title', rids: [rid] })
}
