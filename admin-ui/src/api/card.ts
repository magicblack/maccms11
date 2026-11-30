/**
 * 充值卡 API（v11 `admin-trade` 标签，阶段 11 任务包 11C；阶段 19W 批量删/导出/筛选补齐）
 *
 * 契约端点（权限点 card.*）：
 * - GET    /admin/cards         卡密列表（sale_status / use_status / time / wd）
 * - GET    /admin/cards/export  导出 CSV（不含口令）
 * - POST   /admin/cards/batch   批量生成（可选 no_charset、format=csv 含明文口令）
 * - DELETE /admin/cards         按 ids 或全清（`confirm: DELETE_ALL_CARDS`）
 *
 * 明文口令只在批量生成（json 响应当次或 csv 附件）出现一次，列表/导出均不可再取。
 */
import { http } from '@/adapters/http'
import type { AdminCard } from '@/api/generated/models/adminCard'
import type { AdminCardsExportParams } from '@/api/generated/models/adminCardsExportParams'
import { AdminCardsExportSaleStatus } from '@/api/generated/models/adminCardsExportSaleStatus'
import { AdminCardsExportTime } from '@/api/generated/models/adminCardsExportTime'
import { AdminCardsExportUseStatus } from '@/api/generated/models/adminCardsExportUseStatus'
import type { AdminCardsIndexParams } from '@/api/generated/models/adminCardsIndexParams'
import { AdminCardsIndexSaleStatus } from '@/api/generated/models/adminCardsIndexSaleStatus'
import { AdminCardsIndexTime } from '@/api/generated/models/adminCardsIndexTime'
import { AdminCardsIndexUseStatus } from '@/api/generated/models/adminCardsIndexUseStatus'
import { AdminCardBatchCreateRequestFormat } from '@/api/generated/models/adminCardBatchCreateRequestFormat'
import { AdminCardBatchCreateRequestNoCharset } from '@/api/generated/models/adminCardBatchCreateRequestNoCharset'
import { AdminCardBatchCreateRequestPwdCharset } from '@/api/generated/models/adminCardBatchCreateRequestPwdCharset'
import { CardDeleteAllRequestConfirm } from '@/api/generated/models/cardDeleteAllRequestConfirm'
import type { V11Data } from '@/api/generated/helpers'
import {
  adminCardsBatchCreate,
  adminCardsDestroyBatch,
  adminCardsIndex,
} from '@/api/generated/endpoints/admin-trade'
import { tr } from '@/api/i18nLabels'

/** 列表信封 data 段（openapiMutator 运行时只返回 data，见 generated/helpers） */
type CardPage = {
  items: AdminCard[]
  pagination: { page: number; per_page: number; total: number }
}

export type CardRow = {
  card_id: number
  card_no: string
  card_money: number | string
  card_points: number | string
  card_add_time: number | string
  card_use_time: number | string
  user_id: number | string
  /** 使用者名字（昵称优先，）；未使用或会员已删为空串 */
  user_name: string
  sale_status: number
  use_status: number
}

/** 批量生成结果里的一条：password 为明文，仅本次可见 */
export type CardGeneratedRow = {
  no: string
  password: string
  money: string
  points: number
}

export type CardListResult = {
  list: CardRow[]
  total: number
  page: number
  limit: number
}

export type CardBatchGenerateResult = {
  items: CardGeneratedRow[]
  /** format=csv 时服务端返回附件，items 为空 */
  csvBlob?: Blob
}

export const CARD_TIME_OPTIONS = [
  { get label() { return tr('api.card.latest') }, value: 'latest' },
  { get label() { return tr('api.card.today') }, value: 'today' },
  { get label() { return tr('api.card.week') }, value: 'week' },
  { get label() { return tr('api.card.month') }, value: 'month' },
] as const

export const CARD_NO_CHARSET_OPTIONS = [
  { get label() { return tr('api.card.mixed') }, value: AdminCardBatchCreateRequestNoCharset.mixed },
  { get label() { return tr('api.card.letter') }, value: AdminCardBatchCreateRequestNoCharset.letter },
  { get label() { return tr('api.card.number') }, value: AdminCardBatchCreateRequestNoCharset.number },
] as const

export const CARD_BATCH_FORMAT_OPTIONS = [
  { get label() { return tr('api.card.json') }, value: AdminCardBatchCreateRequestFormat.json },
  { get label() { return tr('api.card.csv') }, value: AdminCardBatchCreateRequestFormat.csv },
] as const

export const CARD_BATCH_DELETE_MAX = 1000
export const CARD_ID_MAX = 4294967295
export const CARD_EXPORT_FILENAME = 'mac_cards.csv'

/** ISO 8601 → unix 秒（沿用 formatMacTime 的秒级口径，非法值返回 0） */
function isoToUnix(iso: string | null | undefined): number {
  if (!iso) return 0
  const d = new Date(iso)
  return Number.isNaN(d.getTime()) ? 0 : Math.floor(d.getTime() / 1000)
}

function rowToCard(item: AdminCard): CardRow {
  return {
    card_id: item.id,
    card_no: item.no,
    card_money: item.money,
    card_points: item.points,
    card_add_time: isoToUnix(item.created_at),
    card_use_time: isoToUnix(item.used_at ?? null),
    user_id: item.user_id,
    user_name: item.user_name ?? '',
    sale_status: Number(item.sale_status),
    use_status: Number(item.use_status),
  }
}

/** 列表筛选入参：页面控件给的都是字符串，空值/未选一律不下发 */
export type CardListQuery = {
  page?: number
  limit?: number
  sale_status?: string
  use_status?: string
  time?: string
  wd?: string
}

/**
 * 页面筛选控件 → 查询参数。枚举取值取自生成的 `AdminCardsIndexParams`，
 * 只有命中契约枚举的值才下发（避免旧选项值把 422 打回来）。
 */
export function toV11CardListQuery(params: CardListQuery): AdminCardsIndexParams {
  const query: AdminCardsIndexParams = {
    page: params.page ?? 1,
    per_page: params.limit ?? 20,
  }
  if (params.sale_status === '0' || params.sale_status === '1') {
    query.sale_status =
      params.sale_status === '1'
        ? AdminCardsIndexSaleStatus.NUMBER_1
        : AdminCardsIndexSaleStatus.NUMBER_0
  }
  if (params.use_status === '0' || params.use_status === '1') {
    query.use_status =
      params.use_status === '1'
        ? AdminCardsIndexUseStatus.NUMBER_1
        : AdminCardsIndexUseStatus.NUMBER_0
  }
  const time = params.time
  if (
    time === AdminCardsIndexTime.latest ||
    time === AdminCardsIndexTime.today ||
    time === AdminCardsIndexTime.week ||
    time === AdminCardsIndexTime.month
  ) {
    query.time = time
  }
  const wd = String(params.wd ?? '').trim()
  if (wd) query.wd = wd
  return query
}

function toCardExportParams(params: Omit<CardListQuery, 'page' | 'limit'>): AdminCardsExportParams {
  const out: AdminCardsExportParams = {}
  if (params.sale_status === '0' || params.sale_status === '1') {
    out.sale_status =
      params.sale_status === '1'
        ? AdminCardsExportSaleStatus.NUMBER_1
        : AdminCardsExportSaleStatus.NUMBER_0
  }
  if (params.use_status === '0' || params.use_status === '1') {
    out.use_status =
      params.use_status === '1'
        ? AdminCardsExportUseStatus.NUMBER_1
        : AdminCardsExportUseStatus.NUMBER_0
  }
  const time = params.time
  if (
    time === AdminCardsExportTime.latest ||
    time === AdminCardsExportTime.today ||
    time === AdminCardsExportTime.week ||
    time === AdminCardsExportTime.month
  ) {
    out.time = time
  }
  const wd = String(params.wd ?? '').trim()
  if (wd) out.wd = wd
  return out
}

/** 分页 total 一律取服务端返回值（不再本地过滤/凑数） */
export async function fetchCardList(params: CardListQuery = {}): Promise<CardListResult> {
  const page = params.page ?? 1
  const limit = params.limit ?? 20
  const data = (await adminCardsIndex(
    toV11CardListQuery({ ...params, page, limit }),
  )) as unknown as V11Data<CardPage>
  const pg = data.pagination
  return {
    list: (data.items || []).map(rowToCard),
    total: pg?.total ?? 0,
    page: pg?.page ?? page,
    limit: pg?.per_page ?? limit,
  }
}

/** 导出当前筛选条件下的卡密（CSV，不含口令） */
export async function exportCardsCsv(filters: Omit<CardListQuery, 'page' | 'limit'>): Promise<Blob> {
  return http.get<Blob>('/admin/cards/export', {
    params: toCardExportParams(filters) as Record<string, string | number>,
    asBlob: true,
  })
}

export function normalizeCardIds(ids: Array<number | string>): number[] {
  const out: number[] = []
  for (const raw of ids) {
    const n = Math.trunc(Number(raw))
    if (!Number.isFinite(n) || n <= 0 || n > CARD_ID_MAX) continue
    if (!out.includes(n)) out.push(n)
  }
  return out.slice(0, CARD_BATCH_DELETE_MAX)
}

export async function deleteCardsByIds(ids: Array<number | string>): Promise<{ deleted: number }> {
  const normalized = normalizeCardIds(ids)
  if (!normalized.length) return { deleted: 0 }
  const data = (await adminCardsDestroyBatch({ ids: normalized })) as unknown as V11Data<{
    deleted?: number
  }>
  return { deleted: Number(data?.deleted ?? 0) }
}

export async function deleteAllCards(): Promise<{ deleted: number }> {
  const data = (await adminCardsDestroyBatch({
    all: true,
    confirm: CardDeleteAllRequestConfirm.DELETE_ALL_CARDS,
  })) as unknown as V11Data<{ deleted?: number }>
  return { deleted: Number(data?.deleted ?? 0) }
}

/**
 * 批量生成。money 是十进制字符串；`format=csv` 时返回 csvBlob（含明文口令），
 * `format=json` 时 items 含一次性明文口令。
 */
export async function batchGenerateCards(payload: {
  count: number | string
  money: number | string
  points: number | string
  no_charset?: string
  pwd_charset?: string
  format?: string
}): Promise<CardBatchGenerateResult> {
  const format =
    payload.format === AdminCardBatchCreateRequestFormat.csv
      ? AdminCardBatchCreateRequestFormat.csv
      : AdminCardBatchCreateRequestFormat.json
  const noCharset =
    payload.no_charset === AdminCardBatchCreateRequestNoCharset.letter ||
    payload.no_charset === AdminCardBatchCreateRequestNoCharset.number
      ? payload.no_charset
      : AdminCardBatchCreateRequestNoCharset.mixed
  const pwdCharset =
    payload.pwd_charset === AdminCardBatchCreateRequestPwdCharset.letter ||
    payload.pwd_charset === AdminCardBatchCreateRequestPwdCharset.number
      ? payload.pwd_charset
      : AdminCardBatchCreateRequestPwdCharset.mixed

  const body = {
    count: Math.min(1000, Math.max(1, Math.floor(Number(payload.count) || 1))),
    money: String(payload.money),
    points: Math.max(0, Math.floor(Number(payload.points) || 0)),
    no_charset: noCharset,
    pwd_charset: pwdCharset,
    format,
  }

  if (format === AdminCardBatchCreateRequestFormat.csv) {
    const blob = await http.post<Blob>('/admin/cards/batch', body, { asBlob: true })
    return { items: [], csvBlob: blob }
  }

  const data = (await adminCardsBatchCreate(body)) as unknown as V11Data<{ items: CardGeneratedRow[] }>
  return { items: data.items || [] }
}
