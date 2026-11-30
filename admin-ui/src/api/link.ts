/**
 * 友链管理（v11 `/admin/links`，阶段 12C；阶段 18R 补筛选与批量删除）。
 *
 * 几个与页面直觉不同的口径：
 * - `type` 是**链接形态**（0 文字链接 / 1 图片链接，v10 `link_type`，图片链接前台显示 `logo`），
 *   不是「首页/内页」位置；
 * - `status`（0 禁用 / 1 启用）是启用开关，排序与启用禁用都走同一条局部更新；
 * - 列表按 `sort ASC, id ASC` 返回；阶段 18R 起支持服务端筛选（未知参数 422 严格校验）：
 *   `status` 0=禁用 1=启用；`wd`（≤100 字符）`name`/`url` 包含匹配，
 *   `%`/`_`/`\` 按字面量处理。枚举取值以生成的 `AdminLinkListParams` 为准。
 * - 删除是物理删除，没有回收站；批量删除走 `DELETE /admin/links`（请求体 `{ids}`，
 *   单次上限 1000，`link.id` 是 smallint unsigned，上限 65535）。
 */
import { http } from '@/adapters/http'
import { withI18n } from '@/api/contentCommon'
import type { V11Data } from '@/api/generated/helpers'
import type { AdminLinkListParams } from '@/api/generated/models/adminLinkListParams'
import { AdminLinkListStatus } from '@/api/generated/models/adminLinkListStatus'
import { adminLinkDestroyBatch, adminLinkList, adminLinkUpdateBatch } from '@/api/generated/endpoints/admin-link'
import { tr } from '@/api/i18nLabels'

/** 列表行（沿用页面既有的字段命名，映射在 api 层完成） */
export type LinkRow = {
  link_id: number
  link_name: string
  link_url: string
  link_logo: string
  link_type: number
  link_sort: number
  link_status: number
}

type V11Link = {
  id: number
  type: number
  name: string
  url: string
  logo: string
  sort: number
  status: number
}

type V11LinkList = {
  items: V11Link[]
  pagination: { page: number; per_page: number; total: number }
}

export const LINK_TYPE_OPTIONS = [
  { get label() { return tr('api.link.text') }, value: 0 },
  { get label() { return tr('api.link.image') }, value: 1 },
]

export const LINK_STATUS_OPTIONS = [
  { get label() { return tr('api.common.status.enabled') }, value: 1 },
  { get label() { return tr('api.common.status.disabled') }, value: 0 },
]

/** 排序是 SMALLINT，写库前转 number */
export const LINK_SORT_RANGE = '-32768 ~ 32767'

function toRow(item: V11Link): LinkRow {
  return {
    link_id: Number(item.id),
    link_name: String(item.name ?? ''),
    link_url: String(item.url ?? ''),
    link_logo: String(item.logo ?? ''),
    link_type: Number(item.type ?? 0),
    link_sort: Number(item.sort ?? 0),
    link_status: Number(item.status ?? 1),
  }
}

/** 只提交可写字段：请求体禁未知键，多传会 422 */
function toWrite(row: Pick<LinkRow, 'link_name' | 'link_url' | 'link_logo' | 'link_type' | 'link_sort' | 'link_status'>) {
  return {
    name: String(row.link_name ?? '').trim(),
    url: String(row.link_url ?? '').trim(),
    logo: String(row.link_logo ?? '').trim(),
    type: (Number(row.link_type ?? 0) === 1 ? 1 : 0) as 0 | 1,
    sort: Number(row.link_sort || 0),
    status: (Number(row.link_status ?? 1) === 0 ? 0 : 1) as 0 | 1,
  }
}

export async function fetchLinkList(params: {
  page?: number
  per_page?: number
  status?: string
  wd?: string
}): Promise<{
  items: LinkRow[]
  total: number
}> {
  const data = (await adminLinkList(toV11LinkListQuery(params))) as unknown as V11LinkList
  return {
    items: (data.items || []).map(toRow),
    total: Number(data.pagination?.total || 0),
  }
}

/** 批量删除单次上限（契约 `ids` maxItems 1000） */
export const LINK_BATCH_DELETE_MAX = 1000
/** `link.id` 是 smallint unsigned，上限 65535 */
export const LINK_ID_MAX = 65535

/**
 * 页面筛选控件 → 查询参数。枚举取值取自生成的 `AdminLinkListParams`，
 * 只有命中契约枚举的值才下发（避免旧选项值把 422 打回来）。
 */
export function toV11LinkListQuery(params: {
  page?: number
  per_page?: number
  status?: string
  wd?: string
}): AdminLinkListParams {
  const query: AdminLinkListParams = {
    page: params.page ?? 1,
    per_page: params.per_page ?? 20,
  }
  if (params.status === '0' || params.status === '1') {
    query.status =
      params.status === '1' ? AdminLinkListStatus.NUMBER_1 : AdminLinkListStatus.NUMBER_0
  }
  const wd = String(params.wd ?? '').trim()
  if (wd) query.wd = wd
  return query
}

/** 批量删除入参收敛：去重、丢非法值、按 smallint unsigned 上限过滤、截断到单次上限 */
export function normalizeLinkIds(ids: Array<number | string>): number[] {
  const out: number[] = []
  for (const raw of ids) {
    const n = Math.trunc(Number(raw))
    if (!Number.isFinite(n) || n <= 0 || n > LINK_ID_MAX) continue
    if (!out.includes(n)) out.push(n)
  }
  return out.slice(0, LINK_BATCH_DELETE_MAX)
}

/** 批量物理删除（`DELETE /admin/links`，请求体 `{ids}`）；空集不发请求 */
export async function removeLinks(ids: Array<number | string>): Promise<{ deleted: number }> {
  const normalized = normalizeLinkIds(ids)
  if (!normalized.length) return { deleted: 0 }
  const data = (await adminLinkDestroyBatch({
    ids: normalized,
  })) as unknown as V11Data<{ deleted?: number }>
  return { deleted: Number(data?.deleted ?? 0) }
}

export async function createLink(
  row: Pick<LinkRow, 'link_name' | 'link_url' | 'link_logo' | 'link_type' | 'link_sort' | 'link_status'>,
  i18n?: Record<string, unknown>,
) {
  return http.post<unknown>('/admin/links', withI18n(toWrite(row), { i18n }))
}

/** 详情里的译文（多语言页签用，；列表行不含译文） */
export async function fetchLinkI18n(id: number | string): Promise<unknown> {
  const data = await http.get<{ i18n?: unknown }>(`/admin/links/${encodeURIComponent(String(id))}`)
  return data?.i18n
}

/** 局部更新：只提交要改的字段，未提交的保持原值 */
export async function updateLink(
  id: number | string,
  row: Pick<LinkRow, 'link_name' | 'link_url' | 'link_logo' | 'link_type' | 'link_sort' | 'link_status'>,
  i18n?: Record<string, unknown>,
) {
  return http.put<unknown>(`/admin/links/${encodeURIComponent(String(id))}`, withI18n(toWrite(row), { i18n }))
}

/** 批量保存：单次 `PUT /admin/links/batch`，任一项校验失败整批 422 回滚 */
export async function batchUpdateLinks(rows: LinkRow[]): Promise<void> {
  if (!rows.length) return
  const items = rows.map((row) => ({
    id: Number(row.link_id),
    ...toWrite(row),
  }))
  await adminLinkUpdateBatch({ items })
}

/** 物理删除，单条 */
export async function removeLink(id: number | string) {
  return http.delete<unknown>(`/admin/links/${encodeURIComponent(String(id))}`)
}

