/**
 * 签到里程碑 API（v11 `admin-sign` 标签，阶段 11 任务包 11B）
 *
 * 契约端点（`docs/contracts/openapi.yaml`，权限点 sign.*）：
 * - GET    /admin/sign/milestones       列表（含停用；`status` 服务端筛选，）
 * - GET    /admin/sign/milestones/{id}  单条（编辑按 id 读取）
 * - POST   /admin/sign/milestones       创建
 * - PUT    /admin/sign/milestones/{id}  更新（**只写提交的字段**，v10 `allowField(true)`）
 * - DELETE /admin/sign/milestones/{id}  删除（单条）
 *
 * `name` 为必填，表单与列表都要有「名称」。表单里没有的 `icon`/`description` 不提交，
 * 否则会把迁移来的值清空。
 */
import type { SignMilestoneAdmin } from '@/api/generated/models/signMilestoneAdmin'
import type { V11Data } from '@/api/generated/helpers'
import {
  adminSignMilestoneDestroy,
  adminSignMilestoneIndex,
  adminSignMilestoneShow,
  adminSignMilestoneStore,
  adminSignMilestoneUpdate,
} from '@/api/generated/endpoints/admin-sign'
import { AdminSignMilestoneIndexStatus } from '@/api/generated/models/adminSignMilestoneIndexStatus'
import { tr } from '@/api/i18nLabels'

/** 列表信封 data 段（openapiMutator 运行时只返回 data，见 generated/helpers） */
type MilestonePage = {
  items: SignMilestoneAdmin[]
  pagination: { page: number; per_page: number; total: number }
}

export type SignMilestoneRow = {
  milestone_id: number
  milestone_name?: string
  milestone_days: number | string
  milestone_points: number | string
  milestone_sort: number | string
  milestone_status: number | string
  milestone_time_add?: number | string
}

export type SignMilestoneListResult = {
  list: SignMilestoneRow[]
  total: number
  page: number
  limit: number
  title?: string
}

export type SignMilestoneInfoResult = {
  info: Partial<SignMilestoneRow>
  title?: string
}

export const MILESTONE_STATUS_OPTIONS = [
  { get label() { return tr('api.common.status.disabled') }, value: '0' },
  { get label() { return tr('api.common.status.normal') }, value: '1' },
]

/** ISO 8601 → unix 秒（沿用 formatMacTime 的秒级口径，非法值返回 0） */
function isoToUnix(iso: string | null | undefined): number {
  if (!iso) return 0
  const d = new Date(iso)
  return Number.isNaN(d.getTime()) ? 0 : Math.floor(d.getTime() / 1000)
}

function rowToMilestone(item: SignMilestoneAdmin): SignMilestoneRow {
  return {
    milestone_id: item.id,
    milestone_name: item.name,
    milestone_days: item.days,
    milestone_points: item.points,
    milestone_sort: item.sort,
    milestone_status: item.status,
    milestone_time_add: isoToUnix(item.created_at),
  }
}

function mapList(data: MilestonePage) {
  const items = data.items || []
  const page = data.pagination
  return {
    list: items.map(rowToMilestone),
    total: page?.total ?? items.length,
    page: page?.page ?? 1,
    limit: page?.per_page ?? 20,
  }
}

export async function fetchSignMilestoneList(params: {
  page?: number
  limit?: number
  status?: string
}): Promise<SignMilestoneListResult> {
  const page = params.page ?? 1
  const limit = params.limit ?? 20
  const query: { page: number; per_page: number; status?: AdminSignMilestoneIndexStatus } = { page, per_page: limit }
  if (params.status === '0' || params.status === '1') {
    query.status = params.status === '1' ? AdminSignMilestoneIndexStatus.NUMBER_1 : AdminSignMilestoneIndexStatus.NUMBER_0
  }
  const data = (await adminSignMilestoneIndex(query)) as unknown as V11Data<MilestonePage>
  return { ...mapList(data), page, limit }
}

/** 新增返回默认值，编辑按 id 读取（不再从列表第一页里找，第 100 条以后也能打开） */
export async function fetchSignMilestoneInfo(id?: number | string): Promise<SignMilestoneInfoResult> {
  if (id == null || id === '' || Number(id) === 0) {
    return { info: { milestone_id: 0, milestone_days: 1, milestone_points: 10, milestone_sort: 0, milestone_status: 1 } }
  }
  const hit = (await adminSignMilestoneShow(Number(id))) as unknown as V11Data<SignMilestoneAdmin>
  return { info: rowToMilestone(hit) }
}

/** name 必填；缺省用「连签 N 天」兜底，避免调用方漏传。只含表单里有的字段（不带 icon/description）。 */
function toWriteRequest(payload: Record<string, unknown>) {
  const days = Math.max(1, Number(payload.milestone_days ?? payload.days ?? 1))
  return {
    name: String(payload.milestone_name ?? payload.name ?? '').trim() || `连签 ${days} 天`, // i18n-ignore：缺省名写进库，前台按库值展示
    days,
    points: Math.max(0, Number(payload.milestone_points ?? payload.points ?? 0)),
    sort: Number(payload.milestone_sort ?? payload.sort ?? 0),
    status: Number(payload.milestone_status ?? payload.status ?? 1) as 0 | 1,
  }
}

export async function saveSignMilestone(payload: Record<string, unknown>): Promise<null> {
  const id = Number(payload.milestone_id ?? payload.id ?? 0)
  const body = toWriteRequest(payload)
  if (id > 0) {
    await adminSignMilestoneUpdate(id, body)
  } else {
    await adminSignMilestoneStore(body)
  }
  return null
}

/** v11 只有单条删除：逐条删，部分失败如实抛出 */
export async function deleteSignMilestones(ids: Array<number | string> | string): Promise<null> {
  const list = Array.isArray(ids) ? ids.map(Number) : String(ids).split(',').map(Number).filter((n) => n > 0)
  const results = await Promise.allSettled(list.map((id) => adminSignMilestoneDestroy(id)))
  const failed = results.filter((r) => r.status === 'rejected')
  if (failed.length) {
    const first = failed[0] as PromiseRejectedResult
    const reason = first.reason instanceof Error ? first.reason.message : tr('api.common.err.deleteFailed')
    throw new Error(failed.length > 1 ? tr('api.common.err.deleteFailedN', { n: failed.length, reason }) : reason)
  }
  return null
}

/** 批量改状态：逐条 `PUT {status}`（只写这一个字段） */
export async function patchSignMilestoneStatus(
  ids: Array<number | string> | string,
  status: '0' | '1',
): Promise<null> {
  const want = (Array.isArray(ids) ? ids.map(Number) : String(ids).split(',').map(Number)).filter((n) => n > 0)
  if (!want.length) throw new Error(tr('api.signMilestone.notFound'))
  const results = await Promise.allSettled(
    want.map((id) => adminSignMilestoneUpdate(id, { status: Number(status) as 0 | 1 })),
  )
  const failed = results.filter((r) => r.status === 'rejected')
  if (failed.length) {
    const first = failed[0] as PromiseRejectedResult
    throw new Error(first.reason instanceof Error ? first.reason.message : tr('api.common.err.setFailed'))
  }
  return null
}
