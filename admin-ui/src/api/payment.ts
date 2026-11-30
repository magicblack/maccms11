/**
 * 储值订单与支付回调流水（v11 `admin-orders` / `admin-payment-callbacks` 标签，
 * 阶段 15「API 平台」任务包 15E）。
 *
 * 订单可按选中 id 删除或全部清空，
 * 不改状态；回调流水没有任何写操作。
 * 契约里的重放端点（`POST /admin/payment-callbacks/{id}/replay`，权限点
 * `order.replay`）**有意不接前端**：它服务的是「网关密钥配错后补账」这类偶发
 * 运维场景，而本页其余部分全只读、前端又没有权限点机制（只读管理员会看见
 * 按钮、点下去才 403）。运维需要时直接调该端点。
 *
 * 本模块只放数值/枚举与数据获取，**不放任何展示文案**——文案一律走
 * `views.order.*` / `components.panels.paymentCallback.*` 九语词条。
 */
import type { PaymentOrder } from '@/api/generated/models/paymentOrder'
import type { PaymentOrderAdminRow } from '@/api/generated/models/paymentOrderAdminRow'
import type { BatchDeleteByIdsOrAll } from '@/api/generated/models/batchDeleteByIdsOrAll'
import type { PaymentCallbackLog } from '@/api/generated/models/paymentCallbackLog'
import type { V11Data } from '@/api/generated/helpers'
import { adminOrderBatchDelete, adminOrderShow, adminOrdersIndex } from '@/api/generated/endpoints/admin-orders'
import {
  adminPaymentCallbackShow,
  adminPaymentCallbacksIndex,
} from '@/api/generated/endpoints/admin-payment-callbacks'

export type { PaymentOrder, PaymentOrderAdminRow, PaymentCallbackLog }

/** 0=待支付 1=已支付 2=已取消（2 是迁移预留值，当前无业务路径写入） */
export const PAYMENT_ORDER_STATUSES = [0, 1, 2] as const

/** 回调来源：gateway=真实网关回调，replay=站长手工重放 */
export const PAYMENT_CALLBACK_SOURCES = ['gateway', 'replay'] as const

/*
 * 另两组取值的口径（展示层映射在 `components/payment/PaymentCallbackPanel.vue`，
 * 这里只记契约事实，不再各导一份常量避免两处漂移）：
 *
 * - `verify_result`：`passed` / `failed` / `not_attempted`（未及验签就被拒，如驱动不支持）；
 * - `process_result`：`accepted`（含幂等命中）或拒绝原因
 *   `pay_sign_invalid` / `pay_trade_not_success` / `pay_amount_mismatch` /
 *   `pay_driver_not_supported` / `order_not_found`。
 *   （重放结果体的 `error` 是另一套口径——原始 `ErrorCode`，「订单查无」在那里
 *   叫 `not_found`；本模块不消费重放，故不涉及。）
 */
export type PaymentPage = { page: number; per_page: number; total: number }

export type PaymentOrderQuery = {
  page?: number
  limit?: number
  status?: number
  payType?: string
  userId?: string
  /** 精确匹配订单号（v10 是模糊匹配，v11 不是） */
  code?: string
  /** `YYYY-MM-DD`，须与 endDate 同时出现 */
  startDate?: string
  endDate?: string
}

export type PaymentCallbackQuery = {
  page?: number
  limit?: number
  driver?: string
  orderCode?: string
  source?: string
  startDate?: string
  endDate?: string
}

function toPage<T>(data: V11Data<{ items: T[]; pagination: PaymentPage }>, page: number, limit: number) {
  const pg = data.pagination
  return {
    list: data.items || [],
    total: pg?.total ?? 0,
    page: pg?.page ?? page,
    limit: pg?.per_page ?? limit,
  }
}

/** `start_date`/`end_date` 必须成对出现，只给一半后端直接 422 */
function withRange(target: Record<string, string | number>, start?: string, end?: string) {
  if (start && end) {
    target.start_date = start
    target.end_date = end
  }
}

export async function fetchPaymentOrderList(params?: PaymentOrderQuery) {
  const page = params?.page ?? 1
  const limit = params?.limit ?? 20
  const query: Record<string, string | number> = { page, per_page: limit }
  if (params?.status !== undefined) query.status = params.status
  const payType = String(params?.payType || '').trim()
  if (payType) query.pay_type = payType
  /* 判数值不判字符串：`Number('abc')` 是 NaN、`'0'` 也过不了后端 `integer|gt:0`，
     两者都会变成一次 422（同 plog 页口径） */
  const uid = Number(String(params?.userId ?? '').trim())
  if (Number.isInteger(uid) && uid > 0) query.user_id = uid
  const code = String(params?.code || '').trim()
  if (code) query.code = code
  withRange(query, params?.startDate, params?.endDate)

  const data = (await adminOrdersIndex(query)) as unknown as V11Data<{
    items: PaymentOrderAdminRow[]
    pagination: PaymentPage
  }>
  return toPage(data, page, limit)
}

/** 删除订单：`{ids}` 删选中，`{all: true}` 清空（只删订单记录，不动会员积分） */
export async function deletePaymentOrders(target: BatchDeleteByIdsOrAll) {
  await adminOrderBatchDelete(target)
}

export async function fetchPaymentOrder(id: number) {
  const data = (await adminOrderShow(id)) as unknown as V11Data<PaymentOrder>
  return data
}

export async function fetchPaymentCallbackList(params?: PaymentCallbackQuery) {
  const page = params?.page ?? 1
  const limit = params?.limit ?? 20
  const query: Record<string, string | number> = { page, per_page: limit }
  const driver = String(params?.driver || '').trim()
  if (driver) query.driver = driver
  const orderCode = String(params?.orderCode || '').trim()
  if (orderCode) query.order_code = orderCode
  if (params?.source) query.source = params.source
  withRange(query, params?.startDate, params?.endDate)

  const data = (await adminPaymentCallbacksIndex(query)) as unknown as V11Data<{
    items: PaymentCallbackLog[]
    pagination: PaymentPage
  }>
  return toPage(data, page, limit)
}

export async function fetchPaymentCallback(id: number) {
  const data = (await adminPaymentCallbackShow(id)) as unknown as V11Data<PaymentCallbackLog>
  return data
}
