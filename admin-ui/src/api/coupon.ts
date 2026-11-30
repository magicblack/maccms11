/**
 * 优惠券（v11 `admin-coupon` 标签，阶段 11「会员变现」任务包 11D）。
 *
 * 契约（阶段 18R 起列表支持筛选，未知参数 422 严格校验）：
 * - `status`：0=停用 1=启用；`scene`：`all`/`recharge`；`type`：`amount`/`discount`；
 *   `wd`（≤100 字符）：`name` 包含匹配，`%`/`_`/`\` 按字面量处理。
 *   枚举取值一律以生成的 `AdminCouponsIndexParams` 为准。
 * - 删除：`DELETE /admin/coupons/{id}` 单条；`DELETE /admin/coupons` 批量（ids）。
 */
import type { Coupon } from '@/api/generated/models/coupon'
import { toPickerDateTimeValue } from '@/utils/dateUtil'
import type { CouponWriteRequest } from '@/api/generated/models/couponWriteRequest'
import type { AdminCouponsIndexParams } from '@/api/generated/models/adminCouponsIndexParams'
import { AdminCouponsIndexScene } from '@/api/generated/models/adminCouponsIndexScene'
import { AdminCouponsIndexStatus } from '@/api/generated/models/adminCouponsIndexStatus'
import { AdminCouponsIndexType } from '@/api/generated/models/adminCouponsIndexType'
import { AdminCouponsIndexValidity } from '@/api/generated/models/adminCouponsIndexValidity'
import type { V11Data } from '@/api/generated/helpers'
import {
  adminCouponsDestroy,
  adminCouponsDestroyBatch,
  adminCouponsIndex,
  adminCouponsStore,
  adminCouponsUpdate,
} from '@/api/generated/endpoints/admin-coupon'
import { tr } from '@/api/i18nLabels'

export type { Coupon }

/** 券类型：满减按「元」，折扣按 0~1 的支付比例（0.9 = 9 折） */
export const COUPON_TYPE_OPTIONS = [
  { get label() { return tr('api.coupon.amount') }, value: 'amount' },
  { get label() { return tr('api.coupon.discount') }, value: 'discount' },
]

export const COUPON_SCENE_OPTIONS = [
  { get label() { return tr('api.coupon.scopeAll') }, value: 'all' },
  { get label() { return tr('api.coupon.scopeRecharge') }, value: 'recharge' },
  { get label() { return tr('api.coupon.scopeVip') }, value: 'vip' },
]

export const COUPON_VALIDITY_OPTIONS = [
  { get label() { return tr('api.coupon.active') }, value: 'active' },
  { get label() { return tr('api.coupon.expired') }, value: 'expired' },
]

export const COUPON_STATUS_OPTIONS = [
  { get label() { return tr('api.common.status.stopped') }, value: '0' },
  { get label() { return tr('api.common.status.enabled') }, value: '1' },
]

export function couponTypeLabel(value: string | undefined): string {
  return COUPON_TYPE_OPTIONS.find((o) => o.value === value)?.label || String(value ?? '—')
}

export function couponSceneLabel(value: string | undefined): string {
  return COUPON_SCENE_OPTIONS.find((o) => o.value === value)?.label || String(value ?? '—')
}

/** 金额展示：后端是十进制字符串（`"20.00"`），去掉无意义的尾随 0 再展示 */
export function formatAmount(value: unknown): string {
  const raw = String(value ?? '').trim()
  if (!raw) return '0'
  if (!raw.includes('.')) return raw
  return raw.replace(/\.?0+$/, '') || '0'
}

/** 面值展示：满减补「元」，折扣换算成「X 折」（入参放宽，便于表格直接传行记录） */
export function couponValueLabel(row: { type?: unknown; value?: unknown }): string {
  if (row.type === 'discount') {
    const n = Number(row.value)
    return Number.isFinite(n) ? tr('api.coupon.zhe', { zhe: (n * 10).toFixed(1).replace(/\.0$/, ''), off: Number(((1 - n) * 100).toFixed(1)) }) : formatAmount(row.value)
  }
  return tr('api.coupon.yuan', { amount: formatAmount(row.value) })
}

export type CouponListResult = {
  list: Coupon[]
  total: number
  page: number
  limit: number
}

/** 列表筛选入参：页面控件给的都是字符串，空值/未选一律不下发 */
export type CouponListQuery = {
  page?: number
  limit?: number
  status?: string
  scene?: string
  type?: string
  validity?: string
  wd?: string
}

/**
 * 页面筛选控件 → 查询参数。枚举取值取自生成的 `AdminCouponsIndexParams`，
 * 只有命中契约枚举的值才下发（避免旧选项值把 422 打回来）。
 */
export function toV11CouponListQuery(params: CouponListQuery): AdminCouponsIndexParams {
  const query: AdminCouponsIndexParams = {
    page: params.page ?? 1,
    per_page: params.limit ?? 20,
  }
  if (params.status === '0' || params.status === '1') {
    query.status =
      params.status === '1' ? AdminCouponsIndexStatus.NUMBER_1 : AdminCouponsIndexStatus.NUMBER_0
  }
  if (params.scene === AdminCouponsIndexScene.all || params.scene === AdminCouponsIndexScene.recharge || params.scene === AdminCouponsIndexScene.vip) {
    query.scene = params.scene
  }
  if (params.type === AdminCouponsIndexType.amount || params.type === AdminCouponsIndexType.discount) {
    query.type = params.type
  }
  if (params.validity === AdminCouponsIndexValidity.active || params.validity === AdminCouponsIndexValidity.expired) {
    query.validity = params.validity
  }
  const wd = String(params.wd ?? '').trim()
  if (wd) query.wd = wd
  return query
}

export async function fetchCouponList(params?: CouponListQuery): Promise<CouponListResult> {
  const page = params?.page ?? 1
  const limit = params?.limit ?? 20
  const data = (await adminCouponsIndex(
    toV11CouponListQuery({ ...params, page, limit }),
  )) as unknown as V11Data<{
    items: Coupon[]
    pagination: { page: number; per_page: number; total: number }
  }>
  const pg = data.pagination
  return {
    list: data.items || [],
    total: pg?.total ?? 0,
    page: pg?.page ?? page,
    limit: pg?.per_page ?? limit,
  }
}

/** 表单字符串口径（口径：数值用短文本，转换放 api 层） */
export type CouponForm = {
  name: string
  type: string
  value: string
  min_price: string
  scene: string
  target: string
  /** 适用 VIP 组 */
  vip_groups: number[]
  /** 适用时长档位（不勾 = 不限） */
  vip_longs: string[]
  total: string
  start_at: string
  end_at: string
  status: string
}

export function couponToForm(row: Partial<Coupon>): CouponForm {
  const rawTarget = row.target as unknown
  let vipGroups: number[] = []
  let vipLongs: string[] = []
  if (rawTarget && typeof rawTarget === 'object' && !Array.isArray(rawTarget)) {
    const tObj = rawTarget as { groups?: number[]; longs?: string[] }
    vipGroups = (tObj.groups || []).map(Number)
    vipLongs = [...(tObj.longs || [])]
  }
  return {
    name: String(row.name ?? ''),
    type: String(row.type ?? 'amount'),
    value: String(row.value ?? ''),
    min_price: String(row.min_price ?? '0'),
    scene: String(row.scene ?? 'all'),
    target: Array.isArray(row.target) ? row.target.join(',') : '',
    vip_groups: vipGroups,
    vip_longs: vipLongs,
    total: String(row.total ?? 0),
    start_at: toPickerDateTimeValue(row.start_at),
    end_at: toPickerDateTimeValue(row.end_at),
    status: Number(row.status ?? 1) === 1 ? '1' : '0',
  }
}

/**
 * 表单 → 写入请求（数值/布尔在这里转换；`scene=all` 时 target 恒为 null）。
 * `per_user` 固定 1（v10 每人限领 1 张，）；`allowedGroupIds` 给出时只提交仍可选的组，
 * 已删除/停用的组不再提交（否则服务端 422）。
 */
export function couponFormToWrite(form: CouponForm, allowedGroupIds?: number[]): CouponWriteRequest {
  const body: CouponWriteRequest = {
    name: form.name.trim(),
    type: form.type as CouponWriteRequest['type'],
    value: Number(form.value),
    min_price: Number(form.min_price || 0),
    scene: form.scene as CouponWriteRequest['scene'],
    total: Number(form.total || 0),
    per_user: 1,
    status: Number(form.status) as CouponWriteRequest['status'],
  }
  if (form.scene === 'recharge') {
    const target = form.target
      .split(/[,，\s]+/)
      .map((s) => s.trim())
      .filter(Boolean)
    body.target = target.length ? target : null
  } else if (form.scene === 'vip') {
    const groups = form.vip_groups.filter((n) => n >= 3 && (!allowedGroupIds || allowedGroupIds.includes(n)))
    const longs = form.vip_longs.filter((v) => ['day', 'week', 'month', 'year'].includes(v))
    body.target = groups.length || longs.length ? { groups, longs } : null
  }
  body.start_at = form.start_at || null
  body.end_at = form.end_at || null
  return body
}

export async function createCoupon(form: CouponForm, allowedGroupIds?: number[]) {
  await adminCouponsStore(couponFormToWrite(form, allowedGroupIds))
}

export async function updateCoupon(id: number, form: CouponForm, allowedGroupIds?: number[]) {
  await adminCouponsUpdate(id, couponFormToWrite(form, allowedGroupIds))
}

export async function deleteCoupon(id: number) {
  await adminCouponsDestroy(id)
}

export const COUPON_BATCH_DELETE_MAX = 1000

export function normalizeCouponIds(ids: Array<number | string>): number[] {
  const out: number[] = []
  for (const raw of ids) {
    const n = Math.trunc(Number(raw))
    if (!Number.isFinite(n) || n <= 0) continue
    if (!out.includes(n)) out.push(n)
  }
  return out.slice(0, COUPON_BATCH_DELETE_MAX)
}

export async function deleteCoupons(ids: Array<number | string>): Promise<{ deleted: number }> {
  const normalized = normalizeCouponIds(ids)
  if (!normalized.length) return { deleted: 0 }
  const data = (await adminCouponsDestroyBatch({ ids: normalized })) as unknown as V11Data<{
    deleted?: number
  }>
  return { deleted: Number(data?.deleted ?? 0) }
}
