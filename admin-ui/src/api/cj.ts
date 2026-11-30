/**
 * 自定义规则采集（v11 admin-cj）
 */
import type { CjContentSummary } from '@/api/generated/models/cjContentSummary'
import type { AdminCjNodePreviewUrlListBody } from '@/api/generated/models/adminCjNodePreviewUrlListBody'
import type { CjNode } from '@/api/generated/models/cjNode'
import type { CjNodeWriteRequest } from '@/api/generated/models/cjNodeWriteRequest'
import type { V11Data } from '@/api/generated/helpers'
import { http } from '@/adapters/http'
import {
  adminCjContentDelete,
  adminCjContentList,
  adminCjContentShow,
  adminCjNodeCreate,
  adminCjNodeDelete,
  adminCjNodeFetchContent,
  adminCjNodeFetchUrls,
  adminCjNodeList,
  adminCjNodePreviewUrlList,
  adminCjNodePublish,
  adminCjNodeShow,
  adminCjNodeTestDetail,
  adminCjNodeTestUrlList,
  adminCjNodeUpdate,
} from '@/api/generated/endpoints/admin-cj'
import { tr } from '@/api/i18nLabels'

export type CjNodeRow = {
  nodeid: number
  name: string
  lastdate: number
  mid?: number
  sourcetype?: number
}

export type CjListResult = {
  list: CjNodeRow[]
  total: number
  page: number
  limit: number
}

export type CjInfoResult = {
  data: Partial<CjNodeRow> & Record<string, unknown>
}

export type CjUrlRow = {
  url: string
  title: string
}

export type CjColUrlResult = {
  url_list: string
  total: number
  re: number
  total_page: number
  page: number
  list: CjUrlRow[]
  queued?: number
}

export type CjContentRow = {
  id: number
  nodeid: number
  title: string
  url: string
  status: number
  data?: Record<string, unknown> | string | null
}

export type CjPublishResult = {
  list: CjContentRow[]
  total: number
  page: number
  limit: number
}

export type CjColContentResult = {
  total: number
  queued: number
  done: boolean
  logs: string[]
}

export type CjContentShowResult = {
  info: CjContentRow
}

function statusToNum(status: CjContentSummary['status']): number {
  if (status === 'pending_content') return 1
  if (status === 'pending_publish') return 2
  if (status === 'published') return 3
  return 0
}

function numToStatusFilter(tab: string): 'pending_content' | 'pending_publish' | 'published' | undefined {
  if (tab === '1') return 'pending_content'
  if (tab === '2') return 'pending_publish'
  if (tab === '3') return 'published'
  return undefined
}

function v11NodeToRow(node: CjNode): CjNodeRow {
  const ts = node.last_run_at
  let lastdate = 0
  if (typeof ts === 'string' && ts) {
    const ms = Date.parse(ts)
    if (!Number.isNaN(ms)) lastdate = Math.floor(ms / 1000)
  }
  return {
    nodeid: node.id,
    name: node.name,
    lastdate,
    mid: node.mid,
    sourcetype: node.source_type,
  }
}

function v11NodeToUi(node: CjNode): Record<string, unknown> {
  return {
    nodeid: node.id,
    name: node.name,
    mid: node.mid,
    sourcecharset: node.source_charset,
    sourcetype: node.source_type,
    urlpage: node.url_page,
    pagesize_start: node.pagesize_start,
    pagesize_end: node.pagesize_end,
    par_num: node.par_num,
    page_base: node.page_base,
    url_contain: node.url_contain,
    url_except: node.url_except,
    url_start: node.url_start,
    url_end: node.url_end,
    title_rule: node.title_rule,
    title_html_rule: node.title_html_rule,
    type_rule: node.type_rule,
    type_html_rule: node.type_html_rule,
    content_rule: node.content_rule,
    content_html_rule: node.content_html_rule,
    content_page_start: node.content_page_start,
    content_page_end: node.content_page_end,
    content_page_rule: node.content_page_rule,
    content_page: node.content_page,
    content_nextpage: node.content_nextpage,
    coll_order: node.coll_order,
    customize_config: node.customize_config ?? [],
    program_config: node.program_config,
  }
}

function uiToWrite(payload: Record<string, unknown>): CjNodeWriteRequest {
  const diy = payload.customize_config
  const body: CjNodeWriteRequest = {
    name: String(payload.name || '').trim(),
    mid: Number(payload.mid) as CjNodeWriteRequest['mid'],
    source_charset: String(payload.sourcecharset || 'UTF-8'),
    source_type: Number(payload.sourcetype) as CjNodeWriteRequest['source_type'],
    url_page: String(payload.urlpage || ''),
    pagesize_start: Number(payload.pagesize_start ?? 0),
    pagesize_end: Number(payload.pagesize_end ?? 0),
    par_num: Number(payload.par_num ?? 1),
    url_contain: String(payload.url_contain || ''),
    url_except: String(payload.url_except || ''),
    url_start: String(payload.url_start || ''),
    url_end: String(payload.url_end || ''),
    title_rule: String(payload.title_rule || ''),
    title_html_rule: String(payload.title_html_rule || ''),
    type_rule: String(payload.type_rule || ''),
    type_html_rule: String(payload.type_html_rule || ''),
    content_rule: String(payload.content_rule || ''),
    content_html_rule: String(payload.content_html_rule || ''),
    content_page_start: String(payload.content_page_start || ''),
    content_page_end: String(payload.content_page_end || ''),
    content_page_rule: Number(payload.content_page_rule) as CjNodeWriteRequest['content_page_rule'],
    content_page: Number(payload.content_page) as CjNodeWriteRequest['content_page'],
    content_nextpage: String(payload.content_nextpage || ''),
    coll_order: Number(payload.coll_order) as CjNodeWriteRequest['coll_order'],
    customize_config: Array.isArray(diy)
      ? diy.map((row) => ({
          name: String((row as Record<string, unknown>).name || ''),
          en_name: String((row as Record<string, unknown>).en_name || ''),
          rule: String((row as Record<string, unknown>).rule || ''),
          html_rule: String((row as Record<string, unknown>).html_rule || ''),
        }))
      : [],
    program_config: (payload.program_config as CjNodeWriteRequest['program_config']) || undefined,
  }
  // 表单没有这个字段：只有调用方真的给了才提交，否则会把库里已有的基准地址清掉
  if (payload.page_base !== undefined) {
    body.page_base = String(payload.page_base || '')
  }
  return body
}

function summaryToRow(item: CjContentSummary): CjContentRow {
  return {
    id: item.id,
    nodeid: item.node_id,
    title: item.title,
    url: item.url,
    status: statusToNum(item.status),
    data: null,
  }
}

export async function fetchCjList(params?: { page?: number; limit?: number }): Promise<CjListResult> {
  const page = params?.page ?? 1
  const perPage = params?.limit ?? 20
  const data = (await adminCjNodeList({ page, per_page: perPage })) as unknown as V11Data<{
    items: CjNode[]
    pagination: { page: number; per_page: number; total: number }
  }>
  const pg = data.pagination
  return {
    list: (data.items || []).map(v11NodeToRow),
    total: pg?.total ?? 0,
    page: pg?.page ?? page,
    limit: pg?.per_page ?? perPage,
  }
}

export async function fetchCjInfo(id?: number): Promise<CjInfoResult> {
  const nid = Number(id)
  const node = (await adminCjNodeShow(nid)) as unknown as V11Data<CjNode>
  return { data: v11NodeToUi(node) }
}

export async function saveCjNode(payload: Record<string, unknown>) {
  const body = uiToWrite(payload)
  const id = Number(payload.nodeid || 0)
  if (id > 0) {
    await adminCjNodeUpdate(id, body)
  } else {
    await adminCjNodeCreate(body)
  }
}

export async function deleteCjNodes(ids: Array<number | string> | string | number) {
  const list = Array.isArray(ids) ? ids : String(ids).split(',')
  for (const raw of list) {
    const id = Number(raw)
    if (id > 0) await adminCjNodeDelete(id)
  }
}

/** 阶段一：投递取链接任务 */
export async function startCjFetchUrls(nodeId: number) {
  return adminCjNodeFetchUrls(nodeId) as Promise<V11Data<{ queued?: number }>>
}

/** 阶段一结果：暂存 URL 列表（status=pending_content） */
export async function fetchCjColUrl(params: { id: number; page?: number; limit?: number }) {
  const page = params.page ?? 1
  const perPage = params.limit ?? 20
  const data = (await adminCjContentList(params.id, {
    page,
    per_page: perPage,
    status: 'pending_content',
  })) as unknown as V11Data<{ items: CjContentSummary[]; pagination: { page: number; per_page: number; total: number; total_pages: number } }>
  const pg = data.pagination
  const items = data.items || []
  return {
    url_list: tr('api.cj.urlList'),
    total: pg?.total ?? items.length,
    re: 0,
    total_page: pg?.total_pages ?? 1,
    page: pg?.page ?? page,
    list: items.map((row) => ({ url: row.url, title: row.title || row.url })),
  } satisfies CjColUrlResult
}

/** 阶段二：投递取内容任务 */
export async function runCjColContent(params: { id: number; limit?: number }): Promise<CjColContentResult> {
  const res = (await adminCjNodeFetchContent(params.id, params.limit ? { limit: params.limit } : undefined)) as unknown as V11Data<{
    queued?: number
  }>
  const queued = res.queued ?? 0
  return {
    total: queued,
    queued,
    done: true,
    logs: queued > 0 ? [tr('api.cj.fetchQueued', { n: queued })] : [tr('api.cj.noPending')],
  }
}

export async function fetchCjPublish(params: {
  id: number
  page?: number
  limit?: number
  status?: string
}): Promise<CjPublishResult> {
  const page = params.page ?? 1
  const perPage = params.limit ?? 20
  const status = numToStatusFilter(params.status || '')
  const data = (await adminCjContentList(params.id, {
    page,
    per_page: perPage,
    status,
  })) as unknown as V11Data<{ items: CjContentSummary[]; pagination: { page: number; per_page: number; total: number } }>
  const pg = data.pagination
  return {
    list: (data.items || []).map(summaryToRow),
    total: pg?.total ?? 0,
    page: pg?.page ?? page,
    limit: pg?.per_page ?? perPage,
  }
}

export async function fetchCjContentShow(id: number): Promise<CjContentShowResult> {
  const detail = (await adminCjContentShow(id)) as unknown as V11Data<CjContentSummary & { data?: unknown }>
  return {
    info: {
      id: detail.id,
      nodeid: detail.node_id,
      title: detail.title,
      url: detail.url,
      status: statusToNum(detail.status),
      data: (detail.data as Record<string, unknown>) ?? null,
    },
  }
}

export async function deleteCjContents(ids: Array<number | string> | string, all = false, nodeId?: number) {
  const nid = Number(nodeId)
  if (!nid) throw new Error(tr('api.cj.missingNode'))
  if (all) {
    await adminCjContentDelete({ node_id: nid, all: true })
    return
  }
  const idList = (Array.isArray(ids) ? ids : String(ids).split(','))
    .map((x) => Number(x))
    .filter((n) => n > 0)
  if (!idList.length) return
  await adminCjContentDelete({ node_id: nid, ids: idList })
}

export async function testCjUrlList(nodeId: number, url: string) {
  const data = (await adminCjNodeTestUrlList(nodeId, { url })) as unknown as V11Data<{
    items: Array<{ url: string; title?: string }>
  }>
  return data.items || []
}

export async function testCjDetail(nodeId: number, url: string) {
  return (await adminCjNodeTestDetail(nodeId, { url })) as unknown as V11Data<Record<string, unknown>>
}

export async function importCjContents(params: { id: number; ids?: string; all?: boolean }) {
  const nodeId = params.id
  let ids: number[] | undefined
  if (!params.all && params.ids) {
    ids = params.ids
      .split(',')
      .map((x) => Number(x.trim()))
      .filter((n) => n > 0)
  }
  if (params.all) {
    // 全部入库（v10 `content_into` 的 all=1）：服务端分批投递该节点全部待发布行
    const res = (await adminCjNodePublish(nodeId, { all: true })) as unknown as V11Data<{ queued?: number }>
    return { message: res.queued ? tr('api.cj.publishQueued', { n: res.queued }) : tr('api.cj.nothingToPublish') }
  }
  if (!ids?.length) {
    return { message: tr('api.cj.nothingToPublish') }
  }
  const res = (await adminCjNodePublish(nodeId, { ids })) as unknown as V11Data<{ queued?: number }>
  return { message: tr('api.cj.publishQueued', { n: res.queued ?? ids.length }) }
}

/** 离线预览序号页/多网址的全部列表页 URL（用表单里未保存的规则，不发网络请求；v10 `Cj::show_url`） */
export async function previewCjListPageUrls(payload: Record<string, unknown>) {
  const data = (await adminCjNodePreviewUrlList({
    source_type: Number(payload.sourcetype) as AdminCjNodePreviewUrlListBody['source_type'],
    url_page: String(payload.urlpage || ''),
    pagesize_start: Number(payload.pagesize_start ?? 0),
    pagesize_end: Number(payload.pagesize_end ?? 0),
    par_num: Number(payload.par_num ?? 1),
    coll_order: Number(payload.coll_order ?? 0) as AdminCjNodePreviewUrlListBody['coll_order'],
  })) as unknown as V11Data<{ items: string[] }>
  return data.items || []
}

/** 上传规则文件导入（v10 导出的 `.txt` 或 v11 导出的 JSON），返回新建的节点 */
export async function importCjRuleFile(file: File) {
  const form = new FormData()
  form.append('file', file)
  return (await http.post<unknown>('/admin/cj-nodes/import', form)) as CjNode
}
