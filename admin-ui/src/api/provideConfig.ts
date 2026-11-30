/**
 * v11 对外供应/接收入口配置 `GET/PUT /admin/config/provide`。
 * `ingest_inrule_<t>`/`ingest_uprule_<t>`/`ingest_status_<t>` 照 v10 放在「采集参数」页签，由 `collectConfig.ts` 读写。
 */
import { http } from '@/adapters/http'
import { V11_SECRET_MASK } from '@/api/collectConfig'

export type ProvideScopeUi = {
  enabled: boolean
  auth: boolean
  token: string
  ingest_token: string
  cache_minutes: number
  type_ids: string
  ingest_opt: number
}

export type ProvideConfigUi = {
  vod: ProvideScopeUi
  art: ProvideScopeUi
  manga: ProvideScopeUi
}

type RawProvide = Record<string, unknown>

const MODULES = ['vod', 'art', 'manga'] as const

function readScope(raw: RawProvide, mod: string): ProvideScopeUi {
  const p = (k: string) => raw[`${k}_${mod}`]
  const typeIds = p('type_ids')
  return {
    enabled: Boolean(p('enabled') ?? true),
    auth: Boolean(p('auth') ?? true),
    token: String(p('token') ?? ''),
    ingest_token: String(p('ingest_token') ?? ''),
    cache_minutes: Number(p('cache_minutes') ?? 5),
    type_ids: Array.isArray(typeIds) ? typeIds.join('\n') : String(typeIds || ''),
    ingest_opt: Number(p('ingest_opt') ?? 0),
  }
}

function scopeToPatch(ui: Partial<ProvideScopeUi>, mod: string, out: RawProvide) {
  if (ui.enabled !== undefined) out[`enabled_${mod}`] = Boolean(ui.enabled)
  if (ui.auth !== undefined) out[`auth_${mod}`] = Boolean(ui.auth)
  if (ui.token !== undefined && ui.token !== V11_SECRET_MASK) out[`token_${mod}`] = ui.token
  if (ui.ingest_token !== undefined && ui.ingest_token !== V11_SECRET_MASK) {
    out[`ingest_token_${mod}`] = ui.ingest_token
  }
  if (ui.cache_minutes !== undefined) out[`cache_minutes_${mod}`] = Number(ui.cache_minutes)
  if (ui.type_ids !== undefined) {
    out[`type_ids_${mod}`] = ui.type_ids
      .split(/\r?\n/)
      .map((s) => s.trim())
      .filter(Boolean)
  }
  if (ui.ingest_opt !== undefined) out[`ingest_opt_${mod}`] = Number(ui.ingest_opt)
}

export function v11ProvideToUi(raw: RawProvide): ProvideConfigUi {
  return {
    vod: readScope(raw, 'vod'),
    art: readScope(raw, 'art'),
    manga: readScope(raw, 'manga'),
  }
}

export function uiProvideToV11Update(ui: Partial<ProvideConfigUi>): RawProvide {
  const out: RawProvide = {}
  for (const mod of MODULES) {
    const slice = ui[mod]
    if (slice) scopeToPatch(slice, mod, out)
  }
  return out
}

export function fetchProvideConfig() {
  return http.get<RawProvide>('/admin/config/provide').then(v11ProvideToUi)
}

export function saveProvideConfig(ui: Partial<ProvideConfigUi>) {
  const body = uiProvideToV11Update(ui)
  if (!Object.keys(body).length) return fetchProvideConfig()
  return http.put<RawProvide>('/admin/config/provide', body).then(v11ProvideToUi)
}
