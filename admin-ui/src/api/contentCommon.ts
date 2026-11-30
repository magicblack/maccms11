export function normalizeIds(ids: Array<number | string> | string): number[] {
  if (Array.isArray(ids)) {
    return ids.map((id) => Number(id)).filter((id) => id > 0)
  }
  const raw = String(ids || '').trim()
  if (!raw) return []
  return raw
    .split(/[,，]/)
    .map((part) => Number(part.trim()))
    .filter((id) => id > 0)
}

export function splitCsv(val: unknown): string[] {
  if (Array.isArray(val)) return val.map(String).filter(Boolean)
  if (val == null || val === '') return []
  return String(val)
    .split(/[,，]/)
    .map((s) => s.trim())
    .filter(Boolean)
}

export function joinCsv(items: string[] | undefined): string {
  return (items || []).join(',')
}

export function isoToUnix(iso: string | null | undefined): number {
  if (!iso) return 0
  const d = new Date(iso)
  return Number.isNaN(d.getTime()) ? 0 : Math.floor(d.getTime() / 1000)
}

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

export const V11_CONTENT_ORDER_MAP: Record<string, string> = {
  art_time: 'updated_at',
  art_id: 'id',
  art_hits: 'hits',
  art_hits_day: 'hits_day',
  art_hits_week: 'hits_week',
  art_hits_month: 'hits_month',
  manga_time: 'updated_at',
  manga_id: 'id',
  manga_hits: 'hits',
  manga_hits_day: 'hits_day',
  manga_hits_week: 'hits_week',
  manga_hits_month: 'hits_month',
}

/** 页面「图片」筛选项（v10 取值 1/2/3）→ 契约 `pic` 枚举 `empty|external|sync_failed` */
export function mapPicFilter(pic: string | number | undefined | null): string | undefined {
  const v = String(pic ?? '')
  if (v === '1') return 'empty'
  if (v === '2') return 'external'
  if (v === '3') return 'sync_failed'
  return undefined
}

/** 截图项：地址字符串，或带自定义名称的 `{name, url}` */
export type ScreenshotEntry = string | { name: string; url: string }

/** 截图项 → 编辑框文本：一行一张，有名称的写成 v10 的 `名称$地址` */
export function screenshotsToText(items: ScreenshotEntry[] | undefined): string {
  return (items || []).map((item) => (typeof item === 'string' ? item : `${item.name}$${item.url}`)).join('\n')
}

/** 编辑框文本 → 截图项：按行（兼容逗号）拆分；`名称$地址` 且地址非空时为 `{name, url}`，否则整行是地址 */
export function screenshotsFromText(val: unknown): ScreenshotEntry[] {
  if (Array.isArray(val)) return val as ScreenshotEntry[]
  const raw = String(val || '').trim()
  if (!raw) return []
  return raw
    .split(/[\n,，]/)
    .map((s) => s.trim())
    .filter(Boolean)
    .map((line) => {
      const at = line.indexOf('$')
      if (at < 0) return line
      const url = line.slice(at + 1).trim()
      return url ? { name: line.slice(0, at).trim(), url } : line.slice(0, at).trim()
    })
    .filter((item) => (typeof item === 'string' ? item !== '' : true))
}

/**
 * ：编辑页「更新时间」勾选（v10 `uptime`）透传给写请求。表单带了 `uptime` 才写入请求体：
 * 勾选（1/true）→ `uptime: true` 刷新更新时间；不勾选 → `uptime: false` 保存不改更新时间。不带则不写（后端缺省 true）。
 */
export function withUptime(body: Record<string, unknown>, payload: Record<string, unknown>): Record<string, unknown> {
  if ('uptime' in payload && payload.uptime !== undefined) {
    body.uptime = payload.uptime === true || Number(payload.uptime) === 1
  }
  return body
}

/**
 * ：页面按 `changedI18n()` 算好只含改动语言的 `i18n` 放进 payload；为空（没有改动）时不带 `i18n` 键。
 */
export function withI18n(body: Record<string, unknown>, payload: Record<string, unknown>): Record<string, unknown> {
  const i18n = payload.i18n
  if (i18n && typeof i18n === 'object' && !Array.isArray(i18n) && Object.keys(i18n).length > 0) {
    body.i18n = i18n
  }
  return body
}

/**
 * 随机区间：v10 `field()` 的 start/end，end 为空时取 9999；start 为空时退回固定值 val。
 */
export function hitsRandomRange(
  val: string | number,
  range?: { start?: string | number; end?: string | number },
): { min: number; max: number } {
  const blank = (v: unknown) => v === undefined || v === null || String(v).trim() === ''
  const min = Number(blank(range?.start) ? val : range?.start)
  if (!range || blank(range.start)) return { min, max: min }
  return { min, max: blank(range.end) ? 9999 : Number(range.end) }
}
