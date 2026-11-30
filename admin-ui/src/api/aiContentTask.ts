/**
 * 内容 AI 任务轮询（`GET /admin/ai/content/tasks/{id}`， 相关：#44/#252 同批的
 * 「后台读任务状态」端点）。
 *
 * SEO / 封面生成是**入队**语义：`POST /admin/ai/content/{mid}/{id}/seo` 与
 * `POST /admin/ai/vods/{id}/cover` 立即返回 `{state, task_id, seo?, cover?}`，
 * 真正调用模型在队列里。前端拿到 `task_id` 后轮询本端点，`done` 才算完成、
 * `failed` 带脱敏原因。
 *
 * 注意 mid 口径：**内容 AI 用自己的编号**（`1=vod`、`2=art`、`8=manga`），
 * 与内容表的 `mid`（vod=1/art=2/manga=12）不同，别互相套用。
 */
import { adminContentAiTaskShow } from '@/api/generated/endpoints/admin-content-ai'
import type { ContentAiTaskResult } from '@/api/generated/models/contentAiTaskResult'

export type ContentAiTask = ContentAiTaskResult

/** 读一次任务状态（不轮询） */
export async function fetchContentAiTask(taskId: number): Promise<ContentAiTask> {
  return (await adminContentAiTaskShow(taskId)) as unknown as ContentAiTask
}

/**
 * 轮询任务到终态。返回最终任务对象；超过 `maxAttempts` 时抛出超时错误交由调用方提示。
 * `intervalMs` 默认 2.5 秒（SEO/封面任务通常十几秒内完成）。
 * 传 `signal` 可在离页时取消：已 abort 则立刻抛 `content_ai_task_aborted`，不再发下一次请求。
 */
export async function waitContentAiTask(
  taskId: number,
  options: { intervalMs?: number; maxAttempts?: number; signal?: AbortSignal } = {},
): Promise<ContentAiTask> {
  const interval = options.intervalMs ?? 2500
  const maxAttempts = options.maxAttempts ?? 80

  for (let attempt = 0; attempt < maxAttempts; attempt++) {
    if (options.signal?.aborted) throw new Error('content_ai_task_aborted')
    const task = await fetchContentAiTask(taskId)
    if (task.state === 'done' || task.state === 'failed') {
      return task
    }
    await new Promise((resolve) => setTimeout(resolve, interval))
  }
  if (options.signal?.aborted) throw new Error('content_ai_task_aborted')
  throw new Error('content_ai_task_timeout')
}

/** 从 SEO/封面生成响应里取任务号（入队时才有；同步返回 `seo`/`cover` 时为 null） */
export function taskIdOf(result: unknown): number | null {
  const raw = (result as { task_id?: unknown } | null)?.task_id
  const id = Number(raw)
  return Number.isFinite(id) && id > 0 ? id : null
}
