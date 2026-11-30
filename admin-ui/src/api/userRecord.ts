/**
 * 会员行为记录（v10 「会员日志 ulog」）API —— v11 `admin-user-record` 标签，
 * 阶段 18「部署编排」18S 交付。
 *
 * - `GET    /admin/user-records`  列表
 * - `DELETE /admin/user-records`  批量删除（`{ids}`，1..1000 项）
 *
 * **不是** `api/accessLog.ts`（`admin-access-log`，按请求抽样的风控日志，页面是
 * `views/user_access_log/`）：那是另一张表、另一份口径，两者不共用字段。
 * 本模块服务 `views/ulog/index.vue`（v11 表名 `user_record`）。
 *
 * 契约约束（见 `docs/contracts/admin-user-records.md`）：
 * 1. 查询键白名单只有 `page`/`per_page`/`mid`/`type`/`user_id`/`from`/`to`；
 * 2. `from`/`to` 按 `created_at` 闭区间、**必须成对**、跨度 ≤ 90 天；
 * 3. `DELETE` 只接受 `{ids}`，**没有 `{all: true}`** ——「清空」由
 *    {@link clearUserRecords} 分页收集 id 后每 1000 条一批删。
 *
 * 行字段：`id`/`user_id`/`user_name`/`mid`/`type`/`rid`/`title`/`sid`/`nid`/
 * `points`/`position`/`duration`/`touch`/`created_at`（`user_name`/`title`
 * 关联不到时是**空串**）。
 *
 * 本模块只放取值与数据获取，**不放展示文案**。
 */
import type { UserRecordAdmin } from '@/api/generated/models/userRecordAdmin'
import type { V11Data } from '@/api/generated/helpers'
import {
  adminUserRecordDestroy,
  adminUserRecordIndex,
} from '@/api/generated/endpoints/admin-user-record'

export type UserRecordRow = UserRecordAdmin

/** 契约硬上限：`from`/`to` 跨度 ≤ 90 天（超了 422） */
export const USER_RECORD_MAX_RANGE_DAYS = 90

/** 契约硬上限：单次 `{ids}` 最多 1000 项（超了 422） */
export const USER_RECORD_DELETE_BATCH = 1000

/** 清空时每次拉取的页大小（契约 `per_page` 上限同样是 100） */
const CLEAR_PAGE_SIZE = 100

export type UserRecordQuery = {
  page?: number
  limit?: number
  /** 模块 1=vod 2=art 3=topic 8=actor 9=role 11=website 12=manga，空 = 不筛 */
  mid?: number | string
  /** 行为类型（沿用 v10 ulog_type），空 = 不筛 */
  type?: number | string
  /** 会员 ID，0/空 = 不筛 */
  userId?: number | string
  /** 按 `created_at` 的闭区间起止（`YYYY-MM-DD`），**必须成对**出现 */
  from?: string
  to?: string
}

export type UserRecordPage = {
  list: UserRecordRow[]
  total: number
  page: number
  limit: number
}

/** 区间错误码（**不是展示文案**，调用方自己映射到 i18n 文案） */
export type UserRecordRangeError = 'range_incomplete' | 'range_invalid' | 'range_too_wide'

/** 语义同 `taskLogRangeError()`，只是按 `created_at` 的 90 天上限 */
export function userRecordRangeError(from?: string, to?: string): UserRecordRangeError | null {
  const hasFrom = Boolean(from)
  const hasTo = Boolean(to)
  if (!hasFrom && !hasTo) return null
  if (!hasFrom || !hasTo) return 'range_incomplete'
  const start = Date.parse(`${from}T00:00:00Z`)
  const end = Date.parse(`${to}T00:00:00Z`)
  if (Number.isNaN(start) || Number.isNaN(end) || end < start) return 'range_invalid'
  return Math.round((end - start) / 86400000) > USER_RECORD_MAX_RANGE_DAYS
    ? 'range_too_wide'
    : null
}

/** 正整数筛选值 → 数字；0/空/非数字 → undefined（即不下发该键） */
function positiveInt(value: number | string | undefined): number | undefined {
  const n = Number(String(value ?? '').trim())
  return Number.isFinite(n) && n > 0 ? Math.trunc(n) : undefined
}

function buildFilterParams(query: UserRecordQuery) {
  const rangeError = userRecordRangeError(query.from, query.to)
  if (rangeError) throw new Error(rangeError)
  const mid = positiveInt(query.mid)
  const type = positiveInt(query.type)
  return {
    mid,
    type,
    user_id: positiveInt(query.userId),
    from: query.from || undefined,
    to: query.to || undefined,
  }
}

export async function fetchUserRecordList(query: UserRecordQuery = {}): Promise<UserRecordPage> {
  const page = query.page ?? 1
  const limit = Math.min(Math.max(1, query.limit ?? 20), 100)
  const data = (await adminUserRecordIndex({
    ...buildFilterParams(query),
    page,
    per_page: limit,
  })) as unknown as V11Data<{ items?: UserRecordRow[]; pagination?: { page?: number; per_page?: number; total?: number } }>
  return {
    list: data.items || [],
    total: data.pagination?.total ?? 0,
    page: data.pagination?.page ?? page,
    limit: data.pagination?.per_page ?? limit,
  }
}

/** 去重 + 只留正整数（契约：含非正整数整批 422） */
export function normalizeUserRecordIds(ids: Array<number | string>): number[] {
  const out: number[] = []
  for (const raw of ids) {
    const n = Math.trunc(Number(raw))
    if (Number.isFinite(n) && n > 0 && !out.includes(n)) out.push(n)
  }
  return out
}

/** 批量删除（按 1000 条切批，返回实际删除行数合计） */
export async function deleteUserRecords(ids: Array<number | string>): Promise<number> {
  const normalized = normalizeUserRecordIds(ids)
  if (!normalized.length) return 0
  let deleted = 0
  for (let i = 0; i < normalized.length; i += USER_RECORD_DELETE_BATCH) {
    const data = (await adminUserRecordDestroy({
      ids: normalized.slice(i, i + USER_RECORD_DELETE_BATCH),
    })) as unknown as V11Data<{ deleted?: number }>
    deleted += data?.deleted ?? 0
  }
  return deleted
}

/** 「清空」：没有 `all` 参数，按当前筛选分页收集 id 后分批删 */
export async function clearUserRecords(query: UserRecordQuery = {}): Promise<number> {
  const ids: number[] = []
  let page = 1
  for (;;) {
    const data = await fetchUserRecordList({ ...query, page, limit: CLEAR_PAGE_SIZE })
    if (!data.list.length) break
    ids.push(...data.list.map((row) => Number(row.id)))
    const totalPages = Math.max(1, Math.ceil(data.total / (data.limit || CLEAR_PAGE_SIZE)))
    if (page >= totalPages) break
    page += 1
  }
  return deleteUserRecords(ids)
}
