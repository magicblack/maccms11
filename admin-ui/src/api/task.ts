/**
 * 任务模块 API
 *
 * 「任务管理」段走 v11 `admin-task` 标签（阶段 11 任务包 11B）：
 * - GET    /admin/tasks       列表（含停用；`status`/`type`/`wd` 服务端筛选，）
 * - GET    /admin/tasks/{id}  单条（含 `i18n` 译文）
 * - POST   /admin/tasks       创建（可带 `i18n`）
 * - PUT    /admin/tasks/{id}  更新（主表**整体替换**，`i18n` 只写出现的语言）
 * - DELETE /admin/tasks/{id}  删除（单条，连带译文）
 *
 * 只含 v11 半边（`/admin/tasks`）。原 v10 的「任务记录」两函数随兼容层删除，
 * 对应页面（任务记录）保留为壳、等 v11 端点。
 * （见 admin-ui/）。
 */
import type { TaskAdmin } from '@/api/generated/models/taskAdmin'
import type { TaskAdminDetail } from '@/api/generated/models/taskAdminDetail'
import type { TaskWriteRequest } from '@/api/generated/models/taskWriteRequest'
import type { AdminTaskIndexParams } from '@/api/generated/models/adminTaskIndexParams'
import { AdminTaskIndexStatus } from '@/api/generated/models/adminTaskIndexStatus'
import { AdminTaskIndexType } from '@/api/generated/models/adminTaskIndexType'
import type { V11Data } from '@/api/generated/helpers'
import {
  adminTaskDestroy,
  adminTaskIndex,
  adminTaskShow,
  adminTaskStore,
  adminTaskUpdate,
} from '@/api/generated/endpoints/admin-task'
import { tr } from '@/api/i18nLabels'

/** 一种语言的任务译文（`task_i18n`） */
export type TaskI18nEntry = { name: string; description: string }

/** 列表信封 data 段（openapiMutator 运行时只返回 data，见 generated/helpers） */
type TaskPage = {
  items: TaskAdmin[]
  pagination: { page: number; per_page: number; total: number }
}

export type TaskRow = {
  task_id: number
  task_type: number | string
  task_name: string
  task_desc?: string
  /** 表单不编辑，原样带回（PUT 是整体替换，不带会被清空） */
  task_icon?: string
  task_action: string
  task_points: number | string
  task_target: number | string
  task_sort: number | string
  task_status: number | string
  task_time?: number | string
  task_time_add?: number | string
}

export type TaskLogRow = {
  log_id: number
  user_id: number | string
  task_id: number | string
  task_action: string
  log_progress: number | string
  log_points: number | string
  log_date: string
  log_status: number | string
  log_time?: number | string
  log_claim_time?: number | string
}

export type TaskListResult = {
  list: TaskRow[]
  total: number
  page: number
  limit: number
  title?: string
}

export type TaskLogListResult = {
  list: TaskLogRow[]
  total: number
  page: number
  limit: number
  title?: string
}

export type TaskInfoResult = {
  info: Partial<TaskRow>
  i18n: Record<string, TaskI18nEntry>
  title?: string
}

export const TASK_STATUS_OPTIONS = [
  { get label() { return tr('api.common.status.disabled') }, value: '0' },
  { get label() { return tr('api.common.status.normal') }, value: '1' },
]

export const TASK_TYPE_OPTIONS = [
  { get label() { return tr('api.task.daily') }, value: '1' },
  { get label() { return tr('api.task.novice') }, value: '2' },
]

export const TASK_LOG_STATUS_OPTIONS = [
  { get label() { return tr('api.task.doing') }, value: '0' },
  { get label() { return tr('api.common.job.done') }, value: '1' },
  { get label() { return tr('api.task.claimed') }, value: '2' },
]

export function taskTypeLabel(type: number | string) {
  return Number(type) === 1 ? tr('api.task.daily') : tr('api.task.novice')
}

export function taskLogStatusLabel(status: number | string) {
  const n = Number(status)
  if (n === 0) return tr('api.task.doing')
  if (n === 1) return tr('api.common.job.done')
  return tr('api.task.claimed')
}

/** ISO 8601 → unix 秒（沿用 formatMacTime 的秒级口径，非法值返回 0） */
function isoToUnix(iso: string | null | undefined): number {
  if (!iso) return 0
  const d = new Date(iso)
  return Number.isNaN(d.getTime()) ? 0 : Math.floor(d.getTime() / 1000)
}

function rowToTask(item: TaskAdmin): TaskRow {
  return {
    task_id: item.id,
    task_type: item.type,
    task_name: item.name,
    task_desc: item.description,
    task_icon: item.icon,
    task_action: item.action,
    task_points: item.points,
    task_target: item.target,
    task_sort: item.sort,
    task_status: item.status,
    task_time_add: isoToUnix(item.created_at),
  }
}

export async function fetchTaskList(params: {
  page?: number
  limit?: number
  status?: string
  type?: string
  wd?: string
}): Promise<TaskListResult> {
  const page = params.page ?? 1
  const limit = params.limit ?? 20
  const query: AdminTaskIndexParams = { page, per_page: limit }
  if (params.status === '0' || params.status === '1') {
    query.status = params.status === '1' ? AdminTaskIndexStatus.NUMBER_1 : AdminTaskIndexStatus.NUMBER_0
  }
  if (params.type === '1' || params.type === '2') {
    query.type = params.type === '1' ? AdminTaskIndexType.NUMBER_1 : AdminTaskIndexType.NUMBER_2
  }
  const wd = String(params.wd || '').trim()
  if (wd) query.wd = wd
  const data = (await adminTaskIndex(query)) as unknown as V11Data<TaskPage>
  const items = (data.items || []).map(rowToTask)
  const pg = data.pagination
  return {
    list: items,
    total: pg?.total ?? items.length,
    page: pg?.page ?? page,
    limit: pg?.per_page ?? limit,
  }
}

/** 新增返回默认值，编辑按 id 读取（含译文；第 100 条以后也能打开） */
export async function fetchTaskInfo(id: number | string): Promise<TaskInfoResult> {
  if (Number(id) === 0) {
    return {
      info: { task_id: 0, task_type: 1, task_name: '', task_desc: '', task_icon: '', task_action: '', task_points: 0, task_target: 1, task_sort: 0, task_status: 1 },
      i18n: {},
    }
  }
  const hit = (await adminTaskShow(Number(id))) as unknown as V11Data<TaskAdminDetail>
  return { info: rowToTask(hit), i18n: (hit.i18n || {}) as Record<string, TaskI18nEntry> }
}

/**
 * PUT 为整体替换：把表单全字段带上；`action` 全站唯一，重复返回 422 task_action_duplicate。
 * `i18n` 只写出现的语言；某语言名称与描述都清空时传 `null` 删除该语言（与 v10 留空即不显示译文一致）。
 */
export async function saveTask(payload: Record<string, unknown>, i18n?: Record<string, TaskI18nEntry>): Promise<null> {
  const id = Number(payload.task_id ?? payload.id ?? 0)
  const body: TaskWriteRequest = {
    name: String(payload.task_name ?? payload.name ?? '').trim(),
    type: Number(payload.task_type ?? payload.type ?? 1) as 1 | 2,
    action: String(payload.task_action ?? payload.action ?? '').trim(),
    icon: String(payload.task_icon ?? payload.icon ?? ''),
    description: String(payload.task_desc ?? payload.description ?? ''),
    points: Math.max(0, Number(payload.task_points ?? payload.points ?? 0)),
    target: Math.max(1, Number(payload.task_target ?? payload.target ?? 1)),
    sort: Number(payload.task_sort ?? payload.sort ?? 0),
    status: Number(payload.task_status ?? payload.status ?? 1) as 0 | 1,
  }
  if (i18n) {
    body.i18n = Object.fromEntries(
      Object.entries(i18n).map(([lang, e]) => {
        const name = String(e.name || '').trim()
        const description = String(e.description || '').trim()
        return [lang, name || description ? { name, description } : null]
      }),
    )
  }
  if (id > 0) {
    await adminTaskUpdate(id, body)
  } else {
    await adminTaskStore(body)
  }
  return null
}

/** v11 只有单条删除：逐条删，部分失败如实抛出 */
export async function deleteTasks(ids: Array<number | string> | string): Promise<null> {
  const list = Array.isArray(ids) ? ids.map(Number) : String(ids).split(',').map(Number).filter((n) => n > 0)
  const results = await Promise.allSettled(list.map((id) => adminTaskDestroy(id)))
  const failed = results.filter((r) => r.status === 'rejected')
  if (failed.length) {
    const first = failed[0] as PromiseRejectedResult
    const reason = first.reason instanceof Error ? first.reason.message : tr('api.common.err.deleteFailed')
    throw new Error(failed.length > 1 ? tr('api.common.err.deleteFailedN', { n: failed.length, reason }) : reason)
  }
  return null
}

/** 无批量状态端点：逐条按 id 读取后整体替换（不带 `i18n`，译文不动） */
export async function patchTaskStatus(
  ids: Array<number | string> | string,
  status: '0' | '1',
): Promise<null> {
  const want = (Array.isArray(ids) ? ids.map(Number) : String(ids).split(',').map(Number)).filter((n) => n > 0)
  if (!want.length) throw new Error(tr('api.task.notFound'))
  const results = await Promise.allSettled(
    want.map(async (id) => {
      const item = (await adminTaskShow(id)) as unknown as V11Data<TaskAdminDetail>
      return adminTaskUpdate(item.id, {
        name: item.name,
        type: item.type as 1 | 2,
        action: item.action,
        icon: item.icon,
        description: item.description,
        points: item.points,
        target: item.target,
        sort: item.sort,
        status: Number(status) as 0 | 1,
      })
    }),
  )
  const failed = results.filter((r) => r.status === 'rejected')
  if (failed.length) {
    const first = failed[0] as PromiseRejectedResult
    throw new Error(first.reason instanceof Error ? first.reason.message : tr('api.common.err.setFailed'))
  }
  return null
}

// —— 任务记录（v11 暂无后台端点，保持 mac 协议；处置待裁定） ——
