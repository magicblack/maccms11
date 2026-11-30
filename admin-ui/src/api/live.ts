/** 直播模块 API（`/admin/live-categories`、`/admin/lives`） */
import { http } from '@/adapters/http'
import { normalizeIds, withI18n } from '@/api/contentCommon'
import { tr } from '@/api/i18nLabels'


export type LiveCateRow = {
  cate_id: number
  cate_name: string
  cate_en?: string
  cate_pic?: string
  cate_sort?: number | string
  cate_status?: number | string
}

export type LiveRow = {
  live_id: number
  cate_id?: number | string
  live_name: string
  live_sub?: string
  live_en?: string
  live_blurb?: string
  live_content?: string
  live_pic?: string
  live_play_from?: string
  live_url?: string
  live_sort?: number | string
  live_level?: number | string
  live_hits?: number | string
  live_status?: number | string
}

export type LiveListResult = {
  list: LiveRow[]
  total: number
  page: number
  limit: number
  title?: string
  cate_list?: LiveCateRow[]
}

export type LiveInfoResult = {
  info: Partial<LiveRow>
  cate_list?: LiveCateRow[]
  title?: string
  /** 详情的 `i18n`（多语言页签用，） */
  i18n?: unknown
}

export type LiveCategoryListResult = {
  list: LiveCateRow[]
  title?: string
}

export type LiveCategoryInfoResult = {
  info: Partial<LiveCateRow>
  title?: string
}

export const LIVE_STATUS_OPTIONS = [
  { get label() { return tr('api.common.status.enabled') }, value: 1 },
  { get label() { return tr('api.common.status.disabled') }, value: 0 },
]

async function loadLiveCategories() {
  // OpenAPI 上限 per_page<=100；500 会 422「参数校验失败」，导致添加抽屉打不开
  const data = await http.get<Parameters<typeof mapV11LiveCategoryList>[0]>('/admin/live-categories', {
    params: { page: 1, per_page: 100 },
  })
  return mapV11LiveCategoryList(data).list
}


/* v11 OpenAPI ↔ UI */

type V11LiveCategory = {
  id: number
  name: string
  en: string
  pic: string
  sort: number
  status: number
  created_at?: string | null
  updated_at?: string | null
}

type LiveUrlEntry = {
  sort?: number
  quality: string
  protocol: string
  url: string
}

type V11LiveListItem = {
  id: number
  cate_id: number
  name: string
  en: string
  pic: string
  status: number
  is_locked: number
  sort: number
  level: number
  hits: number
  updated_at: string | null
}

type V11LiveDetail = V11LiveListItem & {
  sub?: string
  blurb?: string
  content?: string
  urls?: LiveUrlEntry[]
  i18n?: Record<string, Record<string, string>>
}

type LiveWriteCache = {
  urls: LiveUrlEntry[]
  content: string
  sub: string
  blurb: string
  en: string
  is_locked: number
  sort: number
  level: number
}

const liveWriteCache = new Map<number, LiveWriteCache>()

function detectProtocol(url: string): string {
  if (url.startsWith('rtmp://')) return 'rtmp'
  if (url.includes('.flv')) return 'flv'
  return 'hls'
}

function urlsFromV10(playFrom: unknown, url: unknown, cached?: LiveUrlEntry[]): LiveUrlEntry[] {
  const raw = String(url || '').trim()
  if (!raw && cached?.length) return cached
  if (!raw) return []
  const quality = String(playFrom || '默认').trim() || '默认' // i18n-ignore：写进 live_play_from 的库值，与 v10 一致
  const parts = raw.split('#').filter(Boolean)
  if (parts.length <= 1) {
    return [{ quality, protocol: detectProtocol(raw), url: raw }]
  }
  return parts.map((part, i) => {
    const idx = part.indexOf('$')
    const name = idx === -1 ? quality : part.slice(0, idx) || quality
    const u = idx === -1 ? part : part.slice(idx + 1)
    return {
      quality: name || `线路${i + 1}`, // i18n-ignore：写进 live_url 的库值，与 v10 一致
      protocol: detectProtocol(u),
      url: u,
      sort: i + 1,
    }
  })
}

function urlsToV10(urls: LiveUrlEntry[] | undefined) {
  const list = urls || []
  if (!list.length) return { live_play_from: '', live_url: '' }
  if (list.length === 1) {
    return {
      live_play_from: list[0].quality || '',
      live_url: list[0].url || '',
    }
  }
  const live_url = list
    .map((e) => `${e.quality || ''}$${e.url}`)
    .filter((s) => s.endsWith('$') === false)
    .join('#')
  return { live_play_from: list[0]?.quality || '', live_url }
}

function rememberLiveDetail(detail: V11LiveDetail) {
  liveWriteCache.set(detail.id, {
    urls: detail.urls || [],
    content: detail.content || '',
    sub: detail.sub || '',
    blurb: detail.blurb || '',
    en: detail.en || '',
    is_locked: detail.is_locked ?? 0,
    sort: detail.sort ?? 0,
    level: detail.level ?? 0,
  })
}

export function v11LiveCategoryToRow(item: V11LiveCategory): LiveCateRow {
  return {
    cate_id: item.id,
    cate_name: item.name,
    cate_en: item.en || '',
    cate_pic: item.pic || '',
    cate_sort: item.sort ?? 0,
    cate_status: item.status,
  }
}

export function mapV11LiveCategoryList(data: {
  items: V11LiveCategory[]
  pagination?: { page: number; per_page: number; total: number }
}): LiveCategoryListResult {
  return {
    list: (data.items || []).map(v11LiveCategoryToRow),
  }
}

export function mapV11LiveCategoryDetail(cat: V11LiveCategory): LiveCategoryInfoResult {
  return { info: v11LiveCategoryToRow(cat) }
}

export function rowToV11LiveCategoryWrite(payload: Record<string, unknown>): Record<string, unknown> {
  return {
    name: String(payload.cate_name || '').trim(),
    en: String(payload.cate_en || ''),
    pic: String(payload.cate_pic || ''),
    sort: Number(payload.cate_sort ?? 0),
    status: Number(payload.cate_status ?? 1),
  }
}

export function v11LiveListItemToRow(item: V11LiveListItem): LiveRow {
  return {
    live_id: item.id,
    cate_id: item.cate_id,
    live_name: item.name,
    live_pic: item.pic || '',
    live_sort: item.sort ?? 0,
    live_level: item.level ?? 0,
    live_hits: item.hits ?? 0,
    live_status: item.status,
  }
}

export function mapV11LiveList(data: {
  items: V11LiveListItem[]
  pagination: { page: number; per_page: number; total: number }
}): LiveListResult {
  return {
    list: (data.items || []).map(v11LiveListItemToRow),
    total: data.pagination?.total ?? 0,
    page: data.pagination?.page ?? 1,
    limit: data.pagination?.per_page ?? 20,
  }
}

export function v11LiveToRow(live: V11LiveDetail): Partial<LiveRow> {
  const urlFields = urlsToV10(live.urls)
  return {
    live_id: live.id,
    cate_id: live.cate_id,
    live_name: live.name,
    live_pic: live.pic || '',
    live_sort: live.sort ?? 0,
    live_level: live.level ?? 0,
    live_hits: live.hits ?? 0,
    live_status: live.status,
    live_sub: live.sub || '',
    live_en: live.en || '',
    live_blurb: live.blurb || '',
    live_content: live.content || '',
    ...urlFields,
  }
}

export function mapV11LiveDetail(live: V11LiveDetail): LiveInfoResult {
  rememberLiveDetail(live)
  return { info: v11LiveToRow(live), i18n: live.i18n }
}

/**
 * 阶段 18R「列表筛选参数与批量操作」：`GET /admin/lives` 的筛选参数
 * （服务端 `LiveListFilter` 强校验，未知参数 422；直播没有回收站，无
 * `recycle`）。空串 / `undefined` 一律不发；数值按契约要求转成整数。
 */
export function toV11LiveListQuery(params: {
  page?: number
  limit?: number
  wd?: string
  cate_id?: string | number
  status?: string | number
}): Record<string, string | number> {
  const query: Record<string, string | number> = {
    page: params.page ?? 1,
    per_page: params.limit ?? 20,
  }
  const cateId = Number(params.cate_id)
  /** 0 = 无分类 */
  if (
    params.cate_id !== undefined &&
    params.cate_id !== null &&
    params.cate_id !== '' &&
    Number.isFinite(cateId) &&
    cateId >= 0
  ) {
    query.cate_id = cateId
  }
  if (
    params.status !== undefined &&
    params.status !== '' &&
    Number.isFinite(Number(params.status))
  ) {
    query.status = Number(params.status)
  }
  const wd = String(params.wd || '').trim()
  if (wd) query.wd = wd
  return query
}

export function rowToV11LiveWritePayload(payload: Record<string, unknown>): Record<string, unknown> {
  const id = Number(payload.live_id || 0)
  const cached = id > 0 ? liveWriteCache.get(id) : undefined

  const body: Record<string, unknown> = {
    cate_id: Number(payload.cate_id || 0),
    name: String(payload.live_name || '').trim(),
    status: Number(payload.live_status ?? 1),
    is_locked: Number(payload.live_lock ?? cached?.is_locked ?? 0),
    sort: Number(payload.live_sort ?? cached?.sort ?? 0),
    level: Number(payload.live_level ?? cached?.level ?? 0),
    pic: String(payload.live_pic || ''),
    /** 表单有这四个字段时按表单值写（清空也生效）；没有时沿用读到的旧值 */
    sub: String(payload.live_sub ?? cached?.sub ?? ''),
    blurb: String(payload.live_blurb ?? cached?.blurb ?? ''),
    content: String(payload.live_content ?? cached?.content ?? ''),
    en: String(payload.live_en ?? cached?.en ?? ''),
    urls: urlsFromV10(payload.live_play_from, payload.live_url, cached?.urls),
  }

  // ：译文不再整份回传，只提交多语言页签里改动过的语言
  if (!cached && id === 0) {
    body.urls = body.urls || []
  }

  return withI18n(body, payload)
}

export const V11_LIVE_PATCH_FIELD: Record<string, string> = {
  live_status: 'status',
  live_level: 'level',
  live_sort: 'sort',
}

export async function fetchLiveList(params: {
  page?: number
  limit?: number
  wd?: string
  cate_id?: string | number
  status?: string
}) {
  const [data, cateList] = await Promise.all([
    http.get<Parameters<typeof mapV11LiveList>[0]>('/admin/lives', {
      params: toV11LiveListQuery(params),
    }),
    loadLiveCategories(),
  ])
  const result = mapV11LiveList(data)
  result.cate_list = cateList
  return result
}

export async function fetchLiveInfo(id?: number | string) {
  const numId = id != null && id !== '' ? Number(id) : 0
  const cateList = await loadLiveCategories()
  if (numId > 0) {
    const data = await http.get<Parameters<typeof mapV11LiveDetail>[0]>(`/admin/lives/${numId}`)
    const result = mapV11LiveDetail(data)
    result.cate_list = cateList
    return result
  }
  return { info: { live_id: 0, live_status: 1 }, cate_list: cateList } satisfies LiveInfoResult
}

export async function saveLive(payload: Record<string, unknown>) {
  const id = Number(payload.live_id || 0)
  const body = rowToV11LiveWritePayload(payload)
  if (id > 0) {
    await http.put(`/admin/lives/${id}`, body)
  } else {
    await http.post('/admin/lives', body)
  }
  return null
}

export async function deleteLives(ids: Array<number | string> | string) {
  const idList = normalizeIds(ids)
  if (!idList.length) return null
  /** 直播没有回收站：删除即物理删除（`DELETE /admin/lives`；旧的 `/admin/lives/recycle` 从未注册，） */
  return http.delete<{ deleted: number }>('/admin/lives', { ids: idList })
}

export async function patchLiveField(
  ids: Array<number | string> | string,
  col: string,
  val: string | number,
) {
  const idList = normalizeIds(ids)
  if (!idList.length) return null
  const field = V11_LIVE_PATCH_FIELD[col]
  if (!field) return null
  await http.post('/admin/lives/batch', {
    ids: idList,
    set: { [field]: Number(val) },
  })
  return null
}

export async function fetchLiveCategoryList() {
  const list = await loadLiveCategories()
  return { list } satisfies LiveCategoryListResult
}

export async function fetchLiveCategoryInfo(id?: number | string) {
  const numId = id != null && id !== '' ? Number(id) : 0
  if (numId > 0) {
    const data = await http.get<Parameters<typeof mapV11LiveCategoryDetail>[0]>(
      `/admin/live-categories/${numId}`,
    )
    return mapV11LiveCategoryDetail(data)
  }
  return { info: { cate_id: 0, cate_status: 1 } } satisfies LiveCategoryInfoResult
}

export async function saveLiveCategory(payload: Record<string, unknown>) {
  const id = Number(payload.cate_id || 0)
  const body = rowToV11LiveCategoryWrite(payload)
  if (id > 0) {
    await http.put(`/admin/live-categories/${id}`, body)
  } else {
    await http.post('/admin/live-categories', body)
  }
  return null
}

export async function deleteLiveCategories(ids: Array<number | string> | string) {
  const idList = normalizeIds(ids)
  for (const id of idList) {
    await http.delete(`/admin/live-categories/${id}`)
  }
  return null
}
