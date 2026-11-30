/** 专题模块 API（`/admin/topics`） */
import { http } from '@/adapters/http'
import { isoToUnix, normalizeIds, splitCsv, withI18n, withUptime } from '@/api/contentCommon'
import { tr } from '@/api/i18nLabels'


export type TopicRow = {
  topic_id: number
  topic_name: string
  topic_sub?: string
  topic_en?: string
  topic_letter?: string
  topic_status: number | string
  topic_level: number | string
  topic_sort?: number | string
  topic_color?: string
  topic_tpl?: string
  topic_type?: string
  topic_tag?: string
  topic_title?: string
  topic_key?: string
  topic_des?: string
  topic_blurb?: string
  topic_content?: string
  topic_remarks?: string
  topic_pic?: string
  topic_pic_thumb?: string
  topic_pic_slide?: string
  topic_rel_vod?: string
  topic_rel_art?: string
  topic_hits?: number | string
  topic_hits_month?: number | string
  topic_hits_week?: number | string
  topic_hits_day?: number | string
  topic_score?: number | string
  topic_score_all?: number | string
  topic_score_num?: number | string
  topic_up?: number | string
  topic_down?: number | string
  topic_time?: number
  topic_time_make?: number
  ismake?: number
}

export type TopicListResult = {
  list: TopicRow[]
  total: number
  page: number
  limit: number
  title?: string
}

export type TopicInfoResult = {
  info: Partial<TopicRow>
  title?: string
  /** 详情的 `i18n`（多语言页签用，） */
  i18n?: unknown
}

export const TOPIC_LEVEL_OPTIONS = [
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

export const TOPIC_STATUS_OPTIONS = [
  { get label() { return tr('api.common.audit.done') }, value: 1 },
  { get label() { return tr('api.common.audit.pending') }, value: 0 },
]


/* v11 OpenAPI ↔ UI */

type TopicRelation = { dst_mid: number; dst_id: number }

type TopicExtend = Record<string, string>

type V11TopicListItem = {
  id: number
  name: string
  en: string
  status: number
  sort: number
  level: number
  pic: string
  hits: number
  hits_day: number
  hits_week: number
  hits_month: number
  updated_at: string | null
  recycled_at: string | null
}

type V11TopicDetail = V11TopicListItem & {
  sub?: string
  letter?: string
  color?: string
  tpl?: string
  mid_scope?: string
  pic_thumb?: string
  pic_slide?: string
  seo_key?: string
  seo_des?: string
  seo_title?: string
  blurb?: string
  remarks?: string
  content?: string
  extend?: TopicExtend
  tags?: string[]
  relations?: TopicRelation[]
  i18n?: Record<string, Record<string, string>>
  made_at?: string | null
  /** 统计字段：只读展示用（写入侧不接受这些键） */
  up?: number
  down?: number
  score?: number
  score_all?: number
  score_num?: number
}

type TopicWriteCache = {
  extend: TopicExtend
  tags: string[]
  relations: TopicRelation[]
  content: string
  sub: string
  pic_thumb: string
  pic_slide: string
  seo_key: string
  seo_des: string
  seo_title: string
  mid_scope: string
  remarks: string
  color: string
  tpl: string
  letter: string
  en: string
  sort: number
  made_at: string | null | undefined
}

const topicWriteCache = new Map<number, TopicWriteCache>()

function parseIdCsv(s: unknown): number[] {
  return splitCsv(s)
    .flatMap((part) => part.split(/\s+/))
    .map((part) => Number(part.trim()))
    .filter((id) => id > 0)
}

function relationsFromForm(vod: unknown, art: unknown, cached?: TopicRelation[]): TopicRelation[] {
  const vodIds = parseIdCsv(vod)
  const artIds = parseIdCsv(art)
  if (vod === undefined && art === undefined && cached?.length) return cached
  const rel: TopicRelation[] = []
  for (const id of vodIds) rel.push({ dst_mid: 1, dst_id: id })
  for (const id of artIds) rel.push({ dst_mid: 2, dst_id: id })
  return rel
}

function relationsToForm(relations: TopicRelation[] | undefined) {
  const vod: number[] = []
  const art: number[] = []
  for (const r of relations || []) {
    if (r.dst_mid === 1) vod.push(r.dst_id)
    else if (r.dst_mid === 2) art.push(r.dst_id)
  }
  return {
    topic_rel_vod: vod.join(','),
    topic_rel_art: art.join(','),
  }
}

function rememberTopicDetail(detail: V11TopicDetail) {
  topicWriteCache.set(detail.id, {
    extend: detail.extend || {},
    tags: detail.tags || [],
    relations: detail.relations || [],
    content: detail.content || '',
    sub: detail.sub || '',
    pic_thumb: detail.pic_thumb || '',
    pic_slide: detail.pic_slide || '',
    seo_key: detail.seo_key || '',
    seo_des: detail.seo_des || '',
    seo_title: detail.seo_title || '',
    mid_scope: detail.mid_scope || '',
    remarks: detail.remarks || '',
    color: detail.color || '',
    tpl: detail.tpl || '',
    letter: detail.letter || '',
    en: detail.en || '',
    sort: detail.sort ?? 0,
    made_at: detail.made_at,
  })
}

export function v11TopicListItemToRow(item: V11TopicListItem): TopicRow {
  return {
    topic_id: item.id,
    topic_name: item.name,
    topic_en: item.en || '',
    topic_status: item.status,
    topic_level: item.level ?? 0,
    topic_sort: item.sort ?? 0,
    topic_pic: item.pic || '',
    topic_hits: item.hits ?? 0,
    topic_hits_day: item.hits_day ?? 0,
    topic_hits_week: item.hits_week ?? 0,
    topic_hits_month: item.hits_month ?? 0,
    topic_time: isoToUnix(item.updated_at),
  }
}

export function mapV11TopicList(data: {
  items: V11TopicListItem[]
  pagination: { page: number; per_page: number; total: number }
}): TopicListResult {
  return {
    list: (data.items || []).map(v11TopicListItemToRow),
    total: data.pagination?.total ?? 0,
    page: data.pagination?.page ?? 1,
    limit: data.pagination?.per_page ?? 20,
  }
}

export function v11TopicToRow(topic: V11TopicDetail): Partial<TopicRow> {
  const rel = relationsToForm(topic.relations)
  return {
    topic_id: topic.id,
    topic_name: topic.name,
    topic_sub: topic.sub || '',
    topic_en: topic.en || '',
    topic_letter: topic.letter || '',
    topic_status: topic.status,
    topic_level: topic.level ?? 0,
    topic_sort: topic.sort ?? 0,
    topic_color: topic.color || '',
    topic_tpl: topic.tpl || '',
    topic_type: topic.mid_scope || '',
    topic_tag: (topic.tags || []).join(','),
    topic_title: topic.seo_title || '',
    topic_key: topic.seo_key || '',
    topic_des: topic.seo_des || '',
    topic_blurb: topic.blurb || '',
    topic_remarks: topic.remarks || '',
    topic_content: topic.content || '',
    topic_pic: topic.pic || '',
    topic_pic_thumb: topic.pic_thumb || '',
    topic_pic_slide: topic.pic_slide || '',
    topic_rel_vod: rel.topic_rel_vod,
    topic_rel_art: rel.topic_rel_art,
    // 统计字段只读展示，写入侧不接受这些键
    topic_hits: topic.hits ?? 0,
    topic_hits_day: topic.hits_day ?? 0,
    topic_hits_week: topic.hits_week ?? 0,
    topic_hits_month: topic.hits_month ?? 0,
    topic_up: topic.up ?? 0,
    topic_down: topic.down ?? 0,
    topic_score: topic.score ?? 0,
    topic_score_all: topic.score_all ?? 0,
    topic_score_num: topic.score_num ?? 0,
    topic_time: isoToUnix(topic.updated_at),
  }
}

export function mapV11TopicDetail(topic: V11TopicDetail): TopicInfoResult {
  rememberTopicDetail(topic)
  return { info: v11TopicToRow(topic), i18n: topic.i18n }
}

/**
 * 阶段 18R「列表筛选参数与批量操作」：`GET /admin/topics` 的筛选参数
 * （服务端 `TopicListFilter` 强校验，未知参数 422；专题没有 `type_id`/
 * `pic`/`level`）。空串 / `undefined` 一律不发。
 */
export function toV11TopicListQuery(params: {
  page?: number
  limit?: number
  wd?: string
  status?: string | number
  recycle?: boolean
}): Record<string, string | number> {
  const query: Record<string, string | number> = {
    page: params.page ?? 1,
    per_page: params.limit ?? 20,
  }
  if (params.recycle) query.recycle = 1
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

/**
 * 表单字段取值：表单提交的键一律以表单为准（含空串，否则「清空后保存」会被缓存值悄悄还原）；
 * 只有表单没有携带的键才回落到上次详情读到的值。
 */
function formValue(payload: Record<string, unknown>, key: string, cached: unknown) {
  return key in payload ? payload[key] : cached
}

function toNum(value: unknown, fallback: number) {
  const n = Number(value)
  return Number.isFinite(n) ? n : fallback
}

function toStr(value: unknown, fallback = '') {
  return value === undefined || value === null ? fallback : String(value)
}

export function rowToV11TopicWritePayload(payload: Record<string, unknown>): Record<string, unknown> {
  const id = Number(payload.topic_id || 0)
  const cached = id > 0 ? topicWriteCache.get(id) : undefined

  const body: Record<string, unknown> = {
    name: String(payload.topic_name || '').trim(),
    status: toNum(formValue(payload, 'topic_status', 1), 1),
    level: toNum(formValue(payload, 'topic_level', 0), 0),
    sort: toNum(formValue(payload, 'topic_sort', cached?.sort ?? 0), 0),
    sub: toStr(formValue(payload, 'topic_sub', cached?.sub)),
    en: toStr(formValue(payload, 'topic_en', cached?.en)),
    // 首字母（写入侧键名 `letter`）：读方向回填 topic_letter，这里必须一并提交，否则改了不生效
    letter: toStr(formValue(payload, 'topic_letter', cached?.letter)),
    blurb: toStr(formValue(payload, 'topic_blurb', '')),
    remarks: toStr(formValue(payload, 'topic_remarks', cached?.remarks)),
    content: toStr(formValue(payload, 'topic_content', cached?.content)),
    color: toStr(formValue(payload, 'topic_color', cached?.color)),
    tpl: toStr(formValue(payload, 'topic_tpl', cached?.tpl)),
    pic: toStr(formValue(payload, 'topic_pic', '')),
    pic_thumb: toStr(formValue(payload, 'topic_pic_thumb', cached?.pic_thumb)),
    pic_slide: toStr(formValue(payload, 'topic_pic_slide', cached?.pic_slide)),
    seo_key: toStr(formValue(payload, 'topic_key', cached?.seo_key)),
    seo_des: toStr(formValue(payload, 'topic_des', cached?.seo_des)),
    seo_title: toStr(formValue(payload, 'topic_title', cached?.seo_title)),
    // ：分类文本原样提交（不再强制成 1/2），表单没有这个键才沿用原值
    mid_scope: toStr(formValue(payload, 'topic_type', cached?.mid_scope)),
    tags: 'topic_tag' in payload ? splitCsv(payload.topic_tag) : cached?.tags || [],
    relations: relationsFromForm(
      'topic_rel_vod' in payload ? payload.topic_rel_vod : undefined,
      'topic_rel_art' in payload ? payload.topic_rel_art : undefined,
      cached?.relations,
    ),
    extend: cached?.extend || {},
  }

  if (cached) {
    // ：译文不再整份回传，只提交多语言页签里改动过的语言（见 withI18n）
    // ：「更新时间」勾选改为传 `uptime`（后端决定是否刷新 updated_at，照 v10）；发布时间 made_at 沿用库中原值。
    if (cached.made_at !== undefined) {
      body.made_at = cached.made_at
    }
  } else if (id === 0) {
    body.tags = body.tags || []
    body.relations = body.relations || []
    body.extend = body.extend || {}
  }

  return withUptime(withI18n(body, payload), payload)
}

export const V11_TOPIC_PATCH_FIELD: Record<string, string> = {
  topic_status: 'status',
  topic_level: 'level',
}

export function fetchTopicList(params: {
  page?: number
  limit?: number
  wd?: string
  status?: string
  recycle?: boolean
}) {
  return http
    .get<Parameters<typeof mapV11TopicList>[0]>('/admin/topics', {
      params: toV11TopicListQuery(params),
    })
    .then(mapV11TopicList)
}

export async function fetchTopicInfo(id?: number | string) {
  const numId = id != null && id !== '' ? Number(id) : 0
  if (numId > 0) {
    const data = await http.get<Parameters<typeof mapV11TopicDetail>[0]>(`/admin/topics/${numId}`)
    return mapV11TopicDetail(data)
  }
  return { info: { topic_id: 0, topic_status: 1, topic_level: 0 } } satisfies TopicInfoResult
}

export async function saveTopic(payload: Record<string, unknown>) {
  const id = Number(payload.topic_id || 0)
  const body = rowToV11TopicWritePayload(payload)
  if (id > 0) {
    await http.put(`/admin/topics/${id}`, body)
  } else {
    await http.post('/admin/topics', body)
  }
  return null
}

export async function deleteTopics(
  ids: Array<number | string> | string,
  options?: { purge?: boolean },
) {
  const idList = normalizeIds(ids)
  if (!idList.length) return null
  if (options?.purge) {
    return http.delete<{ deleted: number }>('/admin/topics', { ids: idList })
  }
  return http.post<{ updated: number }>('/admin/topics/recycle', { ids: idList })
}

export async function restoreTopics(ids: Array<number | string> | string) {
  const idList = normalizeIds(ids)
  if (!idList.length) return null
  return http.post<{ updated: number }>('/admin/topics/restore', { ids: idList })
}

export async function patchTopicField(
  ids: Array<number | string> | string,
  col: 'topic_status' | 'topic_level' | 'topic_hits',
  val: string | number,
  range?: { start?: number; end?: number },
) {
  const idList = normalizeIds(ids)
  if (!idList.length) return null
  if (col === 'topic_hits') {
    const min = Number(range?.start ?? val)
    const max = Number(range?.end ?? val)
    await http.post('/admin/topics/batch', {
      ids: idList,
      set: { hits_random: { min, max } },
    })
    return null
  }
  const field = V11_TOPIC_PATCH_FIELD[col]
  if (!field) return null
  await http.post('/admin/topics/batch', {
    ids: idList,
    set: { [field]: Number(val) },
  })
  return null
}
