/**
 * 网址编辑页保存的写入体（不含译文与 uptime，那两项由 `api/website.ts` 的 `withI18n`/`withUptime` 追加）。
 *
 * ：请求体里**有**这个键（编辑页的输入框都会带上）就用表单值，空串也照写——用户清空即保存为空，
 * 同 v10 `admin/view_new/website/info.html` 整表提交；**没有**这个键才回落到详情缓存的原值。原来写成
 * `表单值 || 原值`，空串是假值又回落，清空永远不生效。
 */
import { splitCsv } from './contentCommon.ts'

export type WebsiteWriteCache = {
  tags: string[]
  classes: string[]
  pic_screenshot: string[]
  content: string
  sub: string
  logo: string
  area: string
  lang: string
  remarks: string
  tpl: string
  blurb: string
  color: string
  letter: string
  en: string
  sort: number
  made_at: string | null | undefined
  is_locked: number
}

export function screenshotFromString(val: unknown): string[] {
  if (Array.isArray(val)) return val.map(String).filter(Boolean)
  const raw = String(val || '').trim()
  if (!raw) return []
  return raw.split(/[\n,，]/).map((s) => s.trim()).filter(Boolean)
}

export function websiteWriteBody(payload: Record<string, unknown>, cached: WebsiteWriteCache | undefined): Record<string, unknown> {
  const has = (key: string) => Object.prototype.hasOwnProperty.call(payload, key) && payload[key] !== undefined
  const text = (key: string, fallback: string | undefined) => (has(key) ? String(payload[key] ?? '') : fallback ?? '')
  const num = (key: string, fallback: number | undefined) => (has(key) ? Number(payload[key] ?? 0) : fallback ?? 0)
  const list = (key: string, fallback: string[] | undefined, split: (v: unknown) => string[]) =>
    has(key) ? split(payload[key]) : fallback ?? []

  const body: Record<string, unknown> = {
    type_id: Number(payload.type_id || 0),
    name: String(payload.website_name || '').trim(),
    status: Number(payload.website_status ?? 1),
    level: Number(payload.website_level ?? 0),
    is_locked: num('website_lock', cached?.is_locked),
    sort: num('website_sort', cached?.sort),
    sub: text('website_sub', cached?.sub),
    en: text('website_en', cached?.en),
    blurb: text('website_blurb', cached?.blurb),
    remarks: text('website_remarks', cached?.remarks),
    content: text('website_content', cached?.content),
    jump_url: String(payload.website_jumpurl || payload.website_jump_url || ''),
    pic: String(payload.website_pic || ''),
    logo: text('website_logo', cached?.logo),
    area: text('website_area', cached?.area),
    lang: text('website_lang', cached?.lang),
    letter: text('website_letter', cached?.letter),
    tpl: text('website_tpl', cached?.tpl),
    color: text('website_color', cached?.color),
    tags: list('website_tag', cached?.tags, splitCsv),
    classes: list('website_class', cached?.classes, splitCsv),
    pic_screenshot: list('website_pic_screenshot', cached?.pic_screenshot, screenshotFromString),
  }
  if (cached?.made_at !== undefined) body.made_at = cached.made_at

  return body
}
