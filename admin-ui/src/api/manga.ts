/**
 * 漫画模块 API（MSW / mac 或 v11 `/admin/mangas`）
 */
import { http } from '@/adapters/http'
import { relationsFromFields, relationsToFields, type ContentRelation } from '@/utils/contentRelations'
import { postContentBatch, type ContentBatchTask } from '@/api/contentBatch'
import {
  V11_CONTENT_ORDER_MAP,
  isoToUnix,
  joinCsv,
  mapPicFilter,
  normalizeIds,
  splitCsv,
  screenshotsToText,
  screenshotsFromText,
  type ScreenshotEntry, withI18n, withUptime } from '@/api/contentCommon'
import { batchUpdateMessage, tr } from '@/api/i18nLabels'
import { mangaRemarksForForm, mangaRemarksWriteFields } from '@/api/mangaRemarks'
import { chapterSourcesToV10, v10ChaptersToSourcesWithPreserve, type MangaChapterSourceV11 } from './mangaChapters'

export { chapterSourcesToV10, v10ChaptersToSources, v10ChaptersToSourcesWithPreserve } from './mangaChapters'
export type { MangaChapterSourceV11 } from './mangaChapters'


export type MangaTypeRef = {
  type_id?: number
  type_name?: string
}

export type MangaRow = {
  manga_id: number
  type_id?: number | string
  type?: MangaTypeRef
  manga_name: string
  manga_sub?: string
  manga_en?: string
  manga_letter?: string
  manga_status: number | string
  manga_level: number | string
  manga_lock: number | string
  manga_color?: string
  manga_rel_vod?: string
  manga_rel_manga?: string
  manga_pic?: string
  manga_pic_thumb?: string
  manga_pic_slide?: string
  manga_pic_screenshot?: string
  manga_tag?: string
  manga_remarks?: string
  manga_class?: string
  manga_blurb?: string
  manga_content?: string
  manga_chapter_from?: string
  manga_chapter_url?: string
  manga_author?: string
  manga_from?: string
  manga_hits?: number | string
  manga_hits_month?: number | string
  manga_hits_week?: number | string
  manga_hits_day?: number | string
  manga_score?: number | string
  manga_score_all?: number | string
  manga_score_num?: number | string
  manga_up?: number | string
  manga_down?: number | string
  manga_points?: number | string
  manga_title?: string
  manga_key?: string
  manga_des?: string
  manga_time?: number
  manga_time_make?: number
  manga_recycle_time?: number
  ismake?: number
  seo_ai_status?: number
  check_state?: number
  check_reason?: string
  check_time?: number
}

export type MangaListResult = {
  list: MangaRow[]
  total: number
  page: number
  limit: number
  title?: string
}

export type MangaInfoResult = {
  info: Partial<MangaRow>
  title?: string
  /** 详情的 `i18n`（多语言页签用，） */
  i18n?: unknown
}

export type MangaBatchResult = {
  affected?: number
  message?: string
}

export const MANGA_LEVEL_OPTIONS = [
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

export const MANGA_STATUS_OPTIONS = [
  { get label() { return tr('api.common.audit.done') }, value: 1 },
  { get label() { return tr('api.common.audit.pending') }, value: 0 },
]

/** 与 v10 view_new/manga/info.html 一致 */
export const MANGA_LOCK_OPTIONS = [
  { get label() { return tr('api.common.lock.unlocked') }, value: 0 },
  { get label() { return tr('api.common.lock.locked') }, value: 1 },
]

export const MANGA_PIC_OPTIONS = [
  { get label() { return tr('api.common.pic.noCover') }, value: '1' },
  { get label() { return tr('api.common.pic.remoteCover') }, value: '2' },
  { get label() { return tr('api.common.pic.syncFailed') }, value: '3' },
]

/** 解析菜单 macParam（如 lock=1&status=0） */
export function parseMacParam(param?: string): Record<string, string> {
  if (!param) return {}
  const out: Record<string, string> = {}
  param.split('&').forEach((pair) => {
    const [k, v] = pair.split('=')
    if (k) out[k] = v ?? ''
  })
  return out
}


/* v11 OpenAPI ↔ UI */
type V11MangaChapterSource = MangaChapterSourceV11

type V11MangaListItem = {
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
  serial: string
  total: number
  chapter_count: number
  source_count: number
  hits: number
  hits_day: number
  hits_week: number
  hits_month: number
  score?: number
  last_chapter_at: string | null
  updated_at: string | null
  recycled_at: string | null
  check_state?: number
  check_reason?: string
  check_time?: number
}

type V11MangaDetail = V11MangaListItem & {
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
  content?: string
  age_rating?: number
  orientation?: number
  is_vip?: number
  copyright_info?: string
  created_at?: string
  chapter_sources?: V11MangaChapterSource[]
  tags?: string[]
  classes?: string[]
}


export function v11MangaListItemToRow(item: V11MangaListItem): MangaRow {
  return {
    manga_id: item.id,
    type_id: item.type_id,
    manga_name: item.name,
    manga_sub: item.sub || '',
    manga_status: item.status,
    manga_level: item.level ?? 0,
    manga_lock: item.is_locked ?? 0,
    manga_pic: item.pic || '',
    manga_author: item.author || '',
    manga_hits: item.hits ?? 0,
    manga_hits_day: item.hits_day ?? 0,
    manga_hits_week: item.hits_week ?? 0,
    manga_hits_month: item.hits_month ?? 0,
    manga_score: item.score ?? 0,
    manga_time: isoToUnix(item.updated_at),
    manga_recycle_time: item.recycled_at ? isoToUnix(item.recycled_at) : 0,
    seo_ai_status: item.seo_ai_status ?? 0,
    check_state: item.check_state ?? 0,
    check_reason: item.check_reason || '',
    check_time: item.check_time ?? 0,
  }
}

export function mapV11MangaList(data: {
  items: V11MangaListItem[]
  pagination: { page: number; per_page: number; total: number }
}): MangaListResult {
  return {
    list: (data.items || []).map(v11MangaListItemToRow),
    total: data.pagination?.total ?? 0,
    page: data.pagination?.page ?? 1,
    limit: data.pagination?.per_page ?? 20,
  }
}

/** ：漫画编辑页两个关联字段 → 目标模块（1 影片 / 12 漫画），对应 v10 `manga_rel_vod` / `manga_rel_manga`。 */
const MANGA_RELATION_FIELDS = { manga_rel_vod: 1, manga_rel_manga: 12 }

/** 读回时的关联原值（保存时名称项原样回传，见 `relationsFromFields()`）。 */
const mangaRelationCache = new Map<number, ContentRelation[]>()

function mangaRelationsBody(payload: Record<string, unknown>): { relations?: ReturnType<typeof relationsFromFields> } {
  const relations = relationsFromFields(payload, MANGA_RELATION_FIELDS, mangaRelationCache.get(Number(payload.manga_id || 0)))
  return relations ? { relations } : {}
}

export function v11MangaToRow(manga: V11MangaDetail): Partial<MangaRow> & Record<string, unknown> {
  const chapters = chapterSourcesToV10(manga.chapter_sources)
  mangaRelationCache.set(manga.id, manga.relations || [])
  return {
    ...relationsToFields(manga.relations, MANGA_RELATION_FIELDS),
    manga_id: manga.id,
    type_id: manga.type_id,
    manga_name: manga.name,
    manga_sub: manga.sub || '',
    manga_en: manga.en || '',
    manga_letter: manga.letter || '',
    manga_status: manga.status,
    manga_level: manga.level ?? 0,
    manga_lock: manga.is_locked ?? 0,
    manga_color: manga.color || '',
    manga_from: manga.source_name || '',
    manga_author: manga.author || '',
    manga_pic: manga.pic || '',
    manga_pic_thumb: manga.pic_thumb || '',
    manga_pic_slide: manga.pic_slide || '',
    manga_blurb: manga.blurb || '',
    manga_remarks: mangaRemarksForForm(manga),
    manga_content: manga.content || '',
    manga_tag: joinCsv(manga.tags),
    manga_class: joinCsv(manga.classes),
    manga_points: manga.points ?? 0,
    manga_chapter_from: chapters.manga_chapter_from,
    manga_chapter_url: chapters.manga_chapter_url,
    manga_chapter_sources_v11: manga.chapter_sources || [],
    manga_pic_screenshot: screenshotsToText(manga.pic_screenshot),
    manga_jumpurl: manga.jump_url || '',
    manga_tpl: manga.tpl || '',
    manga_points_detail: manga.points_detail ?? 0,
    manga_pwd: manga.pwd || '',
    manga_pwd_url: manga.pwd_url || '',
    manga_time: isoToUnix(manga.updated_at),
    manga_recycle_time: manga.recycled_at ? isoToUnix(manga.recycled_at) : 0,
  }
}

export function mapV11MangaDetail(manga: V11MangaDetail): MangaInfoResult {
  return { info: v11MangaToRow(manga), i18n: (manga as { i18n?: unknown }).i18n }
}

export function rowToV11MangaWritePayload(payload: Record<string, unknown>): Record<string, unknown> {
  const preserved = payload.manga_chapter_sources_v11 as MangaChapterSourceV11[] | null | undefined
  const chapterSources = v10ChaptersToSourcesWithPreserve(
    String(payload.manga_chapter_from || ''),
    String(payload.manga_chapter_url || ''),
    preserved,
  )
  return withUptime(withI18n({
    type_id: Number(payload.type_id || 0),
    name: String(payload.manga_name || '').trim(),
    sub: String(payload.manga_sub || ''),
    en: String(payload.manga_en || ''),
    letter: String(payload.manga_letter || ''),
    color: String(payload.manga_color || ''),
    source_name: String(payload.manga_from || ''),
    author: String(payload.manga_author || ''),
    pic: String(payload.manga_pic || ''),
    pic_thumb: String(payload.manga_pic_thumb || ''),
    pic_slide: String(payload.manga_pic_slide || ''),
    pic_screenshot: screenshotsFromText(payload.manga_pic_screenshot),
    blurb: String(payload.manga_blurb || ''),
    ...mangaRemarksWriteFields(payload),
    jump_url: String(payload.manga_jumpurl || payload.manga_jump_url || ''),
    tpl: String(payload.manga_tpl || ''),
    level: Number(payload.manga_level ?? 0),
    is_locked: Number(payload.manga_lock ?? 0),
    points: Number(payload.manga_points ?? 0),
    points_detail: Number(payload.manga_points_detail ?? 0),
    pwd: String(payload.manga_pwd || ''),
    pwd_url: String(payload.manga_pwd_url || ''),
    status: Number(payload.manga_status ?? 1),
    content: String(payload.manga_content || ''),
    chapter_sources: chapterSources,
    tags: splitCsv(payload.manga_tag),
    classes: splitCsv(payload.manga_class),
    // 表单里没有关联字段时不提交 relations（后端缺省＝不动），见 relationsFromFields()。
    ...mangaRelationsBody(payload),
  }, payload), payload)
}

export function toV11MangaListQuery(
  params: {
    type?: string
    level?: string
    status?: string
    lock?: string
    pic?: string
    wd?: string
    repeat?: string
    url?: string
    points?: string
    order?: string
    check?: string
  },
  page: number,
  perPage: number,
  recycle: number,
): Record<string, string | number | boolean | null | undefined> {
  const q: Record<string, string | number | boolean | null | undefined> = { page, per_page: perPage, recycle }
  if (params.type) q.type_id = Number(params.type)
  if (params.level) q.level = Number(params.level)
  if (params.status !== undefined && params.status !== '') q.status = Number(params.status)
  if (params.lock !== undefined && params.lock !== '') q.is_locked = Number(params.lock)
  const pic = mapPicFilter(params.pic)
  if (pic) q.pic = pic
  if (params.wd?.trim()) q.wd = params.wd.trim()
  if (params.repeat === '1') q.repeat = 1
  if (params.url === '1') q.has_chapters = 0
  if (params.points === '1') q.has_points = 1
  const orderKey = params.order ? V11_CONTENT_ORDER_MAP[params.order] : undefined
  if (orderKey) q.order = orderKey
  if (params.check != null && params.check !== '') q.check = Number(params.check)
  return q
}

export const MANGA_REPLACE_FIELD_MAP: Record<string, string> = {
  manga_name: 'name',
  manga_sub: 'sub',
  manga_en: 'en',
  manga_author: 'author',
  manga_from: 'source_name',
  manga_blurb: 'blurb',
  manga_remarks: 'remarks',
  manga_content: 'content',
}

export function buildV11MangaBatchFilter(payload: Record<string, unknown>, recycle?: number): Record<string, unknown> {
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

export function buildV11MangaBatchBody(payload: Record<string, unknown>): Record<string, unknown> {
  const ckDel = payload.ck_del
  if (ckDel === 1 || ckDel === '1') {
    return { filter: buildV11MangaBatchFilter(payload, 0), recycle: true }
  }
  if (ckDel === 4 || ckDel === '4') {
    return { filter: buildV11MangaBatchFilter(payload, 1), delete: true }
  }

  const body: Record<string, unknown> = {
    filter: buildV11MangaBatchFilter(payload, 0),
  }
  const set: Record<string, unknown> = {}
  if (payload.ck_level) set.level = Number(payload.val_level ?? 0)
  if (payload.ck_status) set.status = Number(payload.val_status ?? 1)
  if (payload.ck_lock) set.is_locked = Number(payload.val_lock ?? 0)
  if (payload.ck_type) set.type_id = Number(payload.val_type ?? 1)
  if (payload.ck_hits) {
    set.hits_random = {
      min: Number(payload.val_hits_min ?? 0),
      max: Number(payload.val_hits_max ?? 0),
    }
  }
  if (Object.keys(set).length) body.set = set

  if (payload.ck_replace) {
    const fieldKey = String(payload.replace_field || 'manga_name')
    const field = MANGA_REPLACE_FIELD_MAP[fieldKey] || 'name'
    const search = String(payload.replace_search || '').trim()
    if (search) {
      body.replace = {
        field,
        search,
        replace: String(payload.replace_with ?? ''),
      }
    }
  }
  return body
}


export async function fetchMangaList(params: {
  page?: number
  limit?: number
  wd?: string
  type?: string
  status?: string
  level?: string
  lock?: string
  pic?: string
  recycle?: string
  repeat?: string
  url?: string
  points?: string
  order?: string
  check?: string
}) {

const recycle = params.recycle === '1' ? 1 : 0
const page = params.page ?? 1
const limit = params.limit ?? 20
const data = await http.get<Parameters<typeof mapV11MangaList>[0]>('/admin/mangas', {
  params: toV11MangaListQuery(params, page, limit, recycle),
})
return mapV11MangaList(data)
  

}
export async function fetchMangaInfo(id?: number | string): Promise<MangaInfoResult> {

const numId = id != null && id !== '' ? Number(id) : 0
if (numId > 0) {
  const data = await http.get<Parameters<typeof mapV11MangaDetail>[0]>(`/admin/mangas/${numId}`)
  return mapV11MangaDetail(data)
}
return Promise.resolve({
  info: { manga_id: 0, manga_status: 1 },
} satisfies MangaInfoResult)
  

}
export async function saveManga(payload: Record<string, unknown>) {

const id = Number(payload.manga_id || 0)
const body = rowToV11MangaWritePayload(payload)
if (id > 0) {
  await http.put(`/admin/mangas/${id}`, body)
} else {
  await http.post('/admin/mangas', body)
}

return null
  

}

export function generateMangaSeo(id: number | string) {
  return http.post<Record<string, unknown>>(`/admin/ai/content/8/${Number(id)}/seo`, {})
}
export async function deleteMangas(ids: Array<number | string> | string, purge = false) {

const idList = normalizeIds(ids)
if (!idList.length) return null
if (purge) {
  return http.delete<{ deleted: number }>('/admin/mangas', { ids: idList })
}
return http.post<{ updated: number }>('/admin/mangas/recycle', { ids: idList })
  

}
export async function restoreMangas(ids: Array<number | string> | string) {

const idList = normalizeIds(ids)
if (!idList.length) return null
return http.post<{ updated: number }>('/admin/mangas/restore', { ids: idList })
  

}
export const V11_MANGA_PATCH_FIELD: Record<string, string> = {
  manga_status: 'status',
  manga_lock: 'is_locked',
  manga_level: 'level',
  type_id: 'type_id',
}

export async function patchMangaField(
  ids: Array<number | string> | string,
  col: 'manga_status' | 'manga_lock' | 'manga_level' | 'manga_hits' | 'type_id',
  val: string | number,
  range?: { start?: number; end?: number },
) {

const idList = normalizeIds(ids)
if (!idList.length) return null
if (col === 'manga_hits') {
  const min = Number(range?.start ?? val)
  const max = Number(range?.end ?? val)
  await http.post('/admin/mangas/batch', {
    ids: idList,
    set: { hits_random: { min, max } },
  })
  return null
}
const field = V11_MANGA_PATCH_FIELD[col]
if (!field) throw new Error(tr('api.common.err.fieldUnsupported'))
await http.post('/admin/mangas/batch', {
  ids: idList,
  set: { [field]: Number(val) },
})
return null
  

}
export async function submitMangaBatch(
  payload: Record<string, unknown>,
  onProgress?: (task: ContentBatchTask) => void,
): Promise<MangaBatchResult> {
  const body = buildV11MangaBatchBody(payload)
  const res = await postContentBatch('manga', body, onProgress)
  return {
    affected: res.updated,
    message: batchUpdateMessage(res),
  }
}
