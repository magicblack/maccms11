/**
 * 后台积分台账（v11 `admin-points` 标签，阶段 11「会员变现」任务包 11A）。
 *
 * 契约见 `docs/contracts/admin-points.md`。三个端点：
 * - `GET /admin/points/ledger`              全站流水（只读）
 * - `GET /admin/users/{id}/points/ledger`   单个会员流水（只读）
 * - `POST /admin/users/{id}/points/adjust`  人工调账
 *
 * 台账**只追加**：契约里没有任何删除端点，页面上也不该出现删除入口。
 */
import type { PointsLedgerEntryAdmin } from '@/api/generated/models/pointsLedgerEntryAdmin'
import type { AdminPointsAdjustResult } from '@/api/generated/models/adminPointsAdjustResult'
import type { V11Data } from '@/api/generated/helpers'
import {
  adminPointsLedgerBatchDelete,
  adminPointsLedgerList,
  adminUserPointsAdjust,
  adminUserPointsLedger,
} from '@/api/generated/endpoints/admin-points'

export type PointsLedgerRow = PointsLedgerEntryAdmin & {
  /** ISO 时间转 unix 秒，列表按既有 `formatTime` 习惯展示 */
  created_ts: number
}

export type PointsLedgerResult = {
  list: PointsLedgerRow[]
  total: number
  page: number
  limit: number
}

export type PointsAdjustPayload = {
  /** 有符号：正数增加、负数扣减；不得为 0 */
  delta: number
  remark?: string
  /** 调用方生成，同一键重复提交只记一次台账 */
  idempotencyKey: string
}

/**
 * 业务类型字典：与服务端 `PointsBizTypeRegistry` 的常量逐一对应（：原先只登记了 `admin_adjust`，
 * 下拉筛不出其它类型）。文案走 `views.plog.bizTypes.<code>`，九种语言。
 * 分销佣金在 v10 是 `plog_type` 4/5/6 三个类型，v11 合成一个 `invite_commission`，按 `commission_level` 拆回三项。
 */
export const POINTS_BIZ_TYPE_CODES = [
  'admin_adjust',
  'recharge',
  'card_redeem',
  'user_register',
  'invite_register',
  'invite_visit',
  'invite_commission',
  'invite_commission_reversal',
  'invite_milestone',
  'group_upgrade',
  'content_unlock',
  'mpt_rule_unlock',
  'cash_withdraw',
  'sign_in',
  'sign_milestone',
  'task_reward',
  'mall_redeem',
  'seckill_purchase',
] as const

export const COMMISSION_LEVELS = [1, 2, 3] as const

/** 流水类型文案：分销佣金带层级时显示「N级分销」（v10 `plog_type` 4/5/6 的名字），未登记的类型原样显示 */
export function pointsBizTypeLabel(
  t: (key: string) => string,
  value: string | undefined | null,
  commissionLevel?: number | null,
): string {
  if (!value) return '—'
  if (value === 'invite_commission' && commissionLevel) return t(`views.plog.commissionLevel${commissionLevel}`)
  return (POINTS_BIZ_TYPE_CODES as readonly string[]).includes(value) ? t(`views.plog.bizTypes.${value}`) : value
}

/** 下拉的值：普通类型就是 `biz_type`；分销某一级为 `commission:<N>` */
export function ledgerTypeFilter(value: string | undefined): { bizType?: string; commissionLevel?: number } {
  if (!value) return {}
  const m = /^commission:([123])$/.exec(value)
  return m ? { commissionLevel: Number(m[1]) } : { bizType: value }
}

/** ISO 8601 → unix 秒（沿用 contentCommon 的 `isoToUnix` 口径，非法值返回 0） */
function isoToUnix(iso: string | null | undefined): number {
  if (!iso) return 0
  const d = new Date(iso)
  return Number.isNaN(d.getTime()) ? 0 : Math.floor(d.getTime() / 1000)
}

function mapRow(item: PointsLedgerEntryAdmin): PointsLedgerRow {
  return { ...item, created_ts: isoToUnix(item.created_at) }
}

/**
 * 时间范围：契约要求 `start_date`/`end_date` **同时出现或同时缺省**，
 * 且跨度不超过 `config.points.query_range_max_days`（默认 90 天）——
 * 这里在同一个地方拼装，避免调用方只传一个导致 422。
 */
export type PointsLedgerQuery = {
  userId?: number
  bizType?: string
  /** 分销层级 1/2/3 */
  commissionLevel?: number
  /** `YYYY-MM-DD`，两值同时给才生效 */
  startDate?: string
  endDate?: string
}

function buildQuery(params?: PointsLedgerQuery) {
  const query: Record<string, string | number> = {}
  if (params?.userId) query.user_id = params.userId
  if (params?.bizType) query.biz_type = params.bizType
  if (params?.commissionLevel) query.commission_level = params.commissionLevel
  if (params?.startDate && params?.endDate) {
    query.start_date = params.startDate
    query.end_date = params.endDate
  }
  return query
}

async function readLedger(
  call: () => Promise<unknown>,
  page: number,
  limit: number,
): Promise<PointsLedgerResult> {
  const data = (await call()) as unknown as V11Data<{
    items: PointsLedgerEntryAdmin[]
    pagination: { page: number; per_page: number; total: number }
  }>
  const pg = data.pagination
  return {
    list: (data.items || []).map(mapRow),
    total: pg?.total ?? 0,
    page: pg?.page ?? page,
    limit: pg?.per_page ?? limit,
  }
}

/** 全站流水（`GET /admin/points/ledger`） */
export async function fetchPointsLedger(
  params?: PointsLedgerQuery & { page?: number; limit?: number },
): Promise<PointsLedgerResult> {
  const page = params?.page ?? 1
  const limit = params?.limit ?? 20
  return readLedger(
    () => adminPointsLedgerList({ ...buildQuery(params), page, per_page: limit }),
    page,
    limit,
  )
}

/** 单个会员的流水（`GET /admin/users/{id}/points/ledger`） */
export async function fetchUserPointsLedger(
  userId: number,
  params?: { page?: number; limit?: number },
): Promise<PointsLedgerResult> {
  const page = params?.page ?? 1
  const limit = params?.limit ?? 20
  return readLedger(
    () => adminUserPointsLedger(userId, { page, per_page: limit }),
    page,
    limit,
  )
}

/**
 * 人工调账（`POST /admin/users/{id}/points/adjust`）。
 *
 * 幂等键的用法：**同一次「点击」在失败重试时要沿用同一个键**，这样网络抖动
 * 重发不会记两次账；返回 `idempotent_replay === true` 表示本次命中了已有结果。
 */
export async function adjustUserPoints(userId: number, payload: PointsAdjustPayload) {
  const body = {
    delta: payload.delta,
    remark: payload.remark || '',
    idempotency_key: payload.idempotencyKey,
  }
  return (await adminUserPointsAdjust(userId, body)) as unknown as V11Data<AdminPointsAdjustResult>
}

/**
 * 生成一次调账操作的幂等键。调用时机是「用户点开调账表单」而不是「点提交」——
 * 后者会在每次重试时换键，幂等保护就失效了。
 */
export function newIdempotencyKey(userId: number): string {
  const rand = Math.random().toString(36).slice(2, 10)
  return `admin-adjust-${userId}-${Date.now()}-${rand}`
}

/** 删除流水（DELETE /admin/points/ledger， 后台已支持；v10 `Plog::del()`）：`ids` 或全部。只删流水，不改余额。 */
export async function deletePointsLedger(target: { ids: number[] } | { all: true }): Promise<{ deleted: number }> {
  const data = (await adminPointsLedgerBatchDelete(target)) as unknown as { deleted?: number }
  return { deleted: Number(data?.deleted ?? 0) }
}
