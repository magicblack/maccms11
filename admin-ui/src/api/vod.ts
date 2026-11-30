/**
 * 视频模块 API（MSW 或 v11 `/admin/vods`）
 */
import { hitsRandomRange, isoToUnix, mapPicFilter, screenshotsFromText, screenshotsToText, type ScreenshotEntry, withI18n, withUptime } from '@/api/contentCommon'
import { http } from '@/adapters/http'
import { relationsFromFields, relationsToFields, type ContentRelation } from '@/utils/contentRelations'
import { postContentBatch, type ContentBatchTask } from '@/api/contentBatch'
import type { PlayUrlRow } from '@/components/mac/PlayUrlEditor.vue'
import { parsePlayGroups, serializePlayGroups } from '@/views/vod/vodForm'
import { VOD_POPULARITY_FIELDS, VodPopularityInputError, vodPopularityPayload } from '@/views/vod/vodPopularity'
import { batchUpdateMessage, tr } from '@/api/i18nLabels'

export type VodTypeRef = {
  type_id?: number
  type_name?: string
}

export type VodRow = {
  vod_id: number
  type_id?: number | string
  type?: VodTypeRef
  vod_name: string
  vod_sub?: string
  vod_en?: string
  vod_letter?: string
  vod_status: number | string
  vod_level: number | string
  vod_lock: number | string
  vod_isend?: number | string
  vod_copyright?: number | string
  vod_plot?: number | string
  vod_role?: number | string
  vod_color?: string
  vod_tag?: string
  vod_class?: string
  vod_pic?: string
  vod_pic_original?: string
  vod_blurb?: string
  vod_content?: string
  vod_remarks?: string
  vod_actor?: string
  vod_director?: string
  vod_area?: string
  vod_lang?: string
  vod_year?: string
  vod_play_url?: string
  vod_play_from?: string
  vod_points_play?: number | string
  vod_points_down?: number | string
  vod_hits?: number | string
  vod_hits_month?: number | string
  vod_hits_week?: number | string
  vod_hits_day?: number | string
  vod_score?: number | string
  vod_score_all?: number | string
  vod_score_num?: number | string
  vod_up?: number | string
  vod_down?: number | string
  vod_publish_time?: number | string
  vod_audit_remark?: string
  vod_time?: number
  vod_time_make?: number
  vod_recycle_time?: number
  ismake?: number
  seo_ai_status?: number
  check_state?: number
  check_reason?: string
  check_time?: number
}

export type VodListResult = {
  list: VodRow[]
  total: number
  page: number
  limit: number
  title?: string
}

export type VodInfoResult = {
  info: Partial<VodRow>
  title?: string
  /** 详情的 `i18n`（多语言页签用，） */
  i18n?: unknown
}

export type VodBatchResult = {
  affected?: number
  message?: string
}

export const VOD_LEVEL_OPTIONS = [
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

/** 与 v10 view_new/vod/info.html select 文案一致 */
export const VOD_STATUS_OPTIONS = [
  { get label() { return tr('api.common.audit.done') }, value: 1 },
  { get label() { return tr('api.common.audit.pending') }, value: 0 },
  { get label() { return tr('api.common.audit.rejected') }, value: 2 },
  { get label() { return tr('api.vod.draft') }, value: 3 },
  { get label() { return tr('api.vod.scheduled') }, value: 4 },
]

export const VOD_LOCK_OPTIONS = [
  { get label() { return tr('api.common.lock.unlocked') }, value: 0 },
  { get label() { return tr('api.common.lock.locked') }, value: 1 },
]

export const VOD_ISEND_OPTIONS = [
  { get label() { return tr('api.vod.finished') }, value: 1 },
  { get label() { return tr('api.vod.ongoing') }, value: 0 },
]

export const VOD_COPYRIGHT_OPTIONS = [
  { get label() { return tr('api.vod.copyrightOff') }, value: 0 },
  { get label() { return tr('api.vod.copyrightOn') }, value: 1 },
]

export const VOD_PIC_OPTIONS = [
  { get label() { return tr('api.common.pic.noCover') }, value: '1' },
  { get label() { return tr('api.common.pic.remoteCover') }, value: '2' },
  { get label() { return tr('api.common.pic.syncFailed') }, value: '3' },
]

export const VOD_ROLE_OPTIONS = [
  { get label() { return tr('api.vod.hasRole') }, value: '1' },
  { get label() { return tr('api.vod.noRole') }, value: '0' },
]

export const VOD_ORDER_OPTIONS = [
  { get label() { return tr('api.common.sort.time') }, value: 'vod_time' },
  { label: 'ID', value: 'vod_id' },
  { get label() { return tr('api.common.sort.hits') }, value: 'vod_hits' },
  { get label() { return tr('api.common.sort.hitsMonth') }, value: 'vod_hits_month' },
  { get label() { return tr('api.common.sort.hitsWeek') }, value: 'vod_hits_week' },
  { get label() { return tr('api.common.sort.hitsDay') }, value: 'vod_hits_day' },
]

export const VOD_BATCH_REPLACE_FIELDS = [
  { get label() { return tr('api.common.field.name') }, value: 'vod_name' },
  { get label() { return tr('api.common.field.sub') }, value: 'vod_sub' },
  { get label() { return tr('api.common.field.en') }, value: 'vod_en' },
  { get label() { return tr('api.common.field.actor') }, value: 'vod_actor' },
  { get label() { return tr('api.vod.director') }, value: 'vod_director' },
  { get label() { return tr('api.common.field.blurb') }, value: 'vod_blurb' },
  { get label() { return tr('api.common.field.remarks') }, value: 'vod_remarks' },
  { get label() { return tr('api.common.field.content') }, value: 'vod_content' },
]

export function vodStatusLabel(status: number | string | undefined): string {
  const map: Record<string, string> = {
    '0': tr('api.common.audit.pending'),
    '1': tr('api.common.audit.done'),
    '2': tr('api.common.audit.rejected'),
    '3': tr('api.vod.draft'),
    '4': tr('api.vod.scheduled'),
  }
  return map[String(status ?? '')] || tr('api.vod.unknown')
}

export function vodStatusColor(status: number | string | undefined): string {
  const s = String(status ?? '')
  if (s === '0') return 'red'
  if (s === '1') return 'green'
  if (s === '2') return 'volcano'
  if (s === '3') return 'default'
  if (s === '4') return 'blue'
  return 'default'
}

function normalizeIds(ids: Array<number | string> | string): number[] {
  if (Array.isArray(ids)) return ids.map((id) => Number(id)).filter((id) => id > 0)
  return String(ids)
    .split(',')
    .map((id) => Number(id.trim()))
    .filter((id) => id > 0)
}




/* v11 OpenAPI ↔ UI */
type V11UrlItem = { name?: string; url: string; nid?: number }
type V11SourceItem = {
  flag: string
  server?: string
  note?: string
  sid?: number
  urls: V11UrlItem[]
}

type V11VodListItem = {
  id: number
  type_id: number
  name: string
  en: string
  status: number
  level?: number
  is_locked?: number
  pic: string
  remarks: string
  hits?: number
  hits_day?: number
  hits_week?: number
  hits_month?: number
  up?: number
  down?: number
  seo_ai_status?: number
  has_role?: boolean
  score?: number
  published_at: string | null
  recycled_at: string | null
  created_at: string
  updated_at: string
  check_state?: number
  check_reason?: string
  check_time?: number
}

type V11VodDetail = V11VodListItem & {
  /** ：关联内容（content_relation） */
  relations?: ContentRelation[]
  sub?: string
  letter?: string
  color?: string
  pic_thumb?: string
  pic_slide?: string
  pic_original?: string
  pic_screenshot?: ScreenshotEntry[]
  blurb?: string
  pubdate?: string
  total?: number
  serial?: string
  tv?: string
  weekday?: string
  area?: string
  lang?: string
  year?: number
  version?: string
  state?: string
  author?: string
  jump_url?: string
  tpl?: string
  tpl_play?: string
  tpl_down?: string
  is_end?: number
  is_locked?: number
  level?: number
  copyright?: number
  points?: number
  points_play?: number
  points_down?: number
  duration?: string
  try_see?: number
  douban_id?: number
  douban_score?: number
  reurl?: string
  pwd?: string
  pwd_url?: string
  pwd_play?: string
  pwd_play_url?: string
  pwd_down?: string
  pwd_down_url?: string
  content?: string
  audit_remark?: string
  play_sources?: V11SourceItem[]
  down_sources?: V11SourceItem[]
  persons?: {
    actor?: string[]
    director?: string[]
    writer?: string[]
    behind?: string[]
  }
  // note: try_see / jump_url / pwd_* already listed above
  plots?: { name?: string; detail?: string; sort?: number }[]
  tags?: string[]
  classes?: string[]
}

function splitCsv(val: unknown): string[] {
  if (Array.isArray(val)) return val.map(String).filter(Boolean)
  if (val == null || val === '') return []
  return String(val).split(/[,，]/).map((s) => s.trim()).filter(Boolean)
}

function joinCsv(items: string[] | undefined): string {
  return (items || []).join(',')
}

/** v10 播放地址串：第1集$url#第2集$url */
export function playUrlStringToEntries(url: string): { name: string; url: string }[] {
  if (!url.trim()) return []
  return url.split('#').filter(Boolean).map((part) => {
    const idx = part.indexOf('$')
    if (idx === -1) return { name: '', url: part }
    return { name: part.slice(0, idx), url: part.slice(idx + 1) }
  })
}

export function entriesToPlayUrlString(entries: { name?: string; url: string }[]): string {
  return (entries || [])
    .filter((e) => e.url)
    .map((e) => `${e.name || ''}$${e.url}`)
    .join('#')
}

function urlsFromPlayRow(row: PlayUrlRow): V11UrlItem[] {
  if (row.url_entries?.length) {
    return row.url_entries
      .filter((e) => e.url)
      .map((e) => {
        const item: V11UrlItem = { name: e.name || undefined, url: e.url }
        if (e.nid != null && e.nid > 0) item.nid = e.nid
        return item
      })
  }
  return playUrlStringToEntries(row.url).map((e) => ({ name: e.name || undefined, url: e.url }))
}

function sourcesToPlayGroups(sources: V11SourceItem[] | undefined): PlayUrlRow[] {
  if (!sources?.length) {
    return [{ from: 'm3u8', server: 'no', note: '', url: '' }]
  }
  return sources.map((s) => ({
    from: s.flag || '',
    server: s.server ? s.server : 'no',
    note: s.note || '',
    url: entriesToPlayUrlString(s.urls || []),
    sid: s.sid,
    url_entries: (s.urls || []).map((u) => ({
      name: u.name || '',
      url: u.url,
      nid: u.nid,
    })),
  }))
}

function playGroupsToSources(groups: PlayUrlRow[]): V11SourceItem[] {
  const rows = groups.length ? groups : [{ from: '', url: '', note: '', server: 'no' }]
  return rows
    .filter((g) => g.from || g.url)
    .map((g) => {
      const item: V11SourceItem = {
        flag: g.from || 'm3u8',
        server: g.server && g.server !== 'no' ? g.server : '',
        note: g.note || '',
        urls: urlsFromPlayRow(g),
      }
      if (g.sid != null && g.sid > 0) item.sid = g.sid
      return item
    })
}

function formatPublishedAt(iso: string | null | undefined): string {
  if (!iso) return ''
  const d = new Date(iso)
  if (Number.isNaN(d.getTime())) return String(iso)
  const pad = (n: number) => String(n).padStart(2, '0')
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}:${pad(d.getSeconds())}`
}

function parsePublishedAtInput(val: unknown): string | undefined {
  const raw = String(val || '').trim()
  if (!raw) return undefined
  const normalized = raw.includes('T') ? raw : raw.replace(' ', 'T')
  const d = new Date(normalized)
  if (Number.isNaN(d.getTime())) return undefined
  return d.toISOString()
}


export function v11VodListItemToRow(item: V11VodListItem): VodRow {
  return {
    vod_id: item.id,
    type_id: item.type_id,
    vod_name: item.name,
    vod_en: item.en,
    vod_status: item.status,
    vod_level: item.level ?? 0,
    vod_lock: item.is_locked ?? 0,
    vod_pic: item.pic || '',
    vod_remarks: item.remarks || '',
    vod_hits: item.hits ?? 0,
    vod_hits_day: item.hits_day ?? 0,
    vod_hits_week: item.hits_week ?? 0,
    vod_hits_month: item.hits_month ?? 0,
    vod_time: isoToUnix(item.updated_at),
    vod_role: item.has_role ? 1 : 0,
    vod_score: item.score ?? 0,
    seo_ai_status: item.seo_ai_status ?? 0,
    vod_publish_time: formatPublishedAt(item.published_at),
    vod_recycle_time: item.recycled_at ? isoToUnix(item.recycled_at) : 0,
    check_state: item.check_state ?? 0,
    check_reason: item.check_reason || '',
    check_time: item.check_time ?? 0,
  }
}

export function mapV11VodList(data: {
  items: V11VodListItem[]
  pagination: { page: number; per_page: number; total: number }
}): VodListResult {
  return {
    list: (data.items || []).map(v11VodListItemToRow),
    total: data.pagination?.total ?? 0,
    page: data.pagination?.page ?? 1,
    limit: data.pagination?.per_page ?? 20,
  }
}

/** ：影片编辑页两个关联字段 → 目标模块（1 影片 / 2 文章），对应 v10 `vod_rel_vod` / `vod_rel_art`。 */
const VOD_RELATION_FIELDS = { vod_rel_vod: 1, vod_rel_art: 2 }

/** 读回时的关联原值（保存时名称项原样回传，见 `relationsFromFields()`）。 */
const vodRelationCache = new Map<number, ContentRelation[]>()

/**
 * ：人气字段（v10 表单可手改的点击/顶/踩）在详情读回时的原值。
 * 保存时只提交**显式改过**的键——表单快照里的旧值不回写，免得覆盖编辑期间
 * 采集/前台并发累加的点击数（后端同样「出现才写」，见 `COUNTER_FIELDS`）。
 * 格式/范围校验与 JSON 整数序列化在 `@/views/vod/vodPopularity`。
 */
const vodPopularityCache = new Map<number, Record<string, number>>()

export function v11VodToRow(vod: V11VodDetail): Partial<VodRow> & Record<string, unknown> {
  vodRelationCache.set(vod.id, vod.relations || [])
  vodPopularityCache.set(
    vod.id,
    Object.fromEntries(VOD_POPULARITY_FIELDS.map((field) => [field.write, Number(vod[field.write] ?? 0)])),
  )
  const playGroups = sourcesToPlayGroups(vod.play_sources)
  const downGroups = sourcesToPlayGroups(vod.down_sources)
  const play = serializePlayGroups(playGroups)
  const down = serializePlayGroups(downGroups)
  const plots = vod.plots || []
  return {
    vod_id: vod.id,
    type_id: vod.type_id,
    vod_name: vod.name,
    vod_sub: vod.sub || '',
    vod_en: vod.en || '',
    vod_letter: vod.letter || '',
    vod_status: vod.status,
    vod_level: vod.level ?? 0,
    vod_lock: vod.is_locked ?? 0,
    vod_isend: vod.is_end ?? 1,
    vod_copyright: vod.copyright ?? 0,
    vod_color: vod.color || '',
    vod_pic: vod.pic || '',
    vod_pic_thumb: vod.pic_thumb || '',
    vod_pic_slide: vod.pic_slide || '',
    vod_pic_screenshot: screenshotsToText(vod.pic_screenshot),
    vod_blurb: vod.blurb || '',
    vod_content: vod.content || '',
    vod_remarks: vod.remarks || '',
    vod_hits: vod.hits ?? 0,
    vod_hits_day: vod.hits_day ?? 0,
    vod_hits_week: vod.hits_week ?? 0,
    vod_hits_month: vod.hits_month ?? 0,
    vod_up: vod.up ?? 0,
    vod_down: vod.down ?? 0,
    vod_actor: joinCsv(vod.persons?.actor),
    vod_director: joinCsv(vod.persons?.director),
    vod_writer: joinCsv(vod.persons?.writer),
    vod_behind: joinCsv(vod.persons?.behind),
    vod_area: vod.area || '',
    vod_lang: vod.lang || '',
    vod_year: vod.year != null ? String(vod.year) : '',
    vod_tag: joinCsv(vod.tags),
    vod_class: joinCsv(vod.classes),
    vod_douban_id: vod.douban_id != null ? String(vod.douban_id) : '',
    vod_douban_score: vod.douban_score != null ? String(vod.douban_score) : '',
    // ：关联视频 / 关联文章读 `relations`；`reurl` 是外链地址，不再借给「关联视频」。
    ...relationsToFields(vod.relations, VOD_RELATION_FIELDS),
    vod_publish_time: formatPublishedAt(vod.published_at),
    vod_pubdate: vod.pubdate || '',
    vod_total: vod.total ?? 0,
    vod_serial: vod.serial || '',
    vod_tv: vod.tv || '',
    vod_weekday: vod.weekday || '',
    vod_duration: vod.duration || '',
    vod_version: vod.version || '',
    vod_state: vod.state || '',
    vod_author: vod.author || '',
    vod_jumpurl: vod.jump_url || '',
    vod_trysee: vod.try_see ?? 0,
    vod_play_from: play.from,
    vod_play_url: play.url,
    vod_play_note: play.note,
    vod_play_server: play.server,
    vod_down_from: down.from,
    vod_down_url: down.url,
    vod_down_note: down.note,
    vod_down_server: down.server,
    vod_plot_name: plots.map((p) => p.name || '').join('$$$'),
    vod_plot_detail: plots.map((p) => p.detail || '').join('$$$'),
    vod_points: vod.points ?? 0,
    vod_points_play: vod.points_play ?? 0,
    vod_points_down: vod.points_down ?? 0,
    vod_pwd: vod.pwd || '',
    vod_pwd_url: vod.pwd_url || '',
    vod_pwd_play: vod.pwd_play || '',
    vod_pwd_play_url: vod.pwd_play_url || '',
    vod_pwd_down: vod.pwd_down || '',
    vod_pwd_down_url: vod.pwd_down_url || '',
    vod_audit_remark: vod.audit_remark || '',
    vod_tpl: vod.tpl || '',
    vod_tpl_play: vod.tpl_play || '',
    vod_tpl_down: vod.tpl_down || '',
    play_groups: playGroups,
    down_groups: downGroups,
  }
}

export function mapV11VodDetail(vod: V11VodDetail): VodInfoResult {
  return { info: v11VodToRow(vod), i18n: (vod as { i18n?: unknown }).i18n }
}

export function rowToV11WritePayload(payload: Record<string, unknown>, isUpdate: boolean): Record<string, unknown> {
  const playGroups =
    (payload.play_groups as PlayUrlRow[] | undefined) ||
    parsePlayGroups(
      String(payload.vod_play_from || ''),
      String(payload.vod_play_url || ''),
      String(payload.vod_play_note || ''),
      String(payload.vod_play_server || ''),
    )
  const downGroups =
    (payload.down_groups as PlayUrlRow[] | undefined) ||
    parsePlayGroups(
      String(payload.vod_down_from || ''),
      String(payload.vod_down_url || ''),
      String(payload.vod_down_note || ''),
      String(payload.vod_down_server || ''),
    )

  const plotNameRaw = String(payload.vod_plot_name || '')
  const plotDetailRaw = String(payload.vod_plot_detail || '')
  const plotNames = plotNameRaw ? plotNameRaw.split('$$$') : []
  const plotDetails = plotDetailRaw ? plotDetailRaw.split('$$$') : []
  const plots =
    plotNames.length > 0
      ? plotNames.map((name, i) => ({ name, detail: plotDetails[i] || '' }))
      : plotDetailRaw || plotNameRaw
        ? [{ name: plotNames[0] || '', detail: plotDetails[0] || '' }]
        : []

  const status = Number(payload.vod_status ?? 1)
  const body: Record<string, unknown> = {
    type_id: Number(payload.type_id || 0),
    name: String(payload.vod_name || '').trim(),
    sub: String(payload.vod_sub || ''),
    en: String(payload.vod_en || ''),
    letter: String(payload.vod_letter || ''),
    color: String(payload.vod_color || ''),
    status,
    level: Number(payload.vod_level ?? 0),
    is_locked: Number(payload.vod_lock ?? 0),
    is_end: Number(payload.vod_isend ?? 1),
    copyright: Number(payload.vod_copyright ?? 0),
    pic: String(payload.vod_pic || ''),
    pic_thumb: String(payload.vod_pic_thumb || ''),
    pic_slide: String(payload.vod_pic_slide || ''),
    pic_screenshot: screenshotsFromText(payload.vod_pic_screenshot),
    blurb: String(payload.vod_blurb || ''),
    remarks: String(payload.vod_remarks || ''),
    content: String(payload.vod_content || ''),
    pubdate: String(payload.vod_pubdate || ''),
    total: Number(payload.vod_total ?? 0),
    serial: String(payload.vod_serial || ''),
    tv: String(payload.vod_tv || ''),
    weekday: String(payload.vod_weekday || ''),
    duration: String(payload.vod_duration || ''),
    version: String(payload.vod_version || ''),
    state: String(payload.vod_state || ''),
    author: String(payload.vod_author || ''),
    jump_url: String(payload.vod_jumpurl || ''),
    try_see: Number(payload.vod_trysee ?? 0),
    area: String(payload.vod_area || ''),
    lang: String(payload.vod_lang || ''),
    tpl: String(payload.vod_tpl || ''),
    tpl_play: String(payload.vod_tpl_play || ''),
    tpl_down: String(payload.vod_tpl_down || ''),
    points: Number(payload.vod_points ?? 0),
    points_play: Number(payload.vod_points_play ?? 0),
    points_down: Number(payload.vod_points_down ?? 0),
    pwd: String(payload.vod_pwd || ''),
    pwd_url: String(payload.vod_pwd_url || ''),
    pwd_play: String(payload.vod_pwd_play ?? ''),
    pwd_play_url: String(payload.vod_pwd_play_url || ''),
    pwd_down: String(payload.vod_pwd_down || ''),
    pwd_down_url: String(payload.vod_pwd_down_url || ''),
    audit_remark: String(payload.vod_audit_remark || ''),
    tags: splitCsv(payload.vod_tag),
    classes: splitCsv(payload.vod_class),
    play_sources: playGroupsToSources(playGroups),
    down_sources: playGroupsToSources(downGroups),
    persons: {
      actor: splitCsv(payload.vod_actor),
      director: splitCsv(payload.vod_director),
      writer: splitCsv(payload.vod_writer),
      behind: splitCsv(payload.vod_behind),
    },
    plots,
  }

  const year = Number(payload.vod_year)
  if (payload.vod_year !== '' && payload.vod_year != null && !Number.isNaN(year)) {
    body.year = year
  }

  const doubanId = Number(payload.vod_douban_id)
  if (payload.vod_douban_id !== '' && payload.vod_douban_id != null && !Number.isNaN(doubanId)) {
    body.douban_id = doubanId
  }

  const doubanScore = Number(payload.vod_douban_score)
  if (payload.vod_douban_score !== '' && payload.vod_douban_score != null && !Number.isNaN(doubanScore)) {
    body.douban_score = doubanScore
  }

  const vodId = Number(payload.vod_id || 0)
  try {
    Object.assign(body, vodPopularityPayload(payload, vodPopularityCache.get(vodId)))
  } catch (e) {
    if (e instanceof VodPopularityInputError) {
      // 先按完整格式与列宽上限校验，非法输入在这里明确报错，不能静默当成「未改」。
      throw new TypeError(tr('api.vod.popularityInvalid', { max: e.field.max }))
    }
    throw e
  }

  const relations = relationsFromFields(payload, VOD_RELATION_FIELDS, vodRelationCache.get(vodId))
  if (relations) body.relations = relations

  if (status === 4) {
    const publishedAt = parsePublishedAtInput(payload.vod_publish_time)
    if (publishedAt) body.published_at = publishedAt
  }

  if (!isUpdate) {
    if (!body.name) {
      throw new Error(tr('api.vod.nameRequired'))
    }
  }

  return withUptime(withI18n(body, payload), payload)
}

export type VodListQuery = {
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
  role?: string
  points?: string
  plot?: string
  isend?: string
  copyright?: string
  order?: string
  check?: string
  player?: string
}

const V11_ORDER_MAP: Record<string, string> = {
  vod_time: 'updated_at',
  vod_id: 'id',
  vod_hits: 'hits',
  vod_hits_day: 'hits_day',
  vod_hits_week: 'hits_week',
  vod_hits_month: 'hits_month',
}

/** 2C 服务端筛选参数（2B 会忽略未知项；2C 落地后生效） */
export function toV11VodListQuery(params: VodListQuery, page: number, perPage: number, recycle: number) {
  const query: Record<string, string | number> = {
    page,
    per_page: perPage,
    recycle,
  }
  if (params.type) query.type_id = Number(params.type)
  if (params.status != null && params.status !== '') query.status = Number(params.status)
  if (params.level != null && params.level !== '') query.level = Number(params.level)
  if (params.lock != null && params.lock !== '') query.is_locked = Number(params.lock)
  if (params.wd?.trim()) query.wd = params.wd.trim()
  const pic = mapPicFilter(params.pic)
  if (pic) query.pic = pic
  if (params.repeat === '1') query.repeat = 1
  if (params.url === '1') query.url = 1
  if (params.role === '0' || params.role === '1') query.role = Number(params.role)
  if (params.points === '1') query.has_points = 1
  if (params.plot === '1') query.has_plot = 1
  if (params.isend != null && params.isend !== '') query.is_end = Number(params.isend)
  if (params.copyright != null && params.copyright !== '') query.copyright = Number(params.copyright)
  if (params.order && V11_ORDER_MAP[params.order]) query.order = V11_ORDER_MAP[params.order]
  if (params.check != null && params.check !== '') query.check = Number(params.check)
  if (params.player?.trim()) query.player = params.player.trim()
  return query
}

const V11_VOD_REPLACE_FIELD: Record<string, string> = {
  vod_name: 'name',
  vod_sub: 'sub',
  vod_en: 'en',
  vod_actor: 'actor',
  vod_director: 'director',
  vod_blurb: 'blurb',
  vod_remarks: 'remarks',
  vod_content: 'content',
}

export function buildV11VodBatchFilter(payload: Record<string, unknown>, recycle = 0): Record<string, unknown> {
  const q = toV11VodListQuery(payload as VodListQuery, 1, 20, recycle)
  const filter: Record<string, unknown> = {}
  for (const [key, val] of Object.entries(q)) {
    if (key === 'page' || key === 'per_page' || key === 'order') continue
    if (val !== '' && val != null) filter[key] = val
  }
  if (!('recycle' in filter)) filter.recycle = recycle
  return filter
}

export function buildV11VodBatchBody(payload: Record<string, unknown>): Record<string, unknown> {
  const ckDel = payload.ck_del
  if (ckDel === 1 || ckDel === '1') {
    return { filter: buildV11VodBatchFilter(payload, 0), recycle: true }
  }
  if (ckDel === 4 || ckDel === '4') {
    return { filter: buildV11VodBatchFilter(payload, 1), delete: true }
  }

  const body: Record<string, unknown> = {
    filter: buildV11VodBatchFilter(payload, 0),
  }
  const set: Record<string, unknown> = {}
  if (payload.ck_level) set.level = Number(payload.val_level ?? 0)
  if (payload.ck_status) {
    set.status = Number(payload.val_status ?? 1)
    // 驳回带理由、定时带发布时间，否则后端 422
    if (set.status === 2) set.audit_remark = String(payload.val_remark ?? '')
    if (set.status === 4) set.published_at = String(payload.val_published_at ?? '')
  }
  if (payload.ck_lock) set.is_locked = Number(payload.val_lock ?? 0)
  if (payload.ck_type) set.type_id = Number(payload.val_type ?? 1)
  if (payload.ck_hits) {
    set.hits_random = {
      min: Number(payload.val_hits_min ?? 0),
      max: Number(payload.val_hits_max ?? 0),
    }
  }
  if (Object.keys(set).length) body.set = set
  // v10 `ck_play`：把来源 from 的播放组改成 to
  if (payload.ck_play && payload.val_play_from && payload.val_play_to) {
    body.rename_play_flag = { from: String(payload.val_play_from), to: String(payload.val_play_to) }
  }

  if (payload.ck_replace) {
    const fieldKey = String(payload.replace_field || 'vod_name')
    const field = V11_VOD_REPLACE_FIELD[fieldKey]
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

export function fetchVodList(params: {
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
  role?: string
  points?: string
  plot?: string
  isend?: string
  copyright?: string
  order?: string
  check?: string
  player?: string
}) {

const recycle = params.recycle === '1' ? 1 : 0
const page = params.page ?? 1
const limit = params.limit ?? 20
return http
  .get<Parameters<typeof mapV11VodList>[0]>('/admin/vods', {
    params: toV11VodListQuery(params, page, limit, recycle),
  })
  .then(mapV11VodList)
}
export function fetchVodInfo(id?: number | string): Promise<VodInfoResult> {

const numId = id != null && id !== '' ? Number(id) : 0
if (numId > 0) {
  return http
    .get<Parameters<typeof mapV11VodDetail>[0]>(`/admin/vods/${numId}`)
    .then(mapV11VodDetail)
}
return Promise.resolve({ info: { vod_id: 0, vod_status: 1 } } satisfies VodInfoResult)
  

}
export async function saveVod(payload: Record<string, unknown>) {

const id = Number(payload.vod_id || 0)
const body = rowToV11WritePayload(payload, id > 0)
if (id > 0) {
  const data = await http.put<Parameters<typeof v11VodToRow>[0]>(`/admin/vods/${id}`, body)
  return v11VodToRow(data)
}

const data = await http.post<Parameters<typeof v11VodToRow>[0]>('/admin/vods', body)
return v11VodToRow(data)
  

}

export type AiSeoGenerateResult = Record<string, unknown>

export function generateVodSeo(id: number | string) {
  return http.post<AiSeoGenerateResult>(`/admin/ai/content/1/${Number(id)}/seo`, {})
}

export function generateVodCover(id: number | string, extraPrompt = '') {
  return http.post<AiSeoGenerateResult>(`/admin/ai/vods/${Number(id)}/cover`, { extra_prompt: extraPrompt })
}

export function revertVodCover(id: number | string) {
  return http.delete<AiSeoGenerateResult>(`/admin/ai/vods/${Number(id)}/cover`)
}
export async function deleteVods(ids: Array<number | string> | string, purge = false) {

const idList = normalizeIds(ids)
if (!idList.length) return null
if (purge) {
  return http.delete<{ deleted: number }>('/admin/vods', { ids: idList })
}
return http.post<{ updated: number }>('/admin/vods/recycle', { ids: idList })
  

}
export async function restoreVods(ids: Array<number | string> | string) {

const idList = normalizeIds(ids)
if (!idList.length) return null
return http.post<{ updated: number }>('/admin/vods/restore', { ids: idList })
  

}
const V11_PATCH_FIELD_MAP: Record<string, string> = {
  vod_status: 'status',
  vod_lock: 'is_locked',
  vod_level: 'level',
  type_id: 'type_id',
  vod_copyright: 'copyright',
}

export async function patchVodField(
  ids: Array<number | string> | string,
  col: 'vod_status' | 'vod_lock' | 'vod_level' | 'vod_hits' | 'type_id' | 'vod_copyright',
  val: string | number,
  range?: { start?: string | number; end?: string | number },
  status?: { remark?: string; publishedAt?: string },
) {

const idList = normalizeIds(ids)
if (!idList.length) return null
if (col === 'vod_hits') {
  await http.post('/admin/vods/batch', {
    ids: idList,
    set: { hits_random: hitsRandomRange(val, range) },
  })
  return null
}
const field = V11_PATCH_FIELD_MAP[col]
if (!field) {
  throw new Error(tr('api.common.err.fieldUnsupported'))
}
const set: Record<string, unknown> = { [field]: Number(val) }
// v10 `Vod.php` field()：驳回带理由、定时带发布时间
if (col === 'vod_status' && Number(val) === 2) set.audit_remark = status?.remark ?? ''
if (col === 'vod_status' && Number(val) === 4) set.published_at = status?.publishedAt ?? ''
await http.post('/admin/vods/batch', {
  ids: idList,
  set,
})
return null
  

}
export async function submitVodBatch(
  payload: Record<string, unknown>,
  onProgress?: (task: ContentBatchTask) => void,
): Promise<VodBatchResult> {

const body = buildV11VodBatchBody(payload)
const res = await postContentBatch('vod', body, onProgress)
const ckDel = payload.ck_del
if (ckDel === 1 || ckDel === '1') {
  return { affected: res.updated, message: tr('api.vod.trashed', { matched: res.matched, updated: res.updated }) }
}
if (ckDel === 4 || ckDel === '4') {
  return { affected: res.updated, message: tr('api.vod.purged', { matched: res.matched, updated: res.updated }) }
}
return {
  affected: res.updated,
  message: batchUpdateMessage(res),
}
  

}
export function replaceVodSourceFlag(oldCode: string, newCode: string, scope: 'play' | 'down' | 'both' = 'both') {
  return http.post<{ play: number; down: number }>('/admin/vods/replace-flag', {
    old: oldCode,
    new: newCode,
    scope,
  })
}
