import { http } from '@/adapters/http'

/**
 * 内容按筛选批量的后台任务：`POST /admin/{res}s/batch` 的 filter 模式返回任务，
 * 这里轮询 `GET /admin/{res}s/batch-tasks/{id}` 到结束。
 */
export type ContentBatchResource = 'vod' | 'art' | 'manga' | 'website'

export interface ContentBatchTask {
  task_id: number
  status: 'queued' | 'running' | 'done' | 'failed'
  matched: number
  processed: number
  updated: number
  skipped: number
  error_message: string | null
}

export function isContentBatchTask(data: unknown): data is ContentBatchTask {
  return typeof data === 'object' && data !== null && 'task_id' in data
}

const POLL_MS = 1500

export async function waitContentBatchTask(
  res: ContentBatchResource,
  task: ContentBatchTask,
  onProgress?: (task: ContentBatchTask) => void,
): Promise<ContentBatchTask> {
  let current = task
  onProgress?.(current)
  while (current.status === 'queued' || current.status === 'running') {
    await new Promise((resolve) => setTimeout(resolve, POLL_MS))
    current = await http.get<ContentBatchTask>(`/admin/${res}s/batch-tasks/${current.task_id}`)
    onProgress?.(current)
  }
  if (current.status === 'failed') {
    throw new Error(current.error_message || 'batch task failed')
  }
  return current
}

/** 提交批量；filter 模式等任务结束，返回统一的 matched / updated / skipped。 */
export async function postContentBatch(
  res: ContentBatchResource,
  body: Record<string, unknown>,
  onProgress?: (task: ContentBatchTask) => void,
): Promise<{ matched: number; updated: number; skipped: number }> {
  const data = await http.post<ContentBatchTask | { matched: number; updated: number; skipped: number }>(`/admin/${res}s/batch`, body)
  if (isContentBatchTask(data)) {
    const done = await waitContentBatchTask(res, data, onProgress)
    return { matched: done.processed, updated: done.updated, skipped: done.skipped }
  }
  return data
}

/** 彻底删除前取命中数（`dry_run`，不建任务）。 */
export async function contentBatchDryRun(res: ContentBatchResource, body: Record<string, unknown>): Promise<number> {
  const data = await http.post<{ matched: number }>(`/admin/${res}s/batch`, { ...body, dry_run: true })
  return data.matched
}

/** 批量生成标签（照 v10 `Manga::batchGenerateTag()`）。 */
export function generateContentTags(res: Exclude<ContentBatchResource, 'website'>, ids: number[]) {
  return http.post<{ success: number; failed: number }>(`/admin/${res}s/generate-tags`, { ids })
}

export function batchTaskPercent(task: ContentBatchTask | null): number {
  if (!task) return 0
  if (task.status === 'done') return 100
  return task.matched > 0 ? Math.min(99, Math.floor((task.processed / task.matched) * 100)) : 0
}
