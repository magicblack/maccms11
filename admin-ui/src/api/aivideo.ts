/**
 * AI 短视频插件任务台（v11 `admin-plugin-aivideo` 标签，，对应 v10 `addons/mpt` 任务台）。
 *
 * 业务失败统一是 422 `aivideo_failed`，`message` 即给站长看的原因（v10 文案），页面直接展示 `ApiError.message`。
 * 本模块只放枚举/类型转换与数据获取，**不放展示文案**。
 */
import type { AivideoTask } from '@/api/generated/models/aivideoTask'
import type { AivideoPreview } from '@/api/generated/models/aivideoPreview'
import type { AivideoVodOption } from '@/api/generated/models/aivideoVodOption'
import type { AivideoAdvanceResult } from '@/api/generated/models/aivideoAdvanceResult'
import type { V11Data } from '@/api/generated/helpers'
import {
  adminPluginAivideoAdvance,
  adminPluginAivideoCleanup,
  adminPluginAivideoCronUrl,
  adminPluginAivideoPing,
  adminPluginAivideoPreview,
  adminPluginAivideoStatus,
  adminPluginAivideoTaskDestroy,
  adminPluginAivideoTaskIndex,
  adminPluginAivideoTaskRetry,
  adminPluginAivideoTaskStore,
  adminPluginAivideoVodSearch,
} from '@/api/generated/endpoints/admin-plugin-aivideo'

export type { AivideoTask, AivideoPreview, AivideoVodOption, AivideoAdvanceResult }

export const AIVIDEO_SLUG = 'aivideo'

/** 任务状态 → 文案键（v10 `status_*`）；推进中（5）后端已对外显示为 2 */
export const AIVIDEO_STATUS_KEYS: Record<number, string> = {
  0: 'statusNew',
  1: 'statusReady',
  2: 'statusRunning',
  3: 'statusDone',
  4: 'statusFailed',
}

/** 仍需推进的状态（待提交 / 已就绪 / 生成中） */
export function isAivideoPending(status: number): boolean {
  return status === 0 || status === 1 || status === 2
}

export type AivideoTaskPage = {
  items: AivideoTask[]
  total: number
  page: number
  pageCount: number
}

export async function searchAivideoVods(keyword: string): Promise<AivideoVodOption[]> {
  const data = (await adminPluginAivideoVodSearch({ wd: keyword })) as unknown as V11Data<{ items?: AivideoVodOption[] }>
  return data.items || []
}

export async function previewAivideoScript(vodId: number): Promise<AivideoPreview> {
  return (await adminPluginAivideoPreview({ vod_id: vodId })) as unknown as V11Data<AivideoPreview>
}

export async function fetchAivideoTasks(query: { page?: number; taskId?: number; vodId?: number } = {}): Promise<AivideoTaskPage> {
  const data = (await adminPluginAivideoTaskIndex({
    page: query.page ?? 1,
    ...(query.taskId ? { task_id: query.taskId } : {}),
    ...(query.vodId ? { vod_id: query.vodId } : {}),
  })) as unknown as V11Data<{ items?: AivideoTask[]; total?: number; page?: number; page_count?: number }>
  return {
    items: data.items || [],
    total: data.total ?? 0,
    page: data.page ?? 1,
    pageCount: data.page_count ?? 1,
  }
}

/** 关键词按英文逗号拆成数组提交（v10 同：逗号分隔、去空） */
export function splitAivideoTerms(raw: string): string[] {
  return raw
    .split(/[,，]/)
    .map((s) => s.trim())
    .filter((s) => s !== '')
}

export async function submitAivideoTask(body: { vodId: number; subject: string; script: string; terms: string[] }): Promise<number> {
  const data = (await adminPluginAivideoTaskStore({
    vod_id: body.vodId,
    subject: body.subject,
    script: body.script,
    terms: body.terms,
  })) as unknown as V11Data<{ task_id?: number }>
  return data.task_id ?? 0
}

export async function retryAivideoTask(id: number): Promise<void> {
  await adminPluginAivideoTaskRetry(id)
}

export async function deleteAivideoTask(id: number): Promise<void> {
  await adminPluginAivideoTaskDestroy(id)
}

/** 清理早于 `days` 天的完成/失败任务（后端钳到 1-365、单次最多 500 条），返回删除条数 */
export async function cleanupAivideoTasks(days = 30): Promise<number> {
  const data = (await adminPluginAivideoCleanup({ days })) as unknown as V11Data<{ removed?: number }>
  return data.removed ?? 0
}

export async function advanceAivideoTasks(): Promise<AivideoAdvanceResult> {
  return (await adminPluginAivideoAdvance()) as unknown as V11Data<AivideoAdvanceResult>
}

/** 测试连接：成功返回提示文案，失败抛 `ApiError`（422 `aivideo_failed`，`message` 为原因） */
export async function pingAivideo(): Promise<string> {
  const data = (await adminPluginAivideoPing()) as unknown as V11Data<{ message?: string }>
  return data.message ?? ''
}

/** 计划任务地址（配置接口里 `cron_token` 打码，这里取明文）；`path` 相对站点根，未配置 token 时为空串 */
export async function fetchAivideoCronPath(): Promise<string> {
  const data = (await adminPluginAivideoCronUrl()) as unknown as V11Data<{ path?: string }>
  return data.path ?? ''
}

/** 影片编辑页「生成宣传片」按钮是否显示（v10 `Mpt::viewFilter()`：插件已启用且配好了服务地址与 Token） */
export async function fetchAivideoEntryVisible(): Promise<boolean> {
  const data = (await adminPluginAivideoStatus()) as unknown as V11Data<{ enabled?: boolean; configured?: boolean }>
  return !!data.enabled && !!data.configured
}
