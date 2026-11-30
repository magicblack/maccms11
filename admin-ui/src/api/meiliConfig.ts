/**
 * Meilisearch 运维配置 + 索引运维（v11）
 * - 配置：`GET/PUT /admin/config/meili`
 * - 运维：`/admin/meili/status|reindex|clear|orphan-indexes|selfcheck|setup`（自检、初始化 ）
 */
import { http } from '@/adapters/http'
import type {
  MeiliClearResult,
  MeiliConfig,
  MeiliConfigUpdate,
  MeiliOrphanIndex,
  MeiliOrphanIndexDeleteResult,
  MeiliReindexResult,
  MeiliSelfcheck,
  MeiliSetupResult,
  MeiliStatus,
} from '@/api/generated/models'

export type { MeiliConfig as V11MeiliConfig, MeiliConfigUpdate, MeiliStatus, MeiliOrphanIndex, MeiliSelfcheck, MeiliSetupResult }

/** 后台密钥读取时的掩码（非空时回显，原样提交 = 不改）。 */
export const MEILI_KEY_MASK = '********'

/** ：地址按 v10 写法带协议（`https://m.example:7701`）；无协议视为 http，无端口取协议默认端口。 */
export function parseMeiliHostPort(input: unknown, fallbackPort = 7700): { scheme: 'http' | 'https'; host: string; port: number } {
  const raw = String(input || '').trim()
  if (!raw) return { scheme: 'http', host: '127.0.0.1', port: fallbackPort }
  try {
    if (raw.includes('://')) {
      const u = new URL(raw)
      const scheme = u.protocol === 'https:' ? 'https' : 'http'
      return { scheme, host: u.hostname, port: Number(u.port) || (scheme === 'https' ? 443 : 80) }
    }
  } catch {
    /* fall through */
  }
  const colon = raw.lastIndexOf(':')
  if (colon > 0) {
    const host = raw.slice(0, colon)
    const port = Number(raw.slice(colon + 1))
    if (host && port > 0) return { scheme: 'http', host, port }
  }
  return { scheme: 'http', host: raw, port: fallbackPort }
}

export function v11MeiliToUi(cfg: MeiliConfig): Record<string, unknown> {
  return {
    enabled: cfg.enabled ? '1' : '0',
    host: `${cfg.scheme ?? 'http'}://${cfg.host}:${cfg.port}`,
    ssl_verify: cfg.ssl_verify === false ? '0' : '1',
    sync_on_save: cfg.sync_on_save === false ? '0' : '1',
    timeout: String(cfg.timeout ?? 5),
    search_only_wd: cfg.search_only_wd ? '1' : '0',
    breaker_threshold: String(cfg.breaker_threshold ?? 3),
    breaker_cooldown: String(cfg.breaker_cooldown ?? 60),
    index_prefix: cfg.index_prefix ?? '',
    index_uid: cfg.index_uid ?? '',
    api_key: cfg.api_key ?? '',
  }
}

export function uiMeiliToV11Update(payload: Record<string, unknown>): MeiliConfigUpdate {
  const { scheme, host, port } = parseMeiliHostPort(payload.host, Number(payload.port || 7700))
  const body: MeiliConfigUpdate = {
    scheme,
    host,
    port,
    ssl_verify: payload.ssl_verify !== '0' && payload.ssl_verify !== false,
    sync_on_save: payload.sync_on_save !== '0' && payload.sync_on_save !== false,
    timeout: Number(payload.timeout ?? 5),
    breaker_threshold: Number(payload.breaker_threshold ?? 3),
    breaker_cooldown: Number(payload.breaker_cooldown ?? 60),
    search_only_wd: payload.search_only_wd === '1' || payload.search_only_wd === true,
    index_prefix: String(payload.index_prefix ?? ''),
    index_uid: String(payload.index_uid ?? ''),
  }
  // ：同 v10「留空保留原值」——空串与掩码都不提交。
  const apiKey = String(payload.api_key ?? '')
  if (apiKey !== '' && apiKey !== MEILI_KEY_MASK) {
    body.api_key = apiKey
  }
  if (payload.enabled !== undefined) {
    body.enabled = payload.enabled === '1' || payload.enabled === true || payload.enabled === 1
  }
  return body
}

export function fetchMeiliConfig() {
  return http.get<MeiliConfig>('/admin/config/meili')
}

export function fetchMeiliConfigForUi() {
  return fetchMeiliConfig().then((meili) => ({
    title: 'api.config.meili',
    config: { meilisearch: v11MeiliToUi(meili) },
    meta: { v11_meili: true },
  }))
}

export async function saveMeilisearch(payload: Record<string, unknown>) {
  const body = uiMeiliToV11Update(payload)
  await http.put<MeiliConfig>('/admin/config/meili', body)
  return null
}

/** @deprecated 使用 fetchMeiliStatus */
export function fetchMeilisearchStatus() {
  return fetchMeiliStatus()
}

export function fetchMeiliStatus() {
  return http.get<MeiliStatus>('/admin/meili/status')
}

export function reindexMeili(batchSize = 500) {
  return http.post<MeiliReindexResult>('/admin/meili/reindex', { batch_size: batchSize })
}

export function clearMeiliIndex() {
  return http.post<MeiliClearResult>('/admin/meili/clear')
}

/** ：一键自检（v10 `selfcheck`），`wd` 为空时后端按热搜首词、`测试` 回退。 */
export function fetchMeiliSelfcheck(wd = '') {
  return http.get<MeiliSelfcheck>('/admin/meili/selfcheck', wd ? { params: { wd } } : undefined)
}

/** ：初始化索引（v10 `setup`）：建索引 + 下发 settings，不清空不重灌。 */
export function setupMeili() {
  return http.post<MeiliSetupResult>('/admin/meili/setup')
}

export function fetchMeiliOrphanIndexes() {
  return http.get<{ items: MeiliOrphanIndex[] }>('/admin/meili/orphan-indexes')
}

export function deleteMeiliOrphanIndexes(uids: string[]) {
  return http.delete<MeiliOrphanIndexDeleteResult>('/admin/meili/orphan-indexes', { uids })
}
