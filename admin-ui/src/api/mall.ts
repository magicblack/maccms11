/**
 * 积分商城（v11 `admin-mall` 标签，阶段 11 任务包 11E）。
 *
 * 商品 `type=vip` 时 `ext` 必须含 `group_id` 与 `days`（1～36500 天，；旧商品可能只有四档 `duration`）；
 * `type=entity` 的 `ext` 形状不固定，页面用 JSON 文本直改。
 * 订单 `status`：0=待发放 1=已完成 2=已取消；`type=entity` 需线下处理完
 * 再调「标记完成」。
 */
import type { MallGoods } from '@/api/generated/models/mallGoods'
import type { MallGoodsWriteRequest } from '@/api/generated/models/mallGoodsWriteRequest'
import type { MallOrder } from '@/api/generated/models/mallOrder'
import type { AdminMallGoodsIndexParams } from '@/api/generated/models/adminMallGoodsIndexParams'
import { AdminMallGoodsIndexStatus } from '@/api/generated/models/adminMallGoodsIndexStatus'
import { AdminMallGoodsIndexType } from '@/api/generated/models/adminMallGoodsIndexType'
import { MallGoodsWriteRequestType } from '@/api/generated/models/mallGoodsWriteRequestType'
import type { V11Data } from '@/api/generated/helpers'
import {
  adminMallGoodsBatchDestroy,
  adminMallGoodsDestroy,
  adminMallGoodsIndex,
  adminMallGoodsStore,
  adminMallGoodsUpdate,
  adminMallOrderComplete,
  adminMallOrdersIndex,
} from '@/api/generated/endpoints/admin-mall'
import { tr } from '@/api/i18nLabels'

export type { MallGoods, MallOrder }

export const MALL_TYPE_OPTIONS = [
  { get label() { return tr('api.mall.typeVip') }, value: MallGoodsWriteRequestType.vip },
  { get label() { return tr('api.mall.typeCard') }, value: MallGoodsWriteRequestType.card },
  { get label() { return tr('api.mall.typeQuota') }, value: MallGoodsWriteRequestType.download_quota },
  { get label() { return tr('api.mall.typeEntity') }, value: MallGoodsWriteRequestType.entity },
]

export const MALL_STATUS_OPTIONS = [
  { get label() { return tr('api.mall.offline') }, value: '0' },
  { get label() { return tr('api.mall.online') }, value: '1' },
]

export const MALL_CARD_MODE_OPTIONS = [
  { get label() { return tr('api.mall.generate') }, value: 'generate' },
  { get label() { return tr('api.mall.assign') }, value: 'assign' },
]

/** 会员商品天数上限，与后端 `MallGoodsService::MAX_VIP_DAYS` 一致 */
export const MALL_MAX_VIP_DAYS = 36500

/** 旧四档 `duration` 对应的天数，编辑时换成天数回填 */
const MALL_DURATION_DAYS: Record<string, number> = { day: 1, week: 7, month: 30, year: 365 }

/** 会员商品每份发放的天数：有 `days` 用 `days`，否则按旧 `duration` 换算 */
export function mallVipDays(ext: Record<string, unknown>): number | null {
  if (typeof ext.days === 'number') return ext.days
  return MALL_DURATION_DAYS[String(ext.duration ?? '')] ?? null
}

export const MALL_ORDER_STATUS_OPTIONS = [
  { get label() { return tr('api.mall.pending') }, value: 0 },
  { get label() { return tr('api.common.job.done') }, value: 1 },
  { get label() { return tr('api.mall.canceled') }, value: 2 },
]

export function mallTypeLabel(value: string | undefined): string {
  return MALL_TYPE_OPTIONS.find((o) => o.value === value)?.label || String(value ?? '—')
}

export function mallOrderStatusLabel(value: number | string | undefined): string {
  return MALL_ORDER_STATUS_OPTIONS.find((o) => o.value === Number(value))?.label || String(value ?? '—')
}

export type MallGoodsForm = {
  name: string
  type: string
  points: string
  stock: string
  sort: string
  status: string
  group_id: string
  days: string
  card_mode: string
  card_money: string
  card_points: string
  /** 卡号/口令字符集：'' 混合、letter、num */
  role_no: string
  role_pwd: string
  quota: string
  extText: string
}

export function mallGoodsToForm(row: Partial<MallGoods>): MallGoodsForm {
  const ext = (row.ext || {}) as Record<string, unknown>
  return {
    name: String(row.name ?? ''),
    type: String(row.type ?? 'vip'),
    points: String(row.points ?? ''),
    stock: String(row.stock ?? ''),
    sort: String(row.sort ?? 0),
    status: Number(row.status ?? 1) === 1 ? '1' : '0',
    group_id: ext.group_id ? String(ext.group_id) : '',
    days: String(mallVipDays(ext) ?? 30),
    card_mode: String(ext.card_mode ?? 'generate'),
    card_money: ext.card_money != null ? String(ext.card_money) : '0',
    card_points: ext.card_points != null ? String(ext.card_points) : '',
    role_no: mallCardRole(ext.role_no),
    role_pwd: mallCardRole(ext.role_pwd),
    quota: ext.quota != null ? String(ext.quota) : '',
    extText: Object.keys(ext).length && formTypeIsEntity(String(row.type ?? 'vip')) ? JSON.stringify(ext, null, 2) : '',
  }
}

/** 卡号/口令字符集取值（v10 `MallGoods.php:120-121`），其它值视为混合 */
export const MALL_CARD_ROLES = ['', 'letter', 'num'] as const

function mallCardRole(v: unknown): string {
  return v === 'letter' || v === 'num' ? v : ''
}

function formTypeIsEntity(type: string) {
  return type === MallGoodsWriteRequestType.entity
}

/** 表单 → 写入请求；`ext` 按类型组装，JSON 解析失败由页面先拦 */
export function mallGoodsFormToWrite(form: MallGoodsForm): MallGoodsWriteRequest {
  const body: MallGoodsWriteRequest = {
    name: form.name.trim(),
    type: form.type as MallGoodsWriteRequest['type'],
    points: Number(form.points || 0),
    stock: Number(form.stock || 0),
    sort: Number(form.sort || 0),
    status: Number(form.status) as MallGoodsWriteRequest['status'],
  }
  if (form.type === MallGoodsWriteRequestType.vip) {
    body.ext = { group_id: Number(form.group_id), days: Number(form.days) }
  } else if (form.type === MallGoodsWriteRequestType.card) {
    body.ext = {
      card_mode: form.card_mode === 'assign' ? 'assign' : 'generate',
      card_money: Number(form.card_money || 0),
      card_points: Math.max(0, Math.floor(Number(form.card_points) || 0)),
      role_no: mallCardRole(form.role_no),
      role_pwd: mallCardRole(form.role_pwd),
    }
  } else if (form.type === MallGoodsWriteRequestType.download_quota) {
    body.ext = { quota: Math.max(1, Math.floor(Number(form.quota) || 1)) }
  } else {
    const text = form.extText.trim()
    body.ext = text ? (JSON.parse(text) as Record<string, unknown>) : {}
  }
  return body
}

export type MallGoodsListQuery = {
  page?: number
  limit?: number
  status?: string
  type?: string
  wd?: string
}

export function toV11MallGoodsListQuery(params: MallGoodsListQuery): AdminMallGoodsIndexParams {
  const query: AdminMallGoodsIndexParams = {
    page: params.page ?? 1,
    per_page: params.limit ?? 20,
  }
  if (params.status === '0' || params.status === '1') {
    query.status =
      params.status === '1' ? AdminMallGoodsIndexStatus.NUMBER_1 : AdminMallGoodsIndexStatus.NUMBER_0
  }
  const type = params.type
  if (
    type === AdminMallGoodsIndexType.vip ||
    type === AdminMallGoodsIndexType.card ||
    type === AdminMallGoodsIndexType.download_quota ||
    type === AdminMallGoodsIndexType.entity
  ) {
    query.type = type
  }
  const wd = String(params.wd ?? '').trim()
  if (wd) query.wd = wd
  return query
}

export async function fetchMallGoodsList(params?: MallGoodsListQuery) {
  const page = params?.page ?? 1
  const limit = params?.limit ?? 20
  const data = (await adminMallGoodsIndex(toV11MallGoodsListQuery({ ...params, page, limit }))) as unknown as V11Data<{
    items: MallGoods[]
    pagination: { page: number; per_page: number; total: number }
  }>
  const pg = data.pagination
  return { list: data.items || [], total: pg?.total ?? 0, page: pg?.page ?? page, limit: pg?.per_page ?? limit }
}

export async function createMallGoods(form: MallGoodsForm) {
  await adminMallGoodsStore(mallGoodsFormToWrite(form))
}

export async function updateMallGoods(id: number, form: MallGoodsForm) {
  await adminMallGoodsUpdate(id, mallGoodsFormToWrite(form))
}

export async function deleteMallGoods(id: number) {
  await adminMallGoodsDestroy(id)
}

/** 按 ids 批量删除（`DELETE /admin/mall/goods`，），返回实际删除数 */
export async function deleteMallGoodsBatch(ids: number[]): Promise<number> {
  const res = (await adminMallGoodsBatchDestroy({ ids })) as unknown as V11Data<{ deleted: number }>
  return Number(res?.deleted ?? 0)
}

/** 兑换订单（`GET /admin/mall/orders`，可按 status 筛选） */
export async function fetchMallOrderList(params?: { page?: number; limit?: number; status?: number }) {
  const page = params?.page ?? 1
  const limit = params?.limit ?? 20
  const query: Record<string, string | number> = { page, per_page: limit }
  if (params?.status !== undefined) query.status = params.status
  const data = (await adminMallOrdersIndex(query)) as unknown as V11Data<{
    items: MallOrder[]
    pagination: { page: number; per_page: number; total: number }
  }>
  const pg = data.pagination
  return { list: data.items || [], total: pg?.total ?? 0, page: pg?.page ?? page, limit: pg?.per_page ?? limit }
}

/** 标记实物订单已完成发货（`delivery` 留档，形状自由） */
export async function completeMallOrder(id: number, delivery?: Record<string, unknown>) {
  await adminMallOrderComplete(id, delivery ? { delivery } : {})
}
