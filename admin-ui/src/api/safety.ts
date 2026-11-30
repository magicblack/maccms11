/**
 * 安全巡检（v11 `admin-safety` 标签，阶段 18K-A）：安全体检 + 文件完整性。
 *
 * 三条实现时必须守住的口径（见 `docs/contracts/admin-safety.md`）：
 * 1. `value` 的类型随检查项而变（boolean / 字符串 / 字符串数组 / null），
 *    **secret 类（`id` 以 `secret_` 开头）固定是 `empty`/`placeholder`/`set`
 *    三态字符串**，永不出现明文——展示时按三态出文案，别直接把值往页面上贴；
 * 2. `POST .../checkup/fix` 只接受白名单 action（来自检查项自带的
 *    `fix_action`，另有批量 `enable_all_security`/`fix_all_recommended`，），
 *    其它一律 422 `safety_fix_action_unknown`；
 * 3. 文件完整性：`status=never_scanned` 与 `manifest_available=false` 是
 *    **两件事**，要分开表达；触发扫描可能 422 `integrity_manifest_missing`
 *    / `integrity_scan_already_running`。
 *
 * 本模块只放枚举、取值与数据获取，**不放展示文案**。
 */
import type { SafetyCheckupItem } from '@/api/generated/models/safetyCheckupItem'
import type { SafetyFixResult } from '@/api/generated/models/safetyFixResult'
import type { IntegrityScanResult } from '@/api/generated/models/integrityScanResult'
import type { V11Data } from '@/api/generated/helpers'
import {
  adminSafetyCheckup,
  adminSafetyCheckupFix,
  adminSafetyIntegrityScan,
  adminSafetyIntegrityShow,
} from '@/api/generated/endpoints/admin-safety'

export type { SafetyCheckupItem, SafetyFixResult, IntegrityScanResult }

/** 体检项级别：`ok` 正常 / `warn` 提醒 / `risk` 高风险 */
export const SAFETY_LEVELS = ['ok', 'warn', 'risk'] as const
export type SafetyLevel = (typeof SAFETY_LEVELS)[number]

/** 文件完整性任务状态 */
export const INTEGRITY_STATUSES = ['never_scanned', 'queued', 'running', 'done', 'failed'] as const
export type IntegrityStatus = (typeof INTEGRITY_STATUSES)[number]

/** 三态值的取值（secret 类检查项） */
export const SECRET_VALUE_STATES = ['empty', 'placeholder', 'set'] as const

export function isSecretItem(id: string): boolean {
  return id.startsWith('secret_')
}

/** 扫描中（按钮应转圈并禁用）——`queued`/`running` 都算 */
export function isIntegrityBusy(status: string | undefined | null): boolean {
  return status === 'queued' || status === 'running'
}

/** 三个差异列表合并成一张表（用 `kind` 区分），空数组也在内，由视图过滤 */
export function integrityDiffRows(result: IntegrityScanResult | null): {
  kind: 'modified' | 'missing' | 'extra'
  path: string
  expected: string | null
  actual: string | null
}[] {
  if (!result) return []
  const map: [('modified' | 'missing' | 'extra'), IntegrityScanResult['modified']][] = [
    ['modified', result.modified || []],
    ['missing', result.missing || []],
    ['extra', result.extra || []],
  ]
  return map.flatMap(([kind, rows]) =>
    rows.map((row) => ({
      kind,
      path: row.path,
      expected: (row.expected_sha256 as string | null) ?? null,
      actual: (row.actual_sha256 as string | null) ?? null,
    })),
  )
}

export async function fetchSafetyCheckup(): Promise<SafetyCheckupItem[]> {
  const data = (await adminSafetyCheckup()) as unknown as V11Data<{ items?: SafetyCheckupItem[] }>
  return Array.isArray(data?.items) ? data.items : []
}

/** 一键修复：`action` 必须来自检查项的 `fix_action`（白名单外 422） */
export async function fixSafetyIssue(action: string): Promise<SafetyFixResult> {
  return (await adminSafetyCheckupFix({ action })) as unknown as SafetyFixResult
}

export async function fetchIntegrityResult(): Promise<IntegrityScanResult> {
  return (await adminSafetyIntegrityShow()) as unknown as IntegrityScanResult
}

/**
 * 触发一次异步比对。返回后要**继续拉结果**看进度（`queued` → `running` →
 * `done`/`failed`），接口本身只登记任务。
 */
export async function startIntegrityScan(): Promise<IntegrityScanResult> {
  return (await adminSafetyIntegrityScan()) as unknown as IntegrityScanResult
}
