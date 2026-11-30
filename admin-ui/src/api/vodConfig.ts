/**
 * 视频配置列表（服务器组 / 播放器 / 下载器）
 */
import { http } from '@/adapters/http'
import { tr } from '@/api/i18nLabels'

/** 编辑表单里一种语言的译文（与 v10 `content_lang[lang]` 同名：show/des/tip） */
export type VodConfigLangEntry = { show?: string; des?: string; tip?: string }

export type VodConfigRow = {
  from: string
  /** v10 `show`：播放器/下载器 `show_name`，服务器组 `name` */
  show: string
  /** v10 `des`：`options.description` */
  des: string
  /** v10 `tip`：播放器 `tip` 列，服务器组/下载器 `options.tip` */
  tip: string
  sort: number | string
  status: number | string
  id?: string
  ps?: number | string
  target?: string
  parse?: string
  /** 播放器 JS 源码（`options.js`，v10 `static/player/<from>.js`）；其它两种不用 */
  code?: string
  /** 播放器/下载器的内部名 `name`：编辑时原样回带，新建时等于编码 */
  name?: string
  /** 非默认语言译文（表单形状），保存时换回 `options.i18n` */
  i18n?: Record<string, VodConfigLangEntry>
  /** 读到的原 options：PUT 整体替换 options，表单没有的键原样回带 */
  rawOptions?: Record<string, unknown>
}

export type VodConfigListResult = {
  list: VodConfigRow[]
  title?: string
}

export type VodConfigInfoResult = {
  info: Partial<VodConfigRow>
  title?: string
}

export type VodConfigModule = 'vodserver' | 'vodplayer' | 'voddowner'

function v11Base(module: VodConfigModule) {
  return `/admin/${vodModuleToV11(module)}`
}

/* v11 OpenAPI ↔ UI */
export type V11DictModule = 'players' | 'play-servers' | 'downloaders'

export function vodModuleToV11(module: VodConfigModule): V11DictModule {
  if (module === 'vodplayer') return 'players'
  if (module === 'vodserver') return 'play-servers'
  return 'downloaders'
}

type V11Options = Record<string, unknown> & {
  description?: string
  tip?: string
  js?: string
  target?: number
  is_parse?: number
  parse_url?: string
  i18n?: Record<string, Record<string, string>> | Record<string, never> | unknown[]
}

type V11Player = {
  code: string
  name: string
  show_name: string
  status: number
  sort: number
  target?: number
  parse_url?: string
  is_parse?: number
  tip?: string
  options?: V11Options
}

type V11PlayServer = {
  code: string
  name: string
  status: number
  sort: number
  options?: V11Options
}

type V11Downloader = {
  code: string
  name: string
  show_name: string
  status: number
  sort: number
  options?: V11Options
}

/** `options.i18n` 子键：show 在服务器组是 `name`，另两种是 `show_name` */
function showKeyOf(module: VodConfigModule) {
  return module === 'vodserver' ? 'name' : 'show_name'
}

function i18nToForm(module: VodConfigModule, raw: V11Options['i18n']): Record<string, VodConfigLangEntry> {
  const out: Record<string, VodConfigLangEntry> = {}
  if (!raw || typeof raw !== 'object' || Array.isArray(raw)) return out
  const showKey = showKeyOf(module)
  for (const [lang, entry] of Object.entries(raw as Record<string, Record<string, string>>)) {
    if (!entry || typeof entry !== 'object') continue
    out[lang] = { show: entry[showKey] ?? '', des: entry.description ?? '', tip: entry.tip ?? '' }
  }
  return out
}

function i18nFromForm(module: VodConfigModule, form: unknown): Record<string, Record<string, string>> {
  const out: Record<string, Record<string, string>> = {}
  if (!form || typeof form !== 'object' || Array.isArray(form)) return out
  const showKey = showKeyOf(module)
  for (const [lang, entry] of Object.entries(form as Record<string, VodConfigLangEntry>)) {
    const mapped: Record<string, string> = {}
    const show = String(entry?.show ?? '').trim()
    const des = String(entry?.des ?? '').trim()
    const tip = String(entry?.tip ?? '').trim()
    if (show) mapped[showKey] = show
    if (des) mapped.description = des
    if (tip) mapped.tip = tip
    if (Object.keys(mapped).length) out[lang] = mapped
  }
  return out
}

function optionsOf(item: { options?: V11Options }): V11Options {
  return item.options && typeof item.options === 'object' ? { ...item.options } : {}
}

function playerToRow(item: V11Player): VodConfigRow {
  const options = optionsOf(item)
  return {
    from: item.code,
    show: item.show_name || item.name,
    des: String(options.description ?? ''),
    tip: item.tip || '',
    sort: item.sort,
    status: item.status,
    target: Number(item.target) === 1 ? '_blank' : '_self',
    parse: item.parse_url || '',
    ps: item.is_parse ?? 0,
    code: String(options.js ?? ''),
    name: item.name,
    i18n: i18nToForm('vodplayer', options.i18n),
    rawOptions: options,
  }
}

function playServerToRow(item: V11PlayServer): VodConfigRow {
  const options = optionsOf(item)
  return {
    from: item.code,
    show: item.name,
    des: String(options.description ?? ''),
    tip: String(options.tip ?? ''),
    sort: item.sort,
    status: item.status,
    name: item.name,
    i18n: i18nToForm('vodserver', options.i18n),
    rawOptions: options,
  }
}

function downloaderToRow(item: V11Downloader): VodConfigRow {
  const options = optionsOf(item)
  return {
    from: item.code,
    show: item.show_name || item.name,
    des: String(options.description ?? ''),
    /** v10 下载器的 `tip/target/ps/parse` 存在 `options` */
    tip: String(options.tip ?? ''),
    sort: item.sort,
    status: item.status,
    target: Number(options.target) === 1 ? '_blank' : '_self',
    parse: String(options.parse_url ?? ''),
    ps: options.is_parse ?? 0,
    name: item.name,
    i18n: i18nToForm('voddowner', options.i18n),
    rawOptions: options,
  }
}

export function mapV11DictList(
  module: VodConfigModule,
  data: { items: unknown[] },
): VodConfigListResult {
  const items = data.items || []
  let list: VodConfigRow[] = []
  if (module === 'vodplayer') {
    list = (items as V11Player[]).map(playerToRow)
  } else if (module === 'vodserver') {
    list = (items as V11PlayServer[]).map(playServerToRow)
  } else {
    list = (items as V11Downloader[]).map(downloaderToRow)
  }
  return { list }
}

export function mapV11DictDetail(module: VodConfigModule, data: Record<string, unknown>) {
  if (module === 'vodplayer') {
    return { info: playerToRow(data as V11Player) }
  }
  if (module === 'vodserver') {
    return { info: playServerToRow(data as V11PlayServer) }
  }
  return { info: downloaderToRow(data as V11Downloader) }
}

/** 编辑时回带的原 options（新建时为空对象）；服务端 PUT 整体替换 options */
function rawOptionsOf(row: Record<string, unknown>): Record<string, unknown> {
  const raw = row.rawOptions
  return raw && typeof raw === 'object' && !Array.isArray(raw) ? { ...(raw as Record<string, unknown>) } : {}
}

/** 内部名：编辑时保持原值，新建时等于编码 */
function internalNameOf(row: Record<string, unknown>): unknown {
  return String(row.name ?? '').trim() || row.from
}

export function rowToV11PlayerWrite(row: Record<string, unknown>) {
  return {
    code: row.from,
    name: internalNameOf(row),
    show_name: row.show,
    status: Number(row.status ?? 1),
    sort: Number(row.sort ?? 0),
    target: row.target === '_blank' ? 1 : 0,
    parse_url: row.parse || '',
    is_parse: Number(row.ps ?? 0),
    tip: row.tip || '',
    options: {
      ...rawOptionsOf(row),
      description: String(row.des ?? ''),
      js: String(row.code ?? ''),
      i18n: i18nFromForm('vodplayer', row.i18n),
    },
  }
}

export function rowToV11PlayServerWrite(row: Record<string, unknown>) {
  return {
    code: row.from,
    name: row.show || row.from,
    status: Number(row.status ?? 1),
    sort: Number(row.sort ?? 0),
    options: {
      ...rawOptionsOf(row),
      description: String(row.des ?? ''),
      tip: String(row.tip ?? ''),
      i18n: i18nFromForm('vodserver', row.i18n),
    },
  }
}

export function rowToV11DownloaderWrite(row: Record<string, unknown>) {
  return {
    code: row.from,
    name: internalNameOf(row),
    show_name: row.show,
    status: Number(row.status ?? 1),
    sort: Number(row.sort ?? 0),
    options: {
      ...rawOptionsOf(row),
      description: String(row.des ?? ''),
      tip: String(row.tip ?? ''),
      target: row.target === '_blank' ? 1 : 0,
      is_parse: Number(row.ps ?? 0),
      parse_url: String(row.parse ?? ''),
      i18n: i18nFromForm('voddowner', row.i18n),
    },
  }
}

export function rowToV11DictWrite(module: VodConfigModule, row: Record<string, unknown>) {
  if (module === 'vodplayer') return rowToV11PlayerWrite(row)
  if (module === 'vodserver') return rowToV11PlayServerWrite(row)
  return rowToV11DownloaderWrite(row)
}

/** 按页取全量（每页 100，接口上限），列表与影片编辑页下拉都不截断 */
export async function fetchVodConfigList(module: VodConfigModule): Promise<VodConfigListResult> {
  const items: unknown[] = []
  for (let page = 1; page <= 1000; page++) {
    const data = await http.get<{ items: unknown[]; pagination?: { total_pages?: number } }>(v11Base(module), {
      params: { page, per_page: 100 },
    })
    items.push(...(data.items || []))
    if (page >= (data.pagination?.total_pages ?? 1)) break
  }
  return mapV11DictList(module, { items })
}

export function fetchVodConfigInfo(module: VodConfigModule, id?: string) {
  const code = id || ''
  return http
    .get<Record<string, unknown>>(`${v11Base(module)}/${encodeURIComponent(code)}`)
    .then((data) => mapV11DictDetail(module, data))
}

export async function saveVodConfig(module: VodConfigModule, payload: Record<string, unknown>) {
  const code = String(payload.from || '')
  const body = rowToV11DictWrite(module, payload)
  const isEdit = Boolean(payload.__edit)
  if (isEdit && code) {
    await http.put(`${v11Base(module)}/${encodeURIComponent(code)}`, body)
  } else {
    await http.post(v11Base(module), body)
  }
  return null
}

export function deleteVodConfig(module: VodConfigModule, ids: string | string[]) {
  const codes = Array.isArray(ids) ? ids : String(ids).split(',')
  return http.delete<null>(v11Base(module), { codes } as Record<string, unknown>)
}

export type VodConfigBatchDeleteResult = {
  deleted: string[]
  skipped: { code: string; reason: 'in_use' | 'not_found' }[]
}

/** 批量删除：被影片线路引用的、不存在的跳过并列出 */
export function batchDeleteVodConfig(module: VodConfigModule, codes: string[]) {
  return http.post<VodConfigBatchDeleteResult>(`${v11Base(module)}/batch-delete`, { codes })
}

/** 逐条排序一次提交 */
export function saveVodConfigSorts(module: VodConfigModule, items: { code: string; sort: number }[]) {
  return http.patch<{ updated: number }>(`${v11Base(module)}/sorts`, { items })
}

/** 批量启停 / 开关解析（`ps` 写播放器 `is_parse` 列、下载器 `options.is_parse`） */
export function patchVodConfigField(
  module: VodConfigModule,
  ids: string | string[],
  col: 'status' | 'ps',
  val: '0' | '1',
) {
  const codes = Array.isArray(ids) ? ids : String(ids).split(',')
  const body = col === 'status' ? { codes, status: Number(val) } : { codes, is_parse: Number(val) }
  return http.patch<{ updated: number }>(`${v11Base(module)}/batch`, body)
}

/** 播放器批量设解析接口 */
export function patchVodPlayerParseUrl(codes: string[], parseUrl: string) {
  return http.patch<{ updated: number }>(`${v11Base('vodplayer')}/batch`, { codes, parse_url: parseUrl })
}

export type VodConfigExportFormat = 'v10' | 'v11'

/** 导出：v10 后台格式（base64，可导回 v10）或 v11 JSON；返回下载用的文件名与内容 */
export async function exportVodConfig(module: VodConfigModule, code: string, format: VodConfigExportFormat = 'v10') {
  const path = `${v11Base(module)}/${encodeURIComponent(code)}/export`
  if (format === 'v10') {
    return http.get<{ content: string; filename: string }>(path, { params: { format: 'v10' } })
  }
  const data = await http.get<Record<string, unknown>>(path)
  return { content: JSON.stringify(data, null, 2), filename: `${code}.json` }
}

/** @deprecated 使用 exportVodConfig('vodplayer', code) */
export function exportVodPlayer(id: string) {
  return exportVodConfig('vodplayer', id)
}

export type ContentLangConfig = { default: string; enabled: string[] }

const ALL_CONTENT_LANGS = ['zh-Hans', 'zh-Hant', 'en', 'ja', 'ko', 'de', 'es', 'fr', 'pt']

/** 站点内容语言；读不到（无 config.read 权限等）时按九种语言、默认 zh-Hans 兜底 */
export async function fetchContentLangs(): Promise<ContentLangConfig> {
  try {
    const data = await http.get<{ default?: string; enabled?: string[] }>('/admin/config/lang')
    const def = String(data.default || 'zh-Hans')
    const enabled = Array.isArray(data.enabled) && data.enabled.length ? data.enabled.map(String) : ALL_CONTENT_LANGS
    return { default: def, enabled }
  } catch {
    return { default: 'zh-Hans', enabled: ALL_CONTENT_LANGS }
  }
}

/** 编辑页「翻译」按钮（同 v10 `contentLangTranslate()`），译文不入库 */
export async function translateDictText(text: string, to: string, from: string, contentType: VodConfigModule) {
  const data = await http.post<{ text: string }>('/admin/content-i18n/translate', {
    text,
    to,
    from,
    content_type: contentType,
  })
  return data.text
}

export function parseV11DictImportBody(fileContent: string): Record<string, unknown> {
  const raw = String(fileContent || '').trim()
  if (!raw) throw new Error(tr('api.vodConfig.importEmpty'))
  try {
    const parsed = JSON.parse(raw) as Record<string, unknown>
    if (parsed.v10_base64 != null || parsed.code != null || parsed.from != null) {
      return parsed
    }
  } catch {
    /* 非 JSON，按 v10 base64 导出 */
  }
  return { v10_base64: raw.replace(/\s+/g, '') }
}

/** 导入播放器/服务器/下载器（原生 JSON 或 v10 base64 导出文本） */
export async function importVodConfig(module: VodConfigModule, fileContent: string) {
  await http.post(`${v11Base(module)}/import`, parseV11DictImportBody(fileContent))
  return { message: tr('api.vodConfig.importOk') }
}

/** @deprecated 使用 importVodConfig('vodplayer', content) */
export async function importVodPlayer(fileContent: string) {
  return importVodConfig('vodplayer', fileContent)
}
