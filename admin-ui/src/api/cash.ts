/**
 * 提现审核（v11 `admin-cash` 标签，阶段 11 任务包 11E）。
 *
 * v11 是**人工审核流**：`approve`（已打款）/`reject`（已驳回）两个动作，另有批量通过
 * 。打款走线下，`money` 由服务端
 * 按 `config.cash.cash_ratio` 在申请创建时算好并落库（历史申请不受后续调
 * 比例影响）。列表可按 `status`/`user_id` 筛选，`keyword` 模糊匹配银行账号（v10 `cash_bank_no LIKE`）。
 */
import type { CashApplicationAdmin } from '@/api/generated/models/cashApplicationAdmin'
import type { CashApplicationAdminRow } from '@/api/generated/models/cashApplicationAdminRow'
import type { AdminCashApproveBatch200AllOfData } from '@/api/generated/models/adminCashApproveBatch200AllOfData'
import type { V11Data } from '@/api/generated/helpers'
import {
  adminCashApprove,
  adminCashApproveBatch,
  adminCashIndex,
  adminCashReject,
} from '@/api/generated/endpoints/admin-cash'
import { tr } from '@/api/i18nLabels'

export type { CashApplicationAdmin, CashApplicationAdminRow }

/** 0=待审核 1=已打款 2=已驳回 */
export const CASH_STATUS_OPTIONS = [
  { get label() { return tr('api.common.audit.waiting') }, value: 0 },
  { get label() { return tr('api.cash.paid') }, value: 1 },
  { get label() { return tr('api.common.audit.rejected') }, value: 2 },
]

/** 金额展示：后端是十进制字符串，去掉尾随 0（复用优惠券同一口径） */
export function formatAmount(value: unknown): string {
  const raw = String(value ?? '').trim()
  if (!raw) return '0'
  if (!raw.includes('.')) return raw
  return raw.replace(/\.?0+$/, '') || '0'
}

export function cashStatusLabel(value: number | string | undefined): string {
  return CASH_STATUS_OPTIONS.find((o) => o.value === Number(value))?.label || String(value ?? '—')
}

export function cashStatusColor(value: number | string | undefined): string {
  const n = Number(value)
  if (n === 1) return 'green'
  if (n === 2) return 'red'
  return 'orange'
}

export async function fetchCashList(params?: {
  page?: number
  limit?: number
  status?: number
  userId?: string
  keyword?: string
}) {
  const page = params?.page ?? 1
  const limit = params?.limit ?? 20
  const query: Record<string, string | number> = { page, per_page: limit }
  if (params?.status !== undefined) query.status = params.status
  const uid = String(params?.userId || '').trim()
  if (uid) query.user_id = Number(uid)
  const keyword = String(params?.keyword || '').trim()
  if (keyword) query.keyword = keyword
  const data = (await adminCashIndex(query)) as unknown as V11Data<{
    items: CashApplicationAdminRow[]
    pagination: { page: number; per_page: number; total: number }
  }>
  const pg = data.pagination
  return { list: data.items || [], total: pg?.total ?? 0, page: pg?.page ?? page, limit: pg?.per_page ?? limit }
}

/** 审核通过（视为已打款） */
export async function approveCash(id: number) {
  await adminCashApprove(id)
}

/** 批量通过：返回实际通过与被跳过（不存在或已非待审核）的 id */
export async function approveCashBatch(ids: number[]) {
  const res = (await adminCashApproveBatch({ ids })) as unknown as V11Data<AdminCashApproveBatch200AllOfData>
  return { approved: res.approved ?? [], skipped: res.skipped ?? [] }
}

/** 驳回（积分由服务端解冻退回） */
export async function rejectCash(id: number) {
  await adminCashReject(id)
}
