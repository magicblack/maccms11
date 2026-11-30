import { isoToUnix, normalizeIds } from '@/api/contentCommon'

/**
 * v11 IP 字符串或 v10 整型 → 展示用字符串。
 * - 含 `.`（IPv4）或 `:`（IPv6，如 `::1`、`2001:db8::1`）：v11 存的字符串，原样显示；
 * - 纯数字：v10 `ip2long` 整数，换算成点分十进制，越出 1..2^32-1 视为非法；
 * - 其余（空串、`0`、非法文本）：`—`。
 */
export function formatLegacyIp(raw: number | string | undefined | null): string {
  const s = String(raw ?? '').trim()
  if (!s) return '—'
  if (s.includes('.') || s.includes(':')) return s
  if (!/^\d+$/.test(s)) return '—'
  const n = Number(s)
  if (n <= 0 || n > 0xFFFFFFFF) return '—'
  return `${(n >>> 24) & 255}.${(n >>> 16) & 255}.${(n >>> 8) & 255}.${n & 255}`
}

/** v10 举报筛选：1=未举报 2=已举报 → v11 report 0/1 */
export function mapReportFilter(report?: string): 0 | 1 | undefined {
  if (report === '1') return 0
  if (report === '2') return 1
  return undefined
}

type PaginatedList<T> = {
  items?: T[]
  pagination?: { page?: number; per_page?: number; total?: number; total_pages?: number }
}

export function mapPagination(data: PaginatedList<unknown>, fallbackPage: number, fallbackLimit: number) {
  const pagination = data.pagination || {}
  const page = pagination.page ?? fallbackPage
  const limit = pagination.per_page ?? fallbackLimit
  const total = pagination.total ?? 0
  const totalPages =
    pagination.total_pages ?? (limit > 0 ? Math.max(1, Math.ceil(total / limit)) : 1)
  return { page, limit, total, totalPages }
}

export { isoToUnix, normalizeIds }
