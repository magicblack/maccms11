/**
 * 秒杀活动（v11 `admin-seckill` 标签，阶段 11 任务包 11D）。
 *
 * 契约：`target_type` 目前只有 `vip_group`（`target_id` = `user_group.id`，
 * 购买后按 `target_long` 顺延会员组有效期）。 起校验口径照 v10：
 * `start_at`/`end_at` 可留空（不限）、`target_id>=3`、积分 ≥1、每人限购恒为 1，
 * 不比较现价与原价；`PATCH /admin/seckills/status` 批量上架/下架。
 *
 * 阶段 18R 起列表支持筛选（未知参数 422 严格校验）：
 * - `status`：0=停用 1=启用；`wd`（≤100 字符）：`name` 包含匹配，
 *   `%`/`_`/`\` 按字面量处理。枚举取值以生成的 `AdminSeckillsIndexParams` 为准。
 */
import type { Seckill } from '@/api/generated/models/seckill'
import { toPickerDateTimeValue } from '@/utils/dateUtil'
import type { SeckillWriteRequest } from '@/api/generated/models/seckillWriteRequest'
import type { AdminSeckillsIndexParams } from '@/api/generated/models/adminSeckillsIndexParams'
import { AdminSeckillsIndexStatus } from '@/api/generated/models/adminSeckillsIndexStatus'
import type { V11Data } from '@/api/generated/helpers'
import {
  adminSeckillsDestroy,
  adminSeckillsDestroyBatch,
  adminSeckillsIndex,
  adminSeckillsSetStatus,
  adminSeckillsStore,
  adminSeckillsUpdate,
} from '@/api/generated/endpoints/admin-seckill'
import { tr } from '@/api/i18nLabels'

export type { Seckill }

/** 时长档位：与会员组「购买后延长多久」同一套口径 */
export const SECKILL_LONG_OPTIONS = [
  { get label() { return tr('api.seckill.day') }, value: 'day' },
  { get label() { return tr('api.seckill.week') }, value: 'week' },
  { get label() { return tr('api.seckill.month') }, value: 'month' },
  { get label() { return tr('api.seckill.year') }, value: 'year' },
]

export const SECKILL_STATUS_OPTIONS = [
  { get label() { return tr('api.common.status.stopped') }, value: '0' },
  { get label() { return tr('api.common.status.enabled') }, value: '1' },
]

export function seckillLongLabel(value: string | undefined): string {
  return SECKILL_LONG_OPTIONS.find((o) => o.value === value)?.label || String(value ?? '—')
}

export type SeckillForm = {
  name: string
  target_id: string
  target_long: string
  origin_points: string
  price_points: string
  total: string
  start_at: string
  end_at: string
  status: string
}

export function seckillToForm(row: Partial<Seckill>): SeckillForm {
  return {
    name: String(row.name ?? ''),
    target_id: row.target_id ? String(row.target_id) : '',
    target_long: String(row.target_long ?? 'month'),
    origin_points: String(row.origin_points ?? ''),
    price_points: String(row.price_points ?? ''),
    total: String(row.total ?? ''),
    start_at: toPickerDateTimeValue(row.start_at),
    end_at: toPickerDateTimeValue(row.end_at),
    status: Number(row.status ?? 1) === 1 ? '1' : '0',
  }
}

/** 表单 → 写入请求（数值/布尔转换放这里；起止留空 = 不限，传 null） */
export function seckillFormToWrite(form: SeckillForm): SeckillWriteRequest {
  return {
    name: form.name.trim(),
    target_type: 'vip_group',
    target_id: Number(form.target_id),
    target_long: form.target_long,
    origin_points: Number(form.origin_points || 0),
    price_points: Number(form.price_points || 0),
    total: Number(form.total || 1),
    per_user: 1,
    start_at: form.start_at || null,
    end_at: form.end_at || null,
    status: Number(form.status) as SeckillWriteRequest['status'],
  }
}

export async function fetchSeckillList(params?: {
  page?: number
  limit?: number
  status?: string
  wd?: string
}) {
  const page = params?.page ?? 1
  const limit = params?.limit ?? 20
  const query: AdminSeckillsIndexParams = { page, per_page: limit }
  if (params?.status === '0' || params?.status === '1') {
    query.status =
      params.status === '1' ? AdminSeckillsIndexStatus.NUMBER_1 : AdminSeckillsIndexStatus.NUMBER_0
  }
  const wd = String(params?.wd ?? '').trim()
  if (wd) query.wd = wd
  const data = (await adminSeckillsIndex(query)) as unknown as V11Data<{
    items: Seckill[]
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

export async function createSeckill(form: SeckillForm) {
  await adminSeckillsStore(seckillFormToWrite(form))
}

export async function updateSeckill(id: number, form: SeckillForm) {
  await adminSeckillsUpdate(id, seckillFormToWrite(form))
}

export async function deleteSeckill(id: number) {
  await adminSeckillsDestroy(id)
}

/** 批量上架/下架（v10 `Seckill::field()`），只改状态，返回实际变化的行数 */
export async function setSeckillStatus(ids: number[], status: 0 | 1): Promise<number> {
  const data = (await adminSeckillsSetStatus({ ids, status })) as unknown as V11Data<{ changed: number }>
  return Number(data.changed ?? 0)
}

export const SECKILL_BATCH_DELETE_MAX = 1000

export async function deleteSeckills(ids: Array<number | string>): Promise<{ deleted: number }> {
  const out: number[] = []
  for (const raw of ids) {
    const n = Math.trunc(Number(raw))
    if (!Number.isFinite(n) || n <= 0) continue
    if (!out.includes(n)) out.push(n)
  }
  const normalized = out.slice(0, SECKILL_BATCH_DELETE_MAX)
  if (!normalized.length) return { deleted: 0 }
  const data = (await adminSeckillsDestroyBatch({ ids: normalized })) as unknown as V11Data<{
    deleted?: number
  }>
  return { deleted: Number(data?.deleted ?? 0) }
}
