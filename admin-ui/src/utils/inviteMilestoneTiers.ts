/**
 * `config.invite.milestone_tiers` 的编解码与表格视图模型。
 *
 * 后端契约（`ConfigService::assertInviteMilestoneTiersValid()`）：JSON 数组，
 * 每项**恰好**是 `count` / `group_id` / `duration` / `points` 四个键、顺序固定，
 * `count` 为正整数且互不相同，`duration` 取 day|week|month|year。序列化时按该
 * 顺序写字面对象——键序不对后端直接 422。
 *
 * 表格里"留空的档位"不生效（对齐 v10：保存时跳过 count 为空的行），所以行本身
 * 可以多留；视图默认铺够 `TIER_ROWS_MIN` 行，与 v10 后台的 padding 一致。
 */

export type TierDuration = 'day' | 'week' | 'month' | 'year'

export type InviteMilestoneTier = {
  count: number
  group_id: number
  duration: TierDuration
  points: number
}

/** 表格行：数字列保持字符串原值，避免"清空输入框"被 Number('') 变成 0 */
export type TierRow = {
  count: string
  group_id: number
  duration: TierDuration
  points: string
}

export const TIER_DURATIONS: TierDuration[] = ['day', 'week', 'month', 'year']

/**
 * 档位表固定行数（v10 口径：后台就这么几行，不提供增删）。
 * 存量配置若多于此数（只能由 API 直接写出来），照常逐行显示、不截断，避免静默丢档。
 */
export const TIER_ROWS_FIXED = 3
export const TIER_COUNT_MAX = 999999

export function createEmptyTierRow(): TierRow {
  return { count: '', group_id: 0, duration: 'month', points: '' }
}

function isDuration(value: unknown): value is TierDuration {
  return TIER_DURATIONS.includes(value as TierDuration)
}

function toInt(value: unknown): number | null {
  const n = Number(value)
  return Number.isInteger(n) ? n : null
}

/** 宽容解析：字段形状对不上就整项丢弃，不抛异常（配置被手改坏时不至于白屏） */
export function parseTiers(raw: unknown): InviteMilestoneTier[] {
  let data: unknown = raw
  if (typeof raw === 'string') {
    const text = raw.trim()
    if (!text) return []
    try {
      data = JSON.parse(text) as unknown
    } catch {
      return []
    }
  }
  if (!Array.isArray(data)) return []

  const out: InviteMilestoneTier[] = []
  const seen = new Set<number>()
  for (const item of data) {
    if (!item || typeof item !== 'object') continue
    const row = item as Record<string, unknown>
    const count = toInt(row.count)
    if (count === null || count <= 0 || count > TIER_COUNT_MAX || seen.has(count)) continue
    const groupId = toInt(row.group_id)
    const points = toInt(row.points)
    seen.add(count)
    out.push({
      count,
      group_id: groupId !== null && groupId > 0 ? groupId : 0,
      duration: isDuration(row.duration) ? row.duration : 'month',
      points: points !== null && points > 0 ? points : 0,
    })
  }
  return out.sort((a, b) => a.count - b.count)
}

/** 表格行：固定铺够 `TIER_ROWS_FIXED` 行；存档里多出来的档位一并显示 */
export function rowsFromTiers(tiers: InviteMilestoneTier[]): TierRow[] {
  const rows: TierRow[] = tiers.map((t) => ({
    count: String(t.count),
    group_id: t.group_id,
    duration: t.duration,
    points: t.points ? String(t.points) : '',
  }))
  while (rows.length < TIER_ROWS_FIXED) rows.push(createEmptyTierRow())
  return rows
}

/** 空行（邀请人数留空）不产出档位；结果按 count 升序，与后端写回顺序一致 */
export function tiersFromRows(rows: TierRow[]): InviteMilestoneTier[] {
  const out: InviteMilestoneTier[] = []
  for (const row of rows) {
    const count = toInt(row.count)
    if (count === null || count <= 0) continue
    const points = toInt(row.points)
    out.push({
      count,
      group_id: toInt(row.group_id) ?? 0,
      duration: isDuration(row.duration) ? row.duration : 'month',
      points: points !== null && points > 0 ? points : 0,
    })
  }
  return out.sort((a, b) => a.count - b.count)
}

export function tiersToJson(rows: TierRow[]): string {
  return JSON.stringify(tiersFromRows(rows))
}

/** 重复的邀请人数（正整数才参与判重；空行不算） */
export function duplicateTierCounts(rows: TierRow[]): string[] {
  const seen = new Set<number>()
  const dup = new Set<string>()
  for (const row of rows) {
    const count = toInt(row.count)
    if (count === null || count <= 0) continue
    if (seen.has(count)) dup.add(String(count))
    seen.add(count)
  }
  return [...dup]
}

/**
 * 直接扫 JSON 串查重。**查重不能用 `parseTiers()`**——它按 count 去重（渲染侧的
 * 防御，正常数据不会重复），拿它查重永远查不出重复。
 */
export function duplicateCountsInJson(raw: unknown): string[] {
  let data: unknown = raw
  if (typeof raw === 'string') {
    try {
      data = JSON.parse(raw.trim() || '[]') as unknown
    } catch {
      return []
    }
  }
  if (!Array.isArray(data)) return []

  const seen = new Set<number>()
  const dup = new Set<string>()
  for (const item of data) {
    if (!item || typeof item !== 'object') continue
    const count = toInt((item as Record<string, unknown>).count)
    if (count === null || count <= 0) continue
    if (seen.has(count)) dup.add(String(count))
    seen.add(count)
  }
  return [...dup]
}

/** 只保留数字：输入框即时过滤，避免出现负号/小数/前导空白再靠后端 422 兜底 */
export function digitsOnly(value: string, max: number): string {
  return value.replace(/\D+/g, '').slice(0, max)
}
