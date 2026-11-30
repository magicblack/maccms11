/**
 * ：安全体检「检查项」按 id（及取值态）走 vue-i18n，回退接口 suggestion。
 */
import type { SafetyCheckupItem } from '@/api/generated/models/safetyCheckupItem'

type TFn = (key: string, params?: Record<string, unknown>) => string
type TeFn = (key: string) => boolean

const HOST_IDS: Record<string, string> = {
  mysql_host_local: 'MySQL',
  valkey_host_local: 'Valkey',
  meili_host_local: 'Meilisearch',
  s3_host_local: 'S3',
}

function pick(te: TeFn, t: TFn, key: string, params?: Record<string, unknown>, fallback?: string): string {
  const full = `views.safety.checkup.${key}`
  if (te(full)) return t(full, params)
  return fallback ?? key
}

/** 把一条体检项渲染成当前界面语言的检查项文案。 */
export function formatCheckupSuggestion(item: SafetyCheckupItem, t: TFn, te: TeFn): string {
  const id = item.id
  const fallback = item.suggestion
  const v = item.value

  if (id === 'app_debug') {
    return pick(te, t, `app_debug.${item.level === 'ok' ? 'ok' : 'risk'}`, undefined, fallback)
  }

  if (id.startsWith('secret_') && typeof v === 'string' && (v === 'empty' || v === 'placeholder' || v === 'set')) {
    return pick(te, t, `${id}.${v}`, undefined, fallback)
  }

  if (id === 'security_csp_mode' && typeof v === 'string') {
    const mode = v === 'enforce' || v === 'report_only' ? v : 'off'
    return pick(te, t, `security_csp_mode.${mode}`, undefined, fallback)
  }

  if (id.startsWith('security_') && typeof v === 'boolean') {
    // 一键修复白名单开关有 on/off；其余布尔运维项只有整句文案。
    const stateKey = `${id}.${v ? 'on' : 'off'}`
    if (te(`views.safety.checkup.${stateKey}`)) {
      return t(`views.safety.checkup.${stateKey}`)
    }
  }

  if (id.startsWith('security_')) {
    return pick(te, t, id, undefined, fallback)
  }

  if (id in HOST_IDS) {
    const service = HOST_IDS[id]
    if (id === 's3_host_local' && (v === '' || v == null)) {
      return pick(te, t, 's3_no_endpoint', undefined, fallback)
    }
    const host = String(v ?? '')
    const local = host === '127.0.0.1' || host === 'localhost' || host === '::1'
    return pick(te, t, local ? 'host_local' : 'host_remote', { service, host }, fallback)
  }

  if (id === 'runtime_writable') {
    return pick(te, t, `runtime_writable.${v ? 'ok' : 'risk'}`, undefined, fallback)
  }

  if (id === 'public_upload_residue') {
    if (!Array.isArray(v)) return pick(te, t, 'public_upload_residue.no_dir', undefined, fallback)
    if (v.length === 0) return pick(te, t, 'public_upload_residue.clean', undefined, fallback)
    // 后端 suggestion 含真实总数；数组可能被截断到 20，优先用文案里的数字不可得时用 length
    const count = typeof fallback === 'string' ? (fallback.match(/(\d+)/)?.[1] ?? String(v.length)) : String(v.length)
    return pick(te, t, 'public_upload_residue.found', { count }, fallback)
  }

  if (id === 'site_url_local') {
    if (v === '' || v == null) return pick(te, t, 'site_url_local.empty', undefined, fallback)
    if (item.level === 'risk') return pick(te, t, 'site_url_local.local', undefined, fallback)
    return pick(te, t, 'site_url_local.ok', undefined, fallback)
  }

  if (id === 'site_url_scheme') {
    if (v == null) return pick(te, t, 'site_url_scheme.unparseable', undefined, fallback)
    if (item.level === 'ok') return pick(te, t, 'site_url_scheme.match', { scheme: String(v) }, fallback)
    return pick(te, t, 'site_url_scheme.mismatch', { site: String(v) }, fallback)
  }

  return fallback
}
