/**
 * 站长自定义定时任务（v11 `admin-custom-schedule` 标签，阶段 19）。
 *
 * 与内置调度（`/admin/schedules`，注册表里的固定任务）是两条线：这里由站长
 * 自建，可选的动作类型来自服务端白名单（`GET /admin/custom-schedule-action-types`）。
 *
 * 三条口径：
 * 1. `schedule_type=interval` 时必须给 `interval_sec`（1~2592000）、**不能**给 `hours`、
 *    `weeks` 可选（null=每天，）；`weekly_hourly` 时 `weeks`/`hours` 必填、不能给 `interval_sec`
 *    （`weeks` CSV 元素 0-6，0=周日；`hours` CSV 两位数 00-23）。编辑时切换类型要把另一组字段显式传 null；
 * 2. `param` 的形状由各动作类型自己的 `assertParam()` 决定，契约里没有统一 schema
 *    ——前端只做「是合法 JSON 对象」的粗校验，具体字段交给服务端报错；
 * 3. `status=0`（停用）**不影响「立即执行」**；`name` 唯一，重名 422
 *    `custom_schedule_task_name_duplicate`。
 *
 * 本模块只放枚举、取值与数据获取，**不放展示文案**。
 */
import type { CustomScheduleTask } from '@/api/generated/models/customScheduleTask'
import type { CustomScheduleTaskWriteRequest } from '@/api/generated/models/customScheduleTaskWriteRequest'
import type { CustomScheduleActionType } from '@/api/generated/models/customScheduleActionType'
import type { CustomScheduleTaskRunResult } from '@/api/generated/models/customScheduleTaskRunResult'
import type { Pagination } from '@/api/generated/models/pagination'
import type { V11Data } from '@/api/generated/helpers'
import {
  adminCustomScheduleActionTypeList,
  adminCustomScheduleTaskBatchStatus,
  adminCustomScheduleTaskCreate,
  adminCustomScheduleTaskDelete,
  adminCustomScheduleTaskList,
  adminCustomScheduleTaskRun,
  adminCustomScheduleTaskShow,
  adminCustomScheduleTaskUpdate,
} from '@/api/generated/endpoints/admin-custom-schedule-task'

export type { CustomScheduleTask, CustomScheduleTaskWriteRequest, CustomScheduleActionType, CustomScheduleTaskRunResult }

/** 频率类型 */
export const CUSTOM_SCHEDULE_TYPES = ['interval', 'weekly_hourly'] as const

/** `interval` 的秒数范围（契约） */
export const CUSTOM_SCHEDULE_INTERVAL_MIN = 1
export const CUSTOM_SCHEDULE_INTERVAL_MAX = 2592000

export async function fetchCustomScheduleActionTypes(): Promise<CustomScheduleActionType[]> {
  const data = (await adminCustomScheduleActionTypeList()) as unknown as V11Data<{
    items?: CustomScheduleActionType[]
  }>
  return Array.isArray(data?.items) ? data.items : []
}

export async function fetchCustomScheduleTasks(params?: { page?: number; per_page?: number }): Promise<{
  items: CustomScheduleTask[]
  pagination: Pagination
}> {
  const data = (await adminCustomScheduleTaskList(params)) as unknown as V11Data<{
    items?: CustomScheduleTask[]
    pagination?: Pagination
  }>
  return {
    items: Array.isArray(data?.items) ? data.items : [],
    pagination: data?.pagination ?? { page: 1, per_page: 20, total: 0, total_pages: 1 },
  }
}

export async function fetchCustomScheduleTask(id: number): Promise<CustomScheduleTask> {
  return (await adminCustomScheduleTaskShow(id)) as unknown as CustomScheduleTask
}

export async function createCustomScheduleTask(body: CustomScheduleTaskWriteRequest): Promise<CustomScheduleTask> {
  return (await adminCustomScheduleTaskCreate(body)) as unknown as CustomScheduleTask
}

export async function updateCustomScheduleTask(
  id: number,
  body: CustomScheduleTaskWriteRequest,
): Promise<CustomScheduleTask> {
  return (await adminCustomScheduleTaskUpdate(id, body)) as unknown as CustomScheduleTask
}

export async function deleteCustomScheduleTask(id: number): Promise<void> {
  await adminCustomScheduleTaskDelete(id)
}

/** 批量启停：返回实际存在的条数 */
export async function setCustomScheduleTasksStatus(ids: number[], status: 0 | 1): Promise<number> {
  const data = (await adminCustomScheduleTaskBatchStatus({ ids, status })) as unknown as V11Data<{ updated?: number }>
  return Number(data?.updated ?? 0)
}

/** 立即执行：只登记/派发，返回 `next_run_at`（不影响原定频率） */
export async function runCustomScheduleTask(id: number): Promise<CustomScheduleTaskRunResult> {
  return (await adminCustomScheduleTaskRun(id)) as unknown as CustomScheduleTaskRunResult
}

/** 把表单里的参数文本转成对象：空串 → 空对象；非对象/非法 JSON → 抛错（调用方给可读提示） */
export function parseCustomScheduleParam(text: string): Record<string, unknown> {
  const trimmed = text.trim()
  if (!trimmed) return {}
  const parsed = JSON.parse(trimmed) as unknown
  if (parsed === null || typeof parsed !== 'object' || Array.isArray(parsed)) {
    throw new Error('param_not_object')
  }
  return parsed as Record<string, unknown>
}
