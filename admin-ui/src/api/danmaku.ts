/**
 * 弹幕模块 API（v11 `/admin/danmaku`）
 */
import type { DanmakuAdmin } from '@/api/generated/models/danmakuAdmin'
import {
  adminDanmakuAudit,
  adminDanmakuBlock,
  adminDanmakuDelete,
  adminDanmakuList,
} from '@/api/generated/endpoints/admin-danmaku'
import {
  isoToUnix,
  mapPagination,
  mapReportFilter,
  normalizeIds,
} from '@/api/socialCommon'
import { tr } from '@/api/i18nLabels'

export type DanmakuRow = {
  danmaku_id: number
  vod_id: number | string
  vod_sid: number | string
  vod_nid: number | string
  user_id?: number | string
  user_name: string
  danmaku_text: string
  danmaku_time: number | string
  danmaku_type: number | string
  danmaku_color: string
  danmaku_send_time: number | string
  danmaku_ip: number | string
  danmaku_report: number | string
  danmaku_status: number | string
}

export type DanmakuListResult = {
  list: DanmakuRow[]
  total: number
  page: number
  limit: number
  title?: string
}

export const DANMAKU_STATUS_OPTIONS = [
  { get label() { return tr('api.common.status.disabled') }, value: '0' },
  { get label() { return tr('api.common.status.normal') }, value: '1' },
]

export const DANMAKU_REPORT_OPTIONS = [
  { get label() { return tr('api.common.report.no') }, value: '1' },
  { get label() { return tr('api.common.report.yes') }, value: '2' },
]

export const DANMAKU_TYPE_LABELS: Record<number, string> = {
  get 0() { return tr('api.danmaku.scroll') },
  get 1() { return tr('api.danmaku.top') },
  get 2() { return tr('api.danmaku.bottom') },
}

/* v11 OpenAPI ↔ UI */

function mapV11Danmaku(item: DanmakuAdmin): DanmakuRow {
  const created = isoToUnix(item.created_at)
  return {
    danmaku_id: item.id,
    vod_id: item.vod_id,
    vod_sid: item.sid,
    vod_nid: item.nid,
    user_id: item.user_id,
    user_name: item.user_name || '',
    danmaku_text: item.text || '',
    danmaku_time: item.play_time,
    danmaku_type: item.type,
    danmaku_color: item.color || '',
    danmaku_send_time: created,
    danmaku_ip: item.ip || '',
    danmaku_report: item.report,
    danmaku_status: item.status,
  }
}

export function danmakuTypeLabel(type: number | string) {
  const n = Number(type)
  return DANMAKU_TYPE_LABELS[n] || String(type)
}

export async function fetchDanmakuList(params: {
  page?: number
  limit?: number
  status?: string
  report?: string
  vod_id?: string
  uid?: string
  wd?: string
}) {
  const page = params.page ?? 1
  const limit = params.limit ?? 20
  const query: Record<string, string | number> = { page, per_page: limit }
  if (params.status !== undefined && params.status !== '') query.status = Number(params.status)
  const report = mapReportFilter(params.report)
  if (report !== undefined) query.report = report
  if (params.vod_id) query.vod_id = Number(params.vod_id)
  const keyword = String(params.wd || '').trim()
  if (keyword) query.keyword = keyword
  const uid = Number(params.uid || 0)
  if (uid > 0) query.user_id = uid

  const data = await adminDanmakuList(query) as unknown as { items?: unknown[]; pagination?: { page?: number; per_page?: number; total?: number; total_pages?: number } }
  const list = (data.items || []).map(mapV11Danmaku)

  const { page: respPage, limit: respLimit, total } = mapPagination(data, page, limit)
  return {
    list,
    total,
    page: respPage,
    limit: respLimit,
  } satisfies DanmakuListResult
}

export async function deleteDanmakus(ids: Array<number | string> | string, all = false) {
  if (all) {
    // ：一次 `{all: true}` 整表清空（v10 `all=1`），不再分页取 id 删除。
    await adminDanmakuDelete({ all: true })
    return null
  }
  const normalized = normalizeIds(ids)
  if (!normalized.length) return null
  await adminDanmakuDelete({ ids: normalized })
  return null
}

export async function patchDanmakuStatus(ids: Array<number | string> | string, status: '0' | '1') {
  const normalized = normalizeIds(ids)
  if (!normalized.length) return null
  if (status === '1') {
    await adminDanmakuAudit({ ids: normalized })
  } else {
    await adminDanmakuBlock({ ids: normalized })
  }
  return null
}
