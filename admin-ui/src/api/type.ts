/**
 * 分类模块 API
 */
import { http } from '@/adapters/http'
import { tr } from '@/api/i18nLabels'

export type TypeRow = {
  type_id: number
  type_pid: number
  type_name: string
  type_en: string
  type_sort: number | string
  type_mid: number | string
  type_status: number | string
  type_tpl: string
  type_tpl_list: string
  type_tpl_detail: string
  type_tpl_play?: string
  type_tpl_down?: string
  type_logo?: string
  type_pic?: string
  type_jumpurl?: string
  /** 详情接口的 `seo_key` / `seo_des` / `seo_title`，写入侧同名键，回填缺一即会在保存时被清空 */
  type_key?: string
  type_des?: string
  type_title?: string
  /** 分类自己的扩展选项（`extend`，v10 `type_extend`），值为英文逗号分隔串；未加载过（列表行）时为 undefined，保存时不提交 */
  type_extend?: Record<string, string>
  cc?: number
  children?: TypeRow[]
}

export type TypeListResult = {
  list: TypeRow[]
  total: number
  title?: string
  midOptions?: { label: string; value: number }[]
}

export type TypeI18nEntry = {
  name: string
  seo_key: string
  seo_des: string
  seo_title: string
  status: number
  source: string
  translated: boolean
}

export type TypeInfoResult = {
  info: Partial<TypeRow>
  parents: { type_id: number; type_name: string; type_mid: number }[]
  title?: string
  i18n?: Record<string, TypeI18nEntry>
  seo_key?: string
  seo_des?: string
  seo_title?: string
  extend?: Record<string, unknown>
}

export type TypeExtendResult = {
  mid: number
  extend: Record<string, string[]>
}

export const TYPE_I18N_LANGS = [
  { code: 'zh-Hans', label: '简体中文' }, // i18n-ignore：语言自称
  { code: 'zh-Hant', label: '繁體中文' }, // i18n-ignore：语言自称
  { code: 'en', label: 'English' },
  { code: 'ja', label: '日本語' }, // i18n-ignore：语言自称
  { code: 'ko', label: '한국어' },
  { code: 'de', label: 'Deutsch' },
  { code: 'es', label: 'Español' },
  { code: 'fr', label: 'Français' },
  { code: 'pt', label: 'Português' },
] as const

export const TYPE_MID_OPTIONS = [
  { get label() { return tr('api.common.mod.vod') }, value: 1 },
  { get label() { return tr('api.common.mod.art') }, value: 2 },
  { get label() { return tr('api.common.mod.actor') }, value: 8 },
  { get label() { return tr('api.common.mod.website') }, value: 11 },
  { get label() { return tr('api.common.mod.manga') }, value: 12 },
]

/** 重复分类预览里的一个分组（同名、同父、同模块） */
export type TypeDuplicateGroup = {
  name: string
  pid: number
  mid: number
  recommended_keep: number
  items: Array<{
    id: number
    en: string
    sort: number
    content_count: number
    child_count: number
    maintained: boolean
  }>
}

/**
 * 重复分类预览（`GET /admin/types/duplicates`，两步式清理第一步，只读）：
 * 判重维度 `name + pid + mid`，每组给 `recommended_keep`（已维护优先，其次引用量大，最后 id 小）。
 */
export async function fetchTypeDuplicates(): Promise<TypeDuplicateGroup[]> {
  const data = (await http.get<{ groups?: TypeDuplicateGroup[] }>('/admin/types/duplicates')) as unknown as {
    groups?: TypeDuplicateGroup[]
  }
  return Array.isArray(data?.groups) ? data.groups : []
}

/**
 * 重复分类清理（第二步，`POST /admin/types/duplicates/clean`）：把 `delete_ids` 下的
 * 内容/子分类/union 引用改指向 `keep_id` 后删除这些分类；统计先写 `type_clean_backup`（同事务）。
 */
export function cleanTypeDuplicates(actions: Array<{ keep_id: number; delete_ids: number[] }>): Promise<{
  deleted: number
  repointed_content: number
  repointed_children: number
  backup_id: number
}> {
  return http.post('/admin/types/duplicates/clean', { actions }) as Promise<{
    deleted: number
    repointed_content: number
    repointed_children: number
    backup_id: number
  }>
}

export function midLabel(mid: number | string) {
  const n = Number(mid)
  return TYPE_MID_OPTIONS.find((o) => o.value === n)?.label || String(mid)
}


/* v11 OpenAPI ↔ UI */
type V11TypeNode = {
  id: number
  name: string
  en: string
  sort: number
  mid: number
  pid: number
  status: number
  tpl: string
  tpl_list: string
  tpl_detail: string
  tpl_play?: string
  tpl_down?: string
  logo?: string
  pic?: string
  jump_url?: string
  cc?: number
  children?: V11TypeNode[]
}

export function v11TypeToRow(node: V11TypeNode): TypeRow {
  const row: TypeRow = {
    type_id: node.id,
    type_pid: node.pid,
    type_name: node.name,
    type_en: node.en,
    type_sort: node.sort,
    type_mid: node.mid,
    type_status: node.status,
    type_tpl: node.tpl || '',
    type_tpl_list: node.tpl_list || '',
    type_tpl_detail: node.tpl_detail || '',
    type_tpl_play: node.tpl_play || '',
    type_tpl_down: node.tpl_down || '',
    type_logo: node.logo || '',
    type_pic: node.pic || '',
    type_jumpurl: node.jump_url || '',
    cc: node.cc ?? 0,
  }
  if (node.children?.length) {
    row.children = node.children.map(v11TypeToRow)
  }
  return row
}

export function mapV11TypeList(data: { items: V11TypeNode[] }): TypeListResult {
  return {
    list: (data.items || []).map(v11TypeToRow),
    total: data.items?.length ?? 0,
  }
}

export type V11TypeI18nEntry = {
  name: string
  seo_key: string
  seo_des: string
  seo_title: string
  status: number
  source: string
  translated: boolean
}

/** 分类封面比例预设 token（对齐 TypeCover::OPTIONS；方案 F 只存 cover） */
export const TYPE_COVER_RATIO_TOKENS = ['3-4', '2-3', '9-16', '20-29', '1-1', '16-9', '69-40'] as const
export type TypeCoverRatioToken = (typeof TYPE_COVER_RATIO_TOKENS)[number]

const COVER_SIDE_MIN = 1
const COVER_SIDE_MAX = 100

function gcdInt(a: number, b: number): number {
  let x = Math.abs(a)
  let y = Math.abs(b)
  while (y !== 0) {
    const t = y
    y = x % y
    x = t
  }
  return x || 1
}

/** 预设 OPTIONS 或合法自定义 w-h / w:h → 最简 w-h；非法返回 '' */
export function parseTypeCoverRatioToken(value: unknown): string {
  if (typeof value !== 'string' && typeof value !== 'number') return ''
  const token = String(value ?? '').trim()
  if (!token || token.includes(',')) return ''
  if ((TYPE_COVER_RATIO_TOKENS as readonly string[]).includes(token)) return token
  const m = /^(\d{1,3})\s*[-:]\s*(\d{1,3})$/.exec(token)
  if (!m) return ''
  let w = Number(m[1])
  let h = Number(m[2])
  if (
    !Number.isInteger(w) ||
    !Number.isInteger(h) ||
    w < COVER_SIDE_MIN ||
    w > COVER_SIDE_MAX ||
    h < COVER_SIDE_MIN ||
    h > COVER_SIDE_MAX
  ) {
    return ''
  }
  const g = gcdInt(w, h)
  w = w / g
  h = h / g
  return `${w}-${h}`
}

export function isTypeCoverRatioToken(value: unknown): value is TypeCoverRatioToken {
  return typeof value === 'string' && (TYPE_COVER_RATIO_TOKENS as readonly string[]).includes(value)
}

/** cover 读写：单 token（预设或自定义）；数组只取首元素；不做筛选键逗号拼/拆；丢弃 cover_orient */
function coverTokenFromExtendValue(value: unknown): string {
  const raw = Array.isArray(value) ? value[0] : value
  return parseTypeCoverRatioToken(raw)
}

/** 详情 `extend`（值可能是串或串数组）→ 表单用的逗号分隔串 */
export function extendToStrings(extend: Record<string, unknown> | undefined): Record<string, string> {
  const out: Record<string, string> = {}
  for (const [key, value] of Object.entries(extend || {})) {
    if (key === 'cover_orient') continue
    if (key === 'cover') {
      const token = coverTokenFromExtendValue(value)
      if (token) out.cover = token
      continue
    }
    if (key === 'layout') {
      const v = String(Array.isArray(value) ? value[0] : value ?? '')
        .trim()
        .toLowerCase()
      if (v === 'cover' || v === 'text') out.layout = v
      continue
    }
    if (Array.isArray(value)) out[key] = value.map((v) => String(v)).join(',')
    else if (typeof value === 'string') out[key] = value
  }
  return out
}

/** 表单 → 写入用 `extend`：去首尾空白，空值的键不提交（等于清除该项，回退到父级/全局） */
export function extendForWrite(extend: Record<string, unknown>): Record<string, string> {
  const out: Record<string, string> = {}
  for (const [key, value] of Object.entries(extend)) {
    if (key === 'cover_orient') continue
    if (key === 'cover') {
      const token = coverTokenFromExtendValue(value)
      if (token) out.cover = token
      continue
    }
    if (key === 'layout') {
      const v = String(value ?? '').trim().toLowerCase()
      if (v === 'cover' || v === 'text') out.layout = v
      continue
    }
    const text = String(value ?? '').trim()
    if (text !== '') out[key] = text
  }
  return out
}

export function mapV11TypeDetail(data: {
  id?: number
  name?: string
  en?: string
  sort?: number
  mid?: number
  pid?: number
  status?: number
  tpl?: string
  tpl_list?: string
  tpl_detail?: string
  tpl_play?: string
  tpl_down?: string
  logo?: string
  pic?: string
  jump_url?: string
  seo_key?: string
  seo_des?: string
  seo_title?: string
  extend?: Record<string, unknown>
  i18n?: Record<string, V11TypeI18nEntry>
  parent_options?: { id: number; name: string; en: string }[]
}): TypeInfoResult {
  const info: Partial<TypeRow> = {
    type_id: data.id,
    type_name: data.name,
    type_en: data.en,
    type_sort: data.sort,
    type_mid: data.mid,
    type_pid: data.pid,
    type_status: data.status,
    type_tpl: data.tpl,
    type_tpl_list: data.tpl_list,
    type_tpl_detail: data.tpl_detail,
    type_tpl_play: data.tpl_play,
    type_tpl_down: data.tpl_down,
    type_logo: data.logo,
    type_pic: data.pic,
    type_jumpurl: data.jump_url,
    // 三个 SEO 字段写入侧提交 `seo_*`，这里必须一并回填，否则「保存一次清空一次」
    type_key: data.seo_key,
    type_des: data.seo_des,
    type_title: data.seo_title,
    type_extend: extendToStrings(data.extend),
  }
  return {
    info,
    parents: (data.parent_options || []).map((p) => ({
      type_id: p.id,
      type_name: p.name,
      type_mid: data.mid ?? 1,
    })),
    title: undefined,
    i18n: data.i18n,
    seo_key: data.seo_key,
    seo_des: data.seo_des,
    seo_title: data.seo_title,
    extend: data.extend,
  } as TypeInfoResult & {
    i18n?: Record<string, V11TypeI18nEntry>
    seo_key?: string
    seo_des?: string
    seo_title?: string
    extend?: Record<string, unknown>
  }
}

export function rowToV11WritePayload(payload: Record<string, unknown>, forUpdate: boolean) {
  const body: Record<string, unknown> = {
    name: payload.type_name,
    en: payload.type_en ?? '',
    sort: Number(payload.type_sort ?? 0),
    mid: Number(payload.type_mid ?? 1),
    pid: Number(payload.type_pid ?? 0),
    status: Number(payload.type_status ?? 1),
    tpl: payload.type_tpl ?? '',
    tpl_list: payload.type_tpl_list ?? '',
    tpl_detail: payload.type_tpl_detail ?? '',
    tpl_play: payload.type_tpl_play ?? '',
    tpl_down: payload.type_tpl_down ?? '',
    logo: payload.type_logo ?? '',
    pic: payload.type_pic ?? '',
    jump_url: payload.type_jumpurl ?? '',
    // 详情回填用 type_key/type_des/type_title，写入侧键名是 seo_*，两边都要认，否则「读得到、写不回」
    seo_key: payload.type_key ?? payload.seo_key ?? '',
    seo_des: payload.type_des ?? payload.seo_des ?? '',
    seo_title: payload.type_title ?? payload.seo_title ?? '',
  }
  if (forUpdate) {
    body.pid = Number(payload.type_pid ?? 0)
  }
  // ：只有编辑页加载过扩展字段才提交；不提交时后端保留原值（不会被清空）
  if (payload.type_extend && typeof payload.type_extend === 'object') {
    body.extend = extendForWrite(payload.type_extend as Record<string, unknown>)
  }
  return body
}

export function fetchTypeList(params?: { mid?: number }) {
  const mid = params?.mid
  const url = mid != null && mid > 0 ? `/admin/types?mid=${mid}` : '/admin/types'
  return http.get<{ items: Parameters<typeof mapV11TypeList>[0]['items'] }>(url).then(mapV11TypeList)
}
export function fetchTypeInfo(params?: { id?: number | string; pid?: number | string }) {

const id = params?.id
if (id != null && id !== '' && Number(id) > 0) {
  return http
    .get<Parameters<typeof mapV11TypeDetail>[0]>(`/admin/types/${id}`)
    .then(mapV11TypeDetail)
}
return Promise.resolve({
  info: {
    type_pid: Number(params?.pid || 0),
    type_mid: 1,
    type_status: 1,
  },
  parents: [],
} as TypeInfoResult)
  

}
export async function saveType(payload: Record<string, unknown>) {

const id = Number(payload.type_id || 0)
const body = rowToV11WritePayload(payload, id > 0)
if (id > 0) {
  const data = await http.put<Parameters<typeof v11TypeToRow>[0]>(`/admin/types/${id}`, body)
  return v11TypeToRow(data)
}
const data = await http.post<Parameters<typeof v11TypeToRow>[0]>('/admin/types', body)
return v11TypeToRow(data)
  

}
export function deleteTypes(ids: Array<number | string> | string) {

const list = Array.isArray(ids) ? ids.map((id) => Number(id)) : String(ids).split(',').map(Number)
return http.delete<null>('/admin/types', { ids: list })
  

}
export function batchSaveTypes(rows: TypeRow[]) {

return http.patch<null>('/admin/types/batch', {
  items: rows.map((row) => ({
    id: row.type_id,
    name: row.type_name,
    sort: Number(row.type_sort || 0),
    en: row.type_en || '',
    tpl: row.type_tpl || '',
    tpl_list: row.type_tpl_list || '',
    tpl_detail: row.type_tpl_detail || '',
  })),
})
  

}
/** 转移内容：源分类（含子分类）下的内容整体转到目标分类 */
export function moveTypeContent(ids: number[], target: number): Promise<{ moved: number }> {
  return http.post('/admin/types/move', { ids, target }) as Promise<{ moved: number }>
}
export function fetchTypeExtend(id: number | string) {

return http.get<TypeExtendResult>(`/admin/types/${Number(id)}/extend`)
  

}
export async function saveTypeI18n(
  id: number | string,
  lang: string,
  payload: { name?: string; seo_key?: string; seo_des?: string; seo_title?: string },
) {

return http.put<TypeI18nEntry>(`/admin/types/${Number(id)}/i18n/${encodeURIComponent(lang)}`, payload)
  

}
export function patchTypeStatus(ids: Array<number | string> | string, status: '0' | '1') {
  const list = Array.isArray(ids) ? ids.map((id) => Number(id)) : String(ids).split(',').map(Number)
  return http.patch<null>('/admin/types/status', {
    ids: list,
    status: Number(status),
  })
}
