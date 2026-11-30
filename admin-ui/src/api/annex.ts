/**
 * 附件台账（v11 `/admin/annexes`，阶段 13A）+ 本地文件系统工具（v10）。
 *
 * v11 侧口径：
 * - 列表筛选 `mid`/`rid`/`ext`/`referenced`/`keyword`/`type`，**出现清单之外的查询键
 *   一律 422**，所以这里只提交登记过的键、空值一律不提交；
 * - 排序固定「ID 倒序」，没有排序参数；
 * - 删除：单条 `DELETE /admin/annexes/{id}`、批量 `POST /admin/annexes/delete`（ID 或路径）；有真实引用
 *   （`mid` 非空且不是 37）的行要带 `force` 才删；
 * - 按目录浏览 `GET /admin/annexes/files`；
 * - `path` 是对象存储 key，没有公开访问 URL 字段。
 *
 * v10 运维工具（检测无效文件、台账重建、扫存储）在 v11 由阶段 18T
 * `/admin/annexes/{verify,init,scan}` 承接；见 `annexTools.ts` + 附件页工具栏。
 */
import { http } from '@/adapters/http'
import type { Annex } from './upload'
import { tr } from '@/api/i18nLabels'

/* ------------------------------------------------------------------ *
 * v11：附件台账
 * ------------------------------------------------------------------ */

export type { Annex }

/** 引用来源模块（`Annex.mid`） */
export const ANNEX_MID_OPTIONS = [
  { get label() { return tr('api.common.mod.vod') }, value: 1 },
  { get label() { return tr('api.common.mod.art') }, value: 2 },
  { get label() { return tr('api.common.mod.topic') }, value: 3 },
  { get label() { return tr('api.common.mod.actor') }, value: 8 },
  { get label() { return tr('api.common.mod.role') }, value: 9 },
  { get label() { return tr('api.common.mod.website') }, value: 11 },
  { get label() { return tr('api.common.mod.manga') }, value: 12 },
]

/** 引用状态筛选（`referenced`：1=已被引用，0=未被引用） */
export const ANNEX_REFERENCED_OPTIONS = [
  { get label() { return tr('api.annex.refYes') }, value: 1 },
  { get label() { return tr('api.annex.refNo') }, value: 0 },
]

const MID_LABELS: Record<number, string> = Object.fromEntries(
  ANNEX_MID_OPTIONS.map((item) => [item.value, item.label]),
)

/** 引用来源展示文案；未被引用时给出占位符 */
export function annexReferenceText(mid: number | null, rid: number | null, empty = '—'): string {
  if (mid == null) return empty
  const name = MID_LABELS[mid] || tr('api.common.mod.n', { mid })
  return rid == null ? name : `${name} #${rid}`
}

export type AnnexListParams = {
  page?: number
  per_page?: number
  mid?: number | string | null
  rid?: number | string | null
  ext?: string | null
  referenced?: number | string | null
  /** ：路径或原名关键词（服务端模糊匹配） */
  keyword?: string | null
  /** ：大类（按扩展名分组） */
  type?: AnnexTypeGroup | null
}

/** ：大类筛选取值（v10 `annex_type`） */
export type AnnexTypeGroup = 'image' | 'media' | 'file'
export const ANNEX_TYPE_GROUPS: AnnexTypeGroup[] = ['image', 'media', 'file']

type V11AnnexList = {
  items: Annex[]
  pagination: { page: number; per_page: number; total: number }
}

/** 只保留正整数，其余（含空值）不作为查询键提交 */
function positiveInt(value: number | string | null | undefined): number | undefined {
  if (value == null || value === '') return undefined
  const n = Number(value)
  return Number.isFinite(n) && n > 0 ? Math.trunc(n) : undefined
}

/** 扩展名统一为小写、去掉前导点；超过 8 字不提交（后端会拒） */
function normalizeExt(value: string | null | undefined): string | undefined {
  const ext = String(value ?? '')
    .trim()
    .replace(/^\.+/, '')
    .toLowerCase()
  if (!ext || ext.length > 8) return undefined
  return ext
}

function normalizeRow(raw: unknown): Annex {
  const row = (raw || {}) as Record<string, unknown>
  return {
    id: Number(row.id ?? 0),
    disk: String(row.disk ?? ''),
    path: String(row.path ?? ''),
    hash: String(row.hash ?? ''),
    size: Number(row.size ?? 0),
    mime: String(row.mime ?? ''),
    ext: String(row.ext ?? ''),
    original_name: String(row.original_name ?? ''),
    mid: row.mid == null ? null : Number(row.mid),
    rid: row.rid == null ? null : Number(row.rid),
    created_at: String(row.created_at ?? ''),
  }
}

export async function fetchAnnexList(params: AnnexListParams = {}): Promise<{
  items: Annex[]
  total: number
}> {
  const referenced =
    params.referenced == null || params.referenced === '' ? undefined : Number(params.referenced)
  const data = (await http.get<V11AnnexList>('/admin/annexes', {
    params: {
      page: params.page ?? 1,
      per_page: params.per_page ?? 20,
      mid: positiveInt(params.mid),
      rid: positiveInt(params.rid),
      ext: normalizeExt(params.ext),
      referenced: referenced === 0 || referenced === 1 ? referenced : undefined,
      keyword: String(params.keyword ?? '').trim().slice(0, 100) || undefined,
      type: params.type && ANNEX_TYPE_GROUPS.includes(params.type) ? params.type : undefined,
    },
  })) as unknown as V11AnnexList
  return {
    items: (data.items || []).map(normalizeRow),
    total: Number(data.pagination?.total || 0),
  }
}

export async function fetchAnnexDetail(id: number | string): Promise<Annex> {
  const raw = await http.get<unknown>(`/admin/annexes/${encodeURIComponent(String(id))}`)
  return normalizeRow(raw)
}

/** 单条删除；有真实引用的行不带 `force` 时服务端返回 422 `annex_in_use` */
export async function removeAnnex(id: number | string, force = false) {
  return http.delete<unknown>(`/admin/annexes/${encodeURIComponent(String(id))}`, undefined, {
    params: force ? { force: 1 } : undefined,
  })
}

export type AnnexBatchDeleteResult = {
  deleted: { id: number; path: string }[]
  in_use: { id: number; path: string; mid: number; rid: number | null }[]
  not_found: { ids: number[]; paths: string[] }
}

/** ：按 ID 或路径批量删除（合计 ≤200）；有真实引用且没 `force` 的列进 `in_use`、不删 */
export async function batchDeleteAnnexes(body: { ids?: number[]; paths?: string[]; force?: boolean }) {
  return (await http.post<AnnexBatchDeleteResult>('/admin/annexes/delete', body)) as unknown as AnnexBatchDeleteResult
}

export type AnnexDirectoryListing = {
  path: string
  parent: string | null
  dirs: { name: string; path: string }[]
  files: { name: string; path: string; size: number; modified_at: string | null; annex_id: number | null }[]
  stats: { dir_count: number; file_count: number; total_size: number }
  truncated: boolean
}

/** ：按目录浏览（空串 = 根，列 `upload/`、`uploads/`） */
export async function fetchAnnexFiles(path: string) {
  return (await http.get<AnnexDirectoryListing>('/admin/annexes/files', {
    params: path ? { path } : undefined,
  })) as unknown as AnnexDirectoryListing
}
