/**
 * 内容编辑页「多语言」页签。
 *
 * - 可译字段与后端各 Service 的 `I18N_FIELDS` 同源（v10 `mac_content_lang_fields()`，`application/common.php:3772-3786`）；
 * - 保存只提交与加载时不同的语言。
 */
import { http } from '@/adapters/http'

export type ContentI18nType = 'vod' | 'art' | 'manga' | 'actor' | 'role' | 'topic' | 'website' | 'live' | 'link' | 'type'

/** input：单行；textarea：多行纯文本；rich：富文本正文 */
export type ContentI18nFieldKind = 'input' | 'textarea' | 'rich'

export interface ContentI18nField {
  key: string
  kind: ContentI18nFieldKind
}

/** 文章按页译文（`ArtI18nContentEntry.pages`，） */
export interface ContentI18nPage {
  title: string
  note: string
  content: string
}

export type ContentI18nEntry = Record<string, string | ContentI18nPage[]>
export type ContentI18nMap = Record<string, ContentI18nEntry>

const input = (key: string): ContentI18nField => ({ key, kind: 'input' })
const textarea = (key: string): ContentI18nField => ({ key, kind: 'textarea' })
const rich = (key: string): ContentI18nField => ({ key, kind: 'rich' })

/** 文章正文按页编辑，不在字段清单里（见 `ContentI18nPane` 的 pages 区）。 */
export const CONTENT_I18N_FIELDS: Record<ContentI18nType, ContentI18nField[]> = {
  vod: [input('name'), input('sub'), input('tag'), input('remarks'), input('class'), input('area'), input('language'), input('version'), input('state'), textarea('blurb'), rich('content')],
  art: [input('name'), input('sub'), input('tag'), input('remarks'), input('class'), textarea('blurb')],
  manga: [input('name'), input('sub'), input('tag'), input('remarks'), input('class'), textarea('blurb'), rich('content')],
  actor: [input('name'), input('alias'), input('area'), input('birth_area'), input('starsign'), input('school'), input('remarks'), input('works'), input('tag'), input('class'), textarea('blurb'), rich('content')],
  role: [input('name'), input('remarks'), rich('content')],
  topic: [input('name'), input('sub'), input('remarks'), input('type'), input('tag'), textarea('blurb'), rich('content'), input('seo_title'), input('seo_key'), textarea('seo_des')],
  website: [input('name'), input('sub'), input('area'), input('language'), input('tag'), input('class'), input('remarks'), textarea('blurb'), rich('content')],
  live: [input('name'), input('sub'), textarea('blurb'), rich('content')],
  link: [input('name')],
  type: [input('name'), input('seo_title'), input('seo_key'), textarea('seo_des')],
}

/** 带按页译文的内容类型 */
export function hasPages(type: ContentI18nType): boolean {
  return type === 'art'
}

/** 某语言的空条目（全部字段空串；文章另带空 pages） */
export function emptyI18nEntry(type: ContentI18nType): ContentI18nEntry {
  const entry: ContentI18nEntry = {}
  for (const field of CONTENT_I18N_FIELDS[type]) entry[field.key] = ''
  if (hasPages(type)) entry.pages = []
  return entry
}

/**
 * 把详情响应里的 `i18n` 规整成编辑用的形状：只保留本类型的可译字段（缺的补空串）；文章取 `pages`，丢掉拼接串 `content`。
 */
export function normalizeI18n(type: ContentI18nType, raw: unknown): ContentI18nMap {
  const result: ContentI18nMap = {}
  if (!raw || typeof raw !== 'object' || Array.isArray(raw)) return result
  for (const [lang, value] of Object.entries(raw as Record<string, unknown>)) {
    if (!value || typeof value !== 'object') continue
    const src = value as Record<string, unknown>
    const entry = emptyI18nEntry(type)
    for (const field of CONTENT_I18N_FIELDS[type]) entry[field.key] = String(src[field.key] ?? '')
    if (hasPages(type)) {
      entry.pages = Array.isArray(src.pages)
        ? (src.pages as Array<Record<string, unknown>>).map((p) => ({ title: String(p.title ?? ''), note: String(p.note ?? ''), content: String(p.content ?? '') }))
        : []
    }
    result[lang] = entry
  }
  return result
}

export function cloneI18n(map: ContentI18nMap): ContentI18nMap {
  return JSON.parse(JSON.stringify(map)) as ContentI18nMap
}

function isBlankEntry(entry: ContentI18nEntry): boolean {
  return Object.values(entry).every((v) => (Array.isArray(v) ? v.length === 0 : v === ''))
}

/**
 * 只返回与加载时（`original`）不同的语言，值为该语言的完整条目。加载时没有、现在仍是空白的语言不算改动
 * （只是打开过页签）。文章没有任何页时不带 `pages` 键（后端要求 1..500 页）。
 */
export function changedI18n(type: ContentI18nType, original: ContentI18nMap, current: ContentI18nMap): ContentI18nMap {
  const changed: ContentI18nMap = {}
  for (const [lang, entry] of Object.entries(current)) {
    const before = original[lang] ?? emptyI18nEntry(type)
    if (JSON.stringify(before) === JSON.stringify(entry)) continue
    if (!original[lang] && isBlankEntry(entry)) continue
    const out: ContentI18nEntry = { ...entry }
    if (hasPages(type) && Array.isArray(out.pages) && out.pages.length === 0) delete out.pages
    changed[lang] = out
  }
  return changed
}

/** 翻译服务是否可用（`GET /admin/content-i18n/status`）；无权限、请求失败一律按不可用。 */
export async function fetchTranslateAvailable(): Promise<boolean> {
  try {
    const data = await http.get<{ translate_available?: boolean }>('/admin/content-i18n/status')
    return data?.translate_available === true
  } catch {
    return false
  }
}

/** 「翻译」按钮（同 v10 `contentLangTranslate()`），译文不入库 */
export async function translateContentText(text: string, to: string, from: string, contentType: ContentI18nType): Promise<string> {
  const data = await http.post<{ text: string }>('/admin/content-i18n/translate', { text, to, from, content_type: contentType })
  return data.text
}
