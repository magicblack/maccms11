/**
 * 外部数据源同步任务（v11 `/admin/ext-sync-jobs`）
 */
import type { ExtSyncJob } from '@/api/generated/models/extSyncJob'
import type { ExtSyncJobWriteRequest } from '@/api/generated/models/extSyncJobWriteRequest'
import {
  adminExtSyncJobCreate,
  adminExtSyncJobDelete,
  adminExtSyncJobList,
  adminExtSyncJobShow,
  adminExtSyncJobUpdate,
} from '@/api/generated/endpoints/admin-ext'
import { isoToUnix, mapPagination, normalizeIds } from '@/api/socialCommon'

export type ExtSyncJobRow = {
  job_id: number
  provider_code: string
  type: string
  status: number | string
  interval_sec: number
  retry: number
  param_json: string
  last_run_at: number
  next_run_at: number
}

export type ExtSyncJobListResult = {
  list: ExtSyncJobRow[]
  total: number
  page: number
  limit: number
}

/* v11 OpenAPI ↔ UI */

function mapV11Job(item: ExtSyncJob): ExtSyncJobRow {
  return {
    job_id: item.id,
    provider_code: item.provider_code || '',
    type: item.type || '',
    status: item.status,
    interval_sec: item.interval_sec,
    retry: item.retry,
    param_json: item.param ? JSON.stringify(item.param) : '',
    last_run_at: isoToUnix(item.last_run_at as string | null | undefined),
    next_run_at: isoToUnix(item.next_run_at as string | null | undefined),
  }
}

function rowToWrite(row: Partial<ExtSyncJobRow>, create = false): ExtSyncJobWriteRequest {
  let param: ExtSyncJobWriteRequest['param']
  const raw = String(row.param_json || '').trim()
  if (raw) {
    try {
      param = JSON.parse(raw) as ExtSyncJobWriteRequest['param']
    } catch {
      param = undefined
    }
  }
  const body: ExtSyncJobWriteRequest = {
    type: String(row.type || 'feed_recent'),
    status: Number(row.status ?? 1) as ExtSyncJobWriteRequest['status'],
    interval_sec: Number(row.interval_sec || 3600),
    ...(param ? { param } : {}),
  }
  if (create) {
    body.provider_code = String(row.provider_code || '').trim()
  } else if (row.provider_code) {
    body.provider_code = String(row.provider_code).trim()
  }
  return body
}

export async function fetchExtSyncJobList(params: { page?: number; limit?: number }) {
  const page = params.page ?? 1
  const limit = params.limit ?? 20
  const data = await adminExtSyncJobList({ page, per_page: limit }) as unknown as { items?: unknown[]; pagination?: { page?: number; per_page?: number; total?: number; total_pages?: number } }
  const { page: respPage, limit: respLimit, total } = mapPagination(data, page, limit)
  return {
    list: (data.items || []).map(mapV11Job),
    total,
    page: respPage,
    limit: respLimit,
  } satisfies ExtSyncJobListResult
}

export async function fetchExtSyncJobDetail(id: number) {
  const data = (await adminExtSyncJobShow(id)) as unknown as { id?: number; [k: string]: unknown }
  return { info: mapV11Job(data as never) }
}

export async function saveExtSyncJob(row: Partial<ExtSyncJobRow>) {
  if (row.job_id) {
    await adminExtSyncJobUpdate(row.job_id, rowToWrite(row, false))
    return row.job_id
  }
  const created = (await adminExtSyncJobCreate(rowToWrite(row, true))) as unknown as { id: number }
  return created.id
}

export async function deleteExtSyncJobs(ids: Array<number | string> | string) {
  const normalized = normalizeIds(ids)
  for (const id of normalized) {
    await adminExtSyncJobDelete(id)
  }
  return null
}
