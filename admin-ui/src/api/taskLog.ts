/**
 * 任务记录 API（v11 `admin-task-log` 标签，阶段 18「部署编排」18S 交付）
 *
 * - `GET    /admin/task-logs`  列表
 * - `DELETE /admin/task-logs`  批量删除（`{ids}`，1..1000 项）
 *
 * 三条契约约束（见 `docs/contracts/openapi.yaml` 的 `admin-task-log` 标签）：
 * 1. 查询键白名单只有 `page`/`per_page`/`user_id`/`task_id`/`status`/`from`/`to`，
 *    多一个键就 422 —— 本模块只发有值的键，`undefined` 直接不出现在 query 上；
 * 2. `from`/`to` **必须成对**出现、按 `log_date` 闭区间、跨度 ≤ 90 天，否则 422 ——
 *    提交前用 {@link taskLogRangeError} 自检夹住，不拿 422 当校验；
 * 3. `DELETE` 只接受 `{ids}`，**没有 `{all: true}`** ——「清空」由
 *    {@link clearTaskLogs} 按当前筛选分页收集 id、每 1000 条一批删实现
 *    （「先收齐 id 再分批删」，不是"取一页删一页"：后者删完第 1 页后剩余数据前移，
 *    第 2 页会跳过一整页， 因此把社交四表的清空改成了服务端 `{all: true}`）。
 *
 * 行的字段是 `task_log` 全表列 + 关联展示字段（`user_name`/`task_name`
 * 关联不到时是**空串**，不是 `null`）：`id`/`user_id`/`user_name`/`task_id`/
 * `task_name`/`action`/`progress`/`status`/`points`/`log_date`/`claimed_at`/
 * `created_at`。`status`：0=进行中 1=待领取 2=已领取。
 *
 * 本模块只放取值与数据获取，**不放展示文案**。
 */
import type { TaskLogAdmin } from '@/api/generated/models/taskLogAdmin'
import type { AdminTaskLogIndexParams } from '@/api/generated/models/adminTaskLogIndexParams'
import type { V11Data } from '@/api/generated/helpers'
import {
  adminTaskLogDestroy,
  adminTaskLogIndex,
} from '@/api/generated/endpoints/admin-task-log'

export type TaskLogRow = TaskLogAdmin

/** 契约硬上限：`from`/`to` 跨度 ≤ 90 天（超了 422） */
export const TASK_LOG_MAX_RANGE_DAYS = 90

/** 契约硬上限：单次 `{ids}` 最多 1000 项（超了 422） */
export const TASK_LOG_DELETE_BATCH = 1000

/** 清空时每次拉取的页大小（契约 `per_page` 上限同样是 100） */
const CLEAR_PAGE_SIZE = 100

export type TaskLogQuery = {
  page?: number
  limit?: number
  /** 会员 ID，0/空 = 不筛 */
  userId?: number | string
  /** 任务 ID，0/空 = 不筛 */
  taskId?: number | string
  /** 0=进行中 1=待领取 2=已领取，空 = 不筛 */
  status?: number | string
  /** 按 `log_date` 的闭区间起止（`YYYY-MM-DD`），**必须成对**出现 */
  from?: string
  to?: string
}

export type TaskLogPage = {
  list: TaskLogRow[]
  total: number
  page: number
  limit: number
}

/** 区间错误码（**不是展示文案**，调用方自己映射到 i18n 文案） */
export type TaskLogRangeError = 'range_incomplete' | 'range_invalid' | 'range_too_wide'

/**
 * `from`/`to` 自检：两者都为空 → `null`（合法的"不筛日期"）；
 * 只给一个 → `range_incomplete`；不可解析/倒序 → `range_invalid`；
 * 跨度 > 90 天 → `range_too_wide`。调用方据此在提交前夹住（别拿 422 当校验）。
 */
export function taskLogRangeError(from?: string, to?: string): TaskLogRangeError | null {
  const hasFrom = Boolean(from)
  const hasTo = Boolean(to)
  if (!hasFrom && !hasTo) return null
  if (!hasFrom || !hasTo) return 'range_incomplete'
  const start = Date.parse(`${from}T00:00:00Z`)
  const end = Date.parse(`${to}T00:00:00Z`)
  if (Number.isNaN(start) || Number.isNaN(end) || end < start) return 'range_invalid'
  return Math.round((end - start) / 86400000) > TASK_LOG_MAX_RANGE_DAYS ? 'range_too_wide' : null
}

/** 正整数筛选值 → 数字；0/空/非数字 → undefined（即不下发该键） */
function positiveInt(value: number | string | undefined): number | undefined {
  const n = Number(String(value ?? '').trim())
  return Number.isFinite(n) && n > 0 ? Math.trunc(n) : undefined
}

function buildFilterParams(query: TaskLogQuery) {
  const rangeError = taskLogRangeError(query.from, query.to)
  if (rangeError) throw new Error(rangeError)
  const status = query.status === undefined || query.status === '' ? undefined : Number(query.status)
  return {
    user_id: positiveInt(query.userId),
    task_id: positiveInt(query.taskId),
    // 生成的枚举类型是 `AdminTaskLogIndexStatus`，这里按契约的 0/1/2 三态收敛后再断言
    status: (status === 0 || status === 1 || status === 2
      ? (status as AdminTaskLogIndexParams['status'])
      : undefined),
    from: query.from || undefined,
    to: query.to || undefined,
  }
}

export async function fetchTaskLogList(query: TaskLogQuery = {}): Promise<TaskLogPage> {
  const page = query.page ?? 1
  const limit = Math.min(Math.max(1, query.limit ?? 20), 100)
  const data = (await adminTaskLogIndex({
    ...buildFilterParams(query),
    page,
    per_page: limit,
  })) as unknown as V11Data<{ items?: TaskLogRow[]; pagination?: { page?: number; per_page?: number; total?: number } }>
  return {
    list: data.items || [],
    total: data.pagination?.total ?? 0,
    page: data.pagination?.page ?? page,
    limit: data.pagination?.per_page ?? limit,
  }
}

/** 去重 + 只留正整数（契约：含非正整数整批 422） */
export function normalizeTaskLogIds(ids: Array<number | string>): number[] {
  const out: number[] = []
  for (const raw of ids) {
    const n = Math.trunc(Number(raw))
    if (Number.isFinite(n) && n > 0 && !out.includes(n)) out.push(n)
  }
  return out
}

/** 批量删除（按 1000 条切批，返回实际删除行数合计） */
export async function deleteTaskLogs(ids: Array<number | string>): Promise<number> {
  const normalized = normalizeTaskLogIds(ids)
  if (!normalized.length) return 0
  let deleted = 0
  for (let i = 0; i < normalized.length; i += TASK_LOG_DELETE_BATCH) {
    const data = (await adminTaskLogDestroy({
      ids: normalized.slice(i, i + TASK_LOG_DELETE_BATCH),
    })) as unknown as V11Data<{ deleted?: number }>
    deleted += data?.deleted ?? 0
  }
  return deleted
}

/**
 * 「清空」：端点没有 `all` 参数，按当前筛选分页收集 id，再按 1000 条一批删。
 * 收集阶段不删数据（分页位置稳定），删除阶段按批推进。
 */
export async function clearTaskLogs(query: TaskLogQuery = {}): Promise<number> {
  const ids: number[] = []
  let page = 1
  for (;;) {
    const data = (await fetchTaskLogList({ ...query, page, limit: CLEAR_PAGE_SIZE }))
    if (!data.list.length) break
    ids.push(...data.list.map((row) => Number(row.id)))
    const totalPages = Math.max(1, Math.ceil(data.total / (data.limit || CLEAR_PAGE_SIZE)))
    if (page >= totalPages) break
    page += 1
  }
  return deleteTaskLogs(ids)
}
