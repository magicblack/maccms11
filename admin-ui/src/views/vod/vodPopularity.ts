/**
 *  续接审核 P1-2：影片人气字段（hits/hits_day/hits_week/hits_month/up/down）
 * 的表单 → 写入序列化。
 *
 * 规则：
 * - 空字符串 / `null` / 缺省键 → 不提交，保留库里现值（不覆盖编辑期间的并发累计）；
 * - 非空值必须先按**完整十进制格式**校验：`0` 或非 0 开头、只含 0-9 的整数。
 *   `1.0`、`00`、`0x10`、`1e3`、`-1`、`+1` 都不是合法输入，明确报错，不能用
 *   `Number()` 转成相同数值后静默当成「未修改」；
 * - 再用 `BigInt` 按列宽上限校验（`hits*` ≤ 4294967295、`up/down` ≤ 16777215）；
 * - 通过的合法值写成 JSON 整数（number），不再发字符串。
 */

export type VodPopularityField = {
  form: 'vod_hits' | 'vod_hits_day' | 'vod_hits_week' | 'vod_hits_month' | 'vod_up' | 'vod_down'
  write: 'hits' | 'hits_day' | 'hits_week' | 'hits_month' | 'up' | 'down'
  max: number
}

export const VOD_POPULARITY_FIELDS: readonly VodPopularityField[] = [
  { form: 'vod_hits', write: 'hits', max: 4294967295 },
  { form: 'vod_hits_day', write: 'hits_day', max: 4294967295 },
  { form: 'vod_hits_week', write: 'hits_week', max: 4294967295 },
  { form: 'vod_hits_month', write: 'hits_month', max: 4294967295 },
  { form: 'vod_up', write: 'up', max: 16777215 },
  { form: 'vod_down', write: 'down', max: 16777215 },
]

export type VodPopularityReason = 'format' | 'range'

export class VodPopularityInputError extends Error {
  readonly field: VodPopularityField
  readonly reason: VodPopularityReason

  constructor(field: VodPopularityField, reason: VodPopularityReason) {
    super(`invalid popularity ${field.write}: ${reason}`)
    this.name = 'VodPopularityInputError'
    this.field = field
    this.reason = reason
  }
}

const DECIMAL_UINT = /^(0|[1-9]\d*)$/

/** 合法输入返回 number；非法格式/越界抛 `VodPopularityInputError`。 */
export function parseVodPopularityInput(raw: unknown, field: VodPopularityField): number {
  const text = typeof raw === 'string' ? raw.trim() : String(raw).trim()
  if (!DECIMAL_UINT.test(text)) {
    throw new VodPopularityInputError(field, 'format')
  }
  const value = BigInt(text)
  if (value > BigInt(field.max)) {
    throw new VodPopularityInputError(field, 'range')
  }
  return Number(value)
}

/**
 * 从真实表单 payload 生成本次要提交的人气字段（只含显式改过的键）。
 * `original` 是详情读回时的原值（`v11VodToRow()` 写入的缓存）。
 */
export function vodPopularityPayload(
  payload: Record<string, unknown>,
  original?: Record<string, number>,
): Partial<Record<VodPopularityField['write'], number>> {
  const body: Partial<Record<VodPopularityField['write'], number>> = {}
  for (const field of VOD_POPULARITY_FIELDS) {
    if (!Object.prototype.hasOwnProperty.call(payload, field.form)) continue
    const raw = payload[field.form]
    if (raw === '' || raw == null) continue
    const numeric = parseVodPopularityInput(raw, field)
    // 只有「原值存在且是整数」时才按相等省略；原值缺失/非法时照常提交。
    const old = original?.[field.write]
    if (typeof old === 'number' && Number.isInteger(old) && numeric === old) continue
    body[field.write] = numeric
  }
  return body
}
