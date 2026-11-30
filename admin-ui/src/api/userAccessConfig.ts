/**
 * 访问风控日志配置（v11 `GET/PUT /admin/config/monitor` 中的六个 `user_access_*` 键，
 *  / #87-C；对应 v10 `System::configuseraccess`）。
 *
 * `monitor` scope 还含既有 `metric_retain_days`（监控页用）；本模块只读写访问风控六键，
 * 保存为局部更新，不碰指标保留天数。
 *
 * 页面 UI 仍用嵌套路径 `user_access.<key>`（与字段表一致）；本层折叠为扁平 PUT 体。
 * 跨字段：`anonymize > 0 && anonymize >= retain` → 后端 422（本层不做钳制）。
 */
import { http } from '@/adapters/http'
import type { MonitorConfig } from '@/api/generated/models/monitorConfig'
import type { MonitorConfigUpdate } from '@/api/generated/models/monitorConfigUpdate'

export type { MonitorConfig as V11MonitorConfig, MonitorConfigUpdate }

/** 本页管理的六个键（不含 metric_retain_days） */
export const USER_ACCESS_KEYS = [
  'user_access_log_enabled',
  'user_access_throttle_min',
  'retain_user_access_days',
  'user_access_anonymize_days',
  'user_access_fail_ip_window',
  'user_access_fail_ip_cap',
] as const

export type UserAccessKey = (typeof USER_ACCESS_KEYS)[number]

function bool01(v: unknown): string {
  return v === true || v === 1 || v === '1' ? '1' : '0'
}

function parseBool(v: unknown): boolean {
  return v === true || v === 1 || v === '1'
}

function parseIntOr(v: unknown, fallback: number): number {
  const n = Number(v)
  return Number.isFinite(n) ? Math.trunc(n) : fallback
}

/** 契约扁平 monitor → 页面 `user_access` 嵌套（radio '0'/'1'，数值字符串） */
export function v11MonitorUserAccessToUi(cfg: MonitorConfig): Record<string, unknown> {
  return {
    user_access_log_enabled: bool01(cfg.user_access_log_enabled),
    user_access_throttle_min: String(cfg.user_access_throttle_min ?? 10),
    retain_user_access_days: String(cfg.retain_user_access_days ?? 90),
    user_access_anonymize_days: String(cfg.user_access_anonymize_days ?? 30),
    user_access_fail_ip_window: String(cfg.user_access_fail_ip_window ?? 3600),
    user_access_fail_ip_cap: String(cfg.user_access_fail_ip_cap ?? 200),
  }
}

/** 页面 `user_access` 子树 → PUT /admin/config/monitor 局部体（只含六键） */
export function uiUserAccessToV11Update(ui: Record<string, unknown>): MonitorConfigUpdate {
  const body: MonitorConfigUpdate = {}
  const src = ui || {}

  if ('user_access_log_enabled' in src) {
    body.user_access_log_enabled = parseBool(src.user_access_log_enabled)
  }
  if ('user_access_throttle_min' in src) {
    body.user_access_throttle_min = parseIntOr(src.user_access_throttle_min, 10)
  }
  if ('retain_user_access_days' in src) {
    body.retain_user_access_days = parseIntOr(src.retain_user_access_days, 90)
  }
  if ('user_access_anonymize_days' in src) {
    body.user_access_anonymize_days = parseIntOr(src.user_access_anonymize_days, 30)
  }
  if ('user_access_fail_ip_window' in src) {
    body.user_access_fail_ip_window = parseIntOr(src.user_access_fail_ip_window, 3600)
  }
  if ('user_access_fail_ip_cap' in src) {
    body.user_access_fail_ip_cap = parseIntOr(src.user_access_fail_ip_cap, 200)
  }

  return body
}

export function fetchMonitorConfigRaw() {
  return http.get<MonitorConfig>('/admin/config/monitor')
}

export function fetchUserAccessConfigForUi() {
  return fetchMonitorConfigRaw().then((cfg) => ({
    title: 'api.config.userAccess',
    config: { user_access: v11MonitorUserAccessToUi(cfg) },
    meta: { v11_monitor_user_access: true },
  }))
}

export async function saveUserAccess(payload: Record<string, unknown>) {
  const body = uiUserAccessToV11Update(payload)
  await http.put<MonitorConfig>('/admin/config/monitor', body)
  return null
}
