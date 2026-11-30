/**
 * AI 内容任务看板：`GET/DELETE /admin/ai/tasks`、`GET/DELETE /admin/ai/tasks/{id}`。
 *
 * 只看 `scope=ai_content` 的 AI 任务；`status` 为 v10 三态（`pending` = 排队中 + 运行中），每页固定 20。
 * 本模块只放取值与数据获取，展示文案走 `views.ai_task.*`。
 */
import {
  adminAiTasksBatchDestroy,
  adminAiTasksDestroy,
  adminAiTasksIndex,
  adminAiTasksShow,
} from '@/api/generated/endpoints/admin-ai-suggestions'
import type { AiTaskBoardDeleteResult } from '@/api/generated/models/aiTaskBoardDeleteResult'
import type { AiTaskBoardDetail } from '@/api/generated/models/aiTaskBoardDetail'
import type { AiTaskBoardItem } from '@/api/generated/models/aiTaskBoardItem'
import type { AiTaskBoardStats } from '@/api/generated/models/aiTaskBoardStats'

export type { AiTaskBoardDeleteResult, AiTaskBoardDetail, AiTaskBoardItem, AiTaskBoardStats }

export const AI_TASK_STATUSES = ['pending', 'done', 'failed'] as const
export type AiTaskStatus = (typeof AI_TASK_STATUSES)[number]

export const AI_TASK_PAGE_SIZE = 20

export type AiTaskPage = { stats: AiTaskBoardStats; list: AiTaskBoardItem[]; total: number; page: number }

export async function fetchAiTaskPage(query: { status?: AiTaskStatus; page?: number } = {}): Promise<AiTaskPage> {
  const data = (await adminAiTasksIndex({ status: query.status, page: query.page ?? 1 })) as unknown as {
    stats: AiTaskBoardStats
    items?: AiTaskBoardItem[]
    pagination?: { total?: number; page?: number }
  }
  return {
    stats: data.stats ?? { total: 0, done: 0, pending: 0, failed: 0 },
    list: data.items || [],
    total: data.pagination?.total ?? 0,
    page: data.pagination?.page ?? query.page ?? 1,
  }
}

export async function fetchAiTaskDetail(id: number): Promise<AiTaskBoardDetail> {
  return (await adminAiTasksShow(id)) as unknown as AiTaskBoardDetail
}

export async function deleteAiTask(id: number): Promise<AiTaskBoardDeleteResult> {
  return (await adminAiTasksDestroy(id)) as unknown as AiTaskBoardDeleteResult
}

export async function deleteAiTasks(ids: number[]): Promise<AiTaskBoardDeleteResult> {
  return (await adminAiTasksBatchDestroy({ ids })) as unknown as AiTaskBoardDeleteResult
}
