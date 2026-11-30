/**
 * 播放失败统计（v11 `/admin/play-fails`，阶段 12C）。
 *
 * 几条影响页面形态的口径：
 * - 计数列（`fail_count`/`switch_count`）与时间列都由异步刷写落库，后台**只读**；
 *   唯一能改的是处理状态（0 未处理 / 1 已处理）；
 * - 列表支持 `vod_id`/`sid`/`status` 精确过滤、`wd` 影片名模糊搜索、`order`（`count` 失败次数降序 / `time` 最近失败），
 *   每行带影片前台链接 `vod_link`；多余查询键一律 422；
 * - 按 ids 删除（任意处理状态）与清空全表（`clear`，不设上限）照 v10；
 * - 清理（`cleanup`）只删「已处理且最后失败时间早于 `before`」的记录，`before` 必填，单次上限 5000 条。
 */
import { http } from '@/adapters/http'
import { tr } from '@/api/i18nLabels'

/** 列表行（沿用页面既有字段命名，映射在 api 层完成） */
export type VodPlayFailRow = {
  fail_id: number
  vod_id: number
  vod_name: string
  vod_sid: number
  vod_nid: number
  flag: string
  fail_count: number
  switch_count: number
  last_fail_ip: string
  last_fail_at: string | null
  status: number
  vod_link: string | null
}

type V11PlayFail = {
  id: number
  vod_id: number
  vod_name: string
  sid: number
  nid: number
  flag: string
  fail_count: number
  switch_count: number
  last_fail_ip: string
  last_fail_at: string | null
  status: number
  vod_link?: string | null
}

type V11List = {
  items: V11PlayFail[]
  pagination: { page: number; per_page: number; total: number }
}

export const PLAYFAIL_STATUS_OPTIONS = [
  { get label() { return tr('api.vodplayfail.unhandled') }, value: 0 },
  { get label() { return tr('api.vodplayfail.handled') }, value: 1 },
]

/** 状态标签用的颜色 */
export const PLAYFAIL_STATUS_COLOR: Record<number, string> = {
  0: 'red',
  1: 'green',
}

function toRow(item: V11PlayFail): VodPlayFailRow {
  return {
    fail_id: Number(item.id),
    vod_id: Number(item.vod_id),
    vod_name: String(item.vod_name ?? ''),
    vod_sid: Number(item.sid ?? 0),
    vod_nid: Number(item.nid ?? 0),
    flag: String(item.flag ?? ''),
    fail_count: Number(item.fail_count ?? 0),
    switch_count: Number(item.switch_count ?? 0),
    last_fail_ip: String(item.last_fail_ip ?? ''),
    last_fail_at: item.last_fail_at ?? null,
    status: Number(item.status ?? 0),
    vod_link: item.vod_link ?? null,
  }
}

export async function fetchVodPlayFailList(params: {
  page?: number
  per_page?: number
  vod_id?: string | number
  sid?: string | number
  status?: number
  wd?: string
  order?: 'count' | 'time'
  fail_count_min?: number
  flag?: string
  last_fail_from?: string
  last_fail_to?: string
}): Promise<{ items: VodPlayFailRow[]; total: number }> {
  const data = (await http.get<V11List>('/admin/play-fails', {
    params: {
      page: params.page ?? 1,
      per_page: params.per_page ?? 20,
      vod_id: params.vod_id,
      sid: params.sid,
      status: params.status,
      wd: String(params.wd || '').trim() || undefined,
      order: params.order,
      fail_count_min: params.fail_count_min || undefined,
      flag: String(params.flag || '').trim() || undefined,
      last_fail_from: params.last_fail_from || undefined,
      last_fail_to: params.last_fail_to || undefined,
    },
  })) as unknown as V11List
  return {
    items: (data.items || []).map(toRow),
    total: Number(data.pagination?.total || 0),
  }
}

/** 只改处理状态，请求体只接受 `{status}` */
export async function updatePlayFailStatus(id: number | string, status: number) {
  return http.put<unknown>(`/admin/play-fails/${encodeURIComponent(String(id))}/status`, { status })
}

/** 清理指定时间之前、且已处理过的记录 */
export async function cleanupPlayFails(before: string): Promise<{ deleted: number; failed: number }> {
  const data = (await http.post<{ deleted?: number; failed?: unknown[] }>('/admin/play-fails/cleanup', {
    before,
  })) as unknown as { deleted?: number; failed?: unknown[] }
  return { deleted: Number(data?.deleted || 0), failed: (data?.failed || []).length }
}

/** 按 ids 删除（不论处理状态，v10 `Vodplayfail::del()`） */
export async function deletePlayFails(ids: number[]): Promise<number> {
  const data = await http.delete<{ deleted?: number }>('/admin/play-fails', { ids })
  return Number(data?.deleted || 0)
}

/** 清空全表（v10「清空」，不论处理状态、不设上限） */
export async function clearPlayFails(): Promise<number> {
  const data = await http.post<{ deleted?: number }>('/admin/play-fails/clear', {})
  return Number(data?.deleted || 0)
}

// ---- ：按筛选批量处置 ----

export type PlayFailBatchAction = 'remove_play_flag' | 'disable' | 'recycle'

export type PlayFailBatchFilter = {
  vod_id?: number
  sid?: number
  status?: number
  wd?: string
  fail_count_min?: number
  flag?: string
  last_fail_from?: string
  last_fail_to?: string
}

export type PlayFailBatchPreview = {
  matched: number
  distinct_vods: number
  flags: { flag: string; vods: number }[]
  skipped_empty_flag: number
  over_hard_cap: boolean
  hard_cap: number
  action: PlayFailBatchAction
}

/** 任务详情是 ContentBatchTask 的超集，可直接交给 BatchTaskProgress 渲染。 */
export type PlayFailBatchTask = {
  task_id: number
  status: 'queued' | 'running' | 'done' | 'failed' | 'partial'
  matched: number
  processed: number
  updated: number
  skipped: number
  skipped_ids: number[]
  error_message: string | null
  created_at: string
  finished_at: string | null
}

/** 只读预检（不写库） */
export function previewPlayFailBatch(
  filter: PlayFailBatchFilter,
  action: PlayFailBatchAction,
  options: { mark_processed?: boolean; delete_records?: boolean } = {},
): Promise<PlayFailBatchPreview> {
  return http.post<PlayFailBatchPreview>('/admin/play-fails/batch/preview', { filter, action, ...options })
}

/** 提交批量处置任务 */
export function submitPlayFailBatch(
  filter: PlayFailBatchFilter,
  action: PlayFailBatchAction,
  options: { mark_processed?: boolean; delete_records?: boolean } = {},
): Promise<PlayFailBatchTask> {
  return http.post<PlayFailBatchTask>('/admin/play-fails/batch', { filter, action, ...options })
}

/** 查询任务进度 */
export function fetchPlayFailBatchTask(taskId: number): Promise<PlayFailBatchTask> {
  return http.get<PlayFailBatchTask>(`/admin/play-fails/batch-tasks/${encodeURIComponent(String(taskId))}`)
}

/** 勾选补刀结果（同步 summary） */
export type PlayFailBatchSelectedResult = {
  matched: number
  updated: number
  skipped: number
  skipped_ids: number[]
}

/** 对当页勾选的播放失败记录同步批量处置（补刀，≤1000） */
export function applySelectedPlayFailBatch(
  ids: number[],
  action: PlayFailBatchAction,
  options: { mark_processed?: boolean; delete_records?: boolean } = {},
): Promise<PlayFailBatchSelectedResult> {
  return http.post<PlayFailBatchSelectedResult>('/admin/play-fails/batch/selected', { ids, action, ...options })
}

const POLL_MS = 1500

/** 轮询任务到结束；失败时抛错。 */
export async function waitPlayFailBatchTask(
  task: PlayFailBatchTask,
  onProgress?: (task: PlayFailBatchTask) => void,
): Promise<PlayFailBatchTask> {
  let current = task
  onProgress?.(current)
  while (current.status === 'queued' || current.status === 'running') {
    await new Promise((resolve) => setTimeout(resolve, POLL_MS))
    current = await fetchPlayFailBatchTask(current.task_id)
    onProgress?.(current)
  }
  if (current.status === 'failed') {
    throw new Error(current.error_message || 'play-fail batch task failed')
  }
  return current
}
