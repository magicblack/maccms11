/**
 * 资源站采集（v11 admin-collect）
 */
import type { AdminCollectProbeBody } from '@/api/generated/models/adminCollectProbeBody'
import type { AdminCollectSyncCategoriesBody } from '@/api/generated/models/adminCollectSyncCategoriesBody'
import type { Collect } from '@/api/generated/models/collect'
import type { CollectAutoBindResult } from '@/api/generated/models/collectAutoBindResult'
import type { CollectCategorySyncResult } from '@/api/generated/models/collectCategorySyncResult'
import type { CollectRun } from '@/api/generated/models/collectRun'
import type { CollectRunStartRequest } from '@/api/generated/models/collectRunStartRequest'
import type { CollectWriteRequest } from '@/api/generated/models/collectWriteRequest'
import type { V11Data } from '@/api/generated/helpers'
import {
  adminCollectAutoBind,
  adminCollectBind,
  adminCollectCategories,
  adminCollectCreate,
  adminCollectDelete,
  adminCollectList,
  adminCollectProbe,
  adminCollectRemoteItems,
  adminCollectRunCancel,
  adminCollectRunList,
  adminCollectRunResumable,
  adminCollectRunResume,
  adminCollectRunShow,
  adminCollectRunStart,
  adminCollectShow,
  adminCollectSyncCategories,
  adminCollectTestConnection,
  adminCollectUnbind,
  adminCollectUpdate,
} from '@/api/generated/endpoints/admin-collect'
import { tr } from '@/api/i18nLabels'

export type { CollectRun }

export type CollectRow = {
  collect_id: number
  collect_name: string
  collect_url: string
  collect_param?: string
  collect_type: number
  collect_mid: number
  collect_opt?: number
  collect_filter?: number
  collect_filter_from?: string
  collect_filter_year?: string
  collect_sync_pic_opt?: number
  /** 影片资源站的地址二次更新规则（0 替换、1 合并， 补表单） */
  collect_urlrole?: number
}

export type CollectListResult = {
  list: CollectRow[]
  total: number
  page: number
  limit: number
}

export type CollectInfoResult = {
  info: Partial<CollectRow>
}

/** v11：1=JSON，2=XML（与 v10 数值相反） */
export const COLLECT_TYPE_OPTIONS = [
  { label: 'json', value: 1 },
  { label: 'xml', value: 2 },
]

export const COLLECT_MID_OPTIONS = [
  { get label() { return tr('api.common.mod.vod') }, value: 1 },
  { get label() { return tr('api.common.mod.art') }, value: 2 },
  { get label() { return tr('api.common.mod.manga') }, value: 12 },
]

export const COLLECT_OPT_OPTIONS = [
  { get label() { return tr('api.collect.both') }, value: 0 },
  { get label() { return tr('api.collect.updateOnly') }, value: 1 },
  { get label() { return tr('api.collect.addOnly') }, value: 2 },
]

export const COLLECT_FILTER_OPTIONS = [
  { get label() { return tr('api.collect.noFilter') }, value: 0 },
  { get label() { return tr('api.collect.both') }, value: 1 },
  { get label() { return tr('api.collect.addOnly') }, value: 2 },
  { get label() { return tr('api.collect.updateOnly') }, value: 3 },
]

export const COLLECT_SYNC_PIC_OPTIONS = [
  { get label() { return tr('api.collect.followGlobal') }, value: 0 },
  { get label() { return tr('api.common.status.on') }, value: 1 },
  { get label() { return tr('api.common.status.off') }, value: 2 },
]

export function collectTypeLabel(type: number | string | undefined): string {
  const n = Number(type)
  if (n === 1) return 'json'
  if (n === 2) return 'xml'
  return String(type ?? '—')
}

export function midLabel(mid: number | string | undefined): string {
  const hit = COLLECT_MID_OPTIONS.find((o) => Number(o.value) === Number(mid))
  return hit?.label || String(mid ?? '—')
}

function v11ToRow(item: Collect): CollectRow {
  return {
    collect_id: item.id,
    collect_name: item.name,
    collect_url: item.url,
    collect_param: item.param ?? '',
    collect_type: item.type,
    collect_mid: item.mid,
    collect_opt: item.opt,
    collect_filter: item.filter,
    collect_filter_from: (item.filter_from || []).join(','),
    collect_filter_year: (item.filter_year || []).join(','),
    collect_sync_pic_opt: item.sync_pic_opt,
    collect_urlrole: item.urlrole,
  }
}

function parseFilterFrom(raw: string): string[] {
  return raw
    .split(/[,，\s]+/)
    .map((s) => s.trim())
    .filter(Boolean)
}

function parseFilterYear(raw: string): number[] {
  return raw
    .split(/[,，\s]+/)
    .map((s) => Number.parseInt(s.trim(), 10))
    .filter((n) => !Number.isNaN(n) && n >= 1900 && n <= 2100)
}

function uiToWrite(payload: Record<string, unknown>): CollectWriteRequest {
  const body: CollectWriteRequest = {
    name: String(payload.collect_name || '').trim(),
    url: String(payload.collect_url || '').trim(),
    type: Number(payload.collect_type) as CollectWriteRequest['type'],
    mid: Number(payload.collect_mid) as CollectWriteRequest['mid'],
    param: String(payload.collect_param || ''),
    opt: Number(payload.collect_opt ?? 0) as CollectWriteRequest['opt'],
    sync_pic_opt: Number(payload.collect_sync_pic_opt ?? 0) as CollectWriteRequest['sync_pic_opt'],
  }
  const mid = Number(payload.collect_mid)
  if (mid === 1) {
    body.filter = Number(payload.collect_filter ?? 0) as CollectWriteRequest['filter']
    body.filter_from = parseFilterFrom(String(payload.collect_filter_from || ''))
    body.filter_year = parseFilterYear(String(payload.collect_filter_year || ''))
    body.urlrole = (Number(payload.collect_urlrole ?? 0) === 1 ? 1 : 0) as CollectWriteRequest['urlrole']
  }
  return body
}

export async function fetchCollectList(params?: { page?: number; limit?: number }): Promise<CollectListResult> {
  const page = params?.page ?? 1
  const perPage = params?.limit ?? 100
  const data = (await adminCollectList({ page, per_page: perPage })) as unknown as V11Data<{
    items: Collect[]
    pagination: { page: number; per_page: number; total: number }
  }>
  const pg = data.pagination
  return {
    list: (data.items || []).map(v11ToRow),
    total: pg?.total ?? 0,
    page: pg?.page ?? page,
    limit: pg?.per_page ?? perPage,
  }
}

export async function fetchCollectInfo(id?: number | string): Promise<CollectInfoResult> {
  const nid = Number(id)
  const row = (await adminCollectShow(nid)) as unknown as V11Data<Collect>
  return { info: v11ToRow(row) }
}

export async function saveCollect(payload: Record<string, unknown>) {
  const body = uiToWrite(payload)
  const id = Number(payload.collect_id || 0)
  if (id > 0) {
    await adminCollectUpdate(id, body)
  } else {
    await adminCollectCreate(body)
  }
}

export async function deleteCollects(ids: Array<number | string> | string | number) {
  const list = Array.isArray(ids) ? ids : String(ids).split(',')
  for (const raw of list) {
    const id = Number(raw)
    if (id > 0) await adminCollectDelete(id)
  }
}

export async function testCollectUrl(collectId: number) {
  return adminCollectTestConnection(collectId) as Promise<V11Data<{ total?: number; pagecount?: number }>>
}

/**
 * 测试表单里尚未保存的地址并探测接口格式（v10 `Collect::test()`）：不传 type 时服务端先 JSON 后 XML，
 * 返回探测到的 type（1=json，2=xml）。编辑已有资源站时带 collect_id，服务端用库里的 appid/appkey。
 */
export async function probeCollectUrl(payload: { url: string; param?: string; mid?: number; collectId?: number }) {
  return (await adminCollectProbe({
    url: payload.url.trim(),
    param: payload.param ?? '',
    ...(payload.mid ? { mid: payload.mid as AdminCollectProbeBody['mid'] } : {}),
    ...(payload.collectId ? { collect_id: payload.collectId } : {}),
  })) as unknown as V11Data<{ type: 1 | 2; total: number; pagecount: number }>
}

export type ResumableRun = CollectRun & { collect_name: string }

/** 可续采的运行：每个资源站最近一个运行中断（failed/cancelled）时列出（v10 资源站列表的断点采集入口） */
export async function fetchResumableRuns(): Promise<ResumableRun[]> {
  const data = (await adminCollectRunResumable()) as unknown as V11Data<{ items: ResumableRun[] }>
  return data.items || []
}

/** 清空全部资源站的分类绑定（v11 按站 unbind all） */
export async function clearCollectBind() {
  let page = 1
  while (true) {
    const { list } = await fetchCollectList({ page, limit: 100 })
    if (!list.length) break
    for (const row of list) {
      await adminCollectUnbind(row.collect_id, { all: true })
    }
    if (list.length < 100) break
    page += 1
  }
}

export type CollectCategoryRow = {
  remote_id: string
  name: string
  type_id: number | null
}

export async function fetchCollectCategories(collectId: number): Promise<CollectCategoryRow[]> {
  const data = (await adminCollectCategories(collectId)) as unknown as V11Data<{ items: Array<{ id: string; name: string; type_id: number | null }> }>
  return (data.items || []).map((item) => ({
    remote_id: item.id,
    name: item.name,
    type_id: item.type_id ?? null,
  }))
}

export async function bindCollectCategories(collectId: number, bindings: Record<string, number>) {
  if (!Object.keys(bindings).length) return
  await adminCollectBind(collectId, { bindings })
}

export async function unbindCollectRemote(collectId: number, remoteIds: string[], all = false) {
  if (all) {
    await adminCollectUnbind(collectId, { all: true })
    return
  }
  if (!remoteIds.length) return
  await adminCollectUnbind(collectId, { remote_ids: remoteIds })
}

export type RemoteBrowseCategory = { id: string; name: string; type_id: number | null }
export type RemoteBrowseItem = {
  remote_id: string
  name: string
  remote_type_id: string
  remote_type_name: string
  extra: string
  time: string
  bound_type_id: number | null
}
export type RemoteBrowseResult = {
  pagination: { page: number; pagecount: number; total: number }
  categories: RemoteBrowseCategory[]
  items: RemoteBrowseItem[]
  local_types: Array<{ id: number; name: string; pid: number }>
}

/** 浏览资源站远端条目（v10 `Collect::vod()` 等的 `ac=list`）：pg/t/wd 由服务端转发 */
export async function fetchRemoteItems(collectId: number, query: { pg?: number; t?: string; wd?: string }): Promise<RemoteBrowseResult> {
  const params: { pg?: number; t?: number; wd?: string } = {}
  if (query.pg) params.pg = query.pg
  if (query.t) params.t = Number(query.t)
  if (query.wd?.trim()) params.wd = query.wd.trim()
  return (await adminCollectRemoteItems(collectId, params)) as unknown as V11Data<RemoteBrowseResult>
}

export async function startCollectRun(collectId: number, body: CollectRunStartRequest) {
  return (await adminCollectRunStart(collectId, body)) as unknown as V11Data<CollectRun>
}

/**
 * 一键同步分类：把该资源站的远端分类按**名称精确匹配**建到本站分类（照 v10
 * `ResourceHub::syncTypes()`）。`names` 缺省 = 服务端自己拉该资源站的远端分类
 * 取全部名称；`pid` 缺省 0（顶级）——v10 页面固定传 0，本页不做父分类选择。
 * 返回的 `message` 是 v10 文案的服务端本地化结果，直接 toast 即可。
 */
export async function syncCollectCategories(
  collectId: number,
  body: AdminCollectSyncCategoriesBody = {},
): Promise<CollectCategorySyncResult> {
  const data = (await adminCollectSyncCategories(
    collectId,
    body,
  )) as unknown as V11Data<CollectCategorySyncResult>

  return { added: data?.added ?? 0, skipped: data?.skipped ?? 0, message: data?.message ?? '' }
}

/**
 * 自动绑定：对**未绑定**的远端分类按 精确 → 自定义规则（`vod_type_map`）→ 模糊
 * 三级匹配写入绑定；**已绑定的一律不覆盖**，`bound` 含此前已绑定的。
 */
export async function autoBindCollectCategories(collectId: number): Promise<CollectAutoBindResult> {
  const data = (await adminCollectAutoBind(
    collectId,
  )) as unknown as V11Data<CollectAutoBindResult>

  return { bound: data?.bound ?? 0, total: data?.total ?? 0, message: data?.message ?? '' }
}

export async function fetchCollectRun(runId: number) {
  return (await adminCollectRunShow(runId)) as unknown as V11Data<CollectRun>
}

export async function cancelCollectRun(runId: number) {
  return (await adminCollectRunCancel(runId)) as unknown as V11Data<CollectRun>
}

export async function resumeCollectRun(runId: number) {
  return (await adminCollectRunResume(runId)) as unknown as V11Data<CollectRun>
}

export async function fetchCollectRunHistory(collectId: number, page = 1, perPage = 20) {
  const data = (await adminCollectRunList(collectId, { page, per_page: perPage })) as unknown as V11Data<{
    items: CollectRun[]
    pagination: { page: number; per_page: number; total: number; total_pages: number }
  }>
  return {
    list: data.items || [],
    pagination: data.pagination,
  }
}
