/**
 * v11 搜索配置 `GET/PUT /admin/config/search`
 */
import { http } from '@/adapters/http'


/* v11 OpenAPI ↔ UI */
export type V11SearchConfig = {
  enabled: boolean
  query_log: boolean
  cache_minutes: number
  suggest_limit: number
  rate_max: number
  rate_window: number
  verify: boolean
  suggest_min_chars: number
  suggest_cache_sec: number
  suggest_rate_ip: number
  suggest_rate_window_sec: number
  api_rate_max: number
  api_rate_window_sec: number
  api_dedupe_sec: number
  suggest_order: 'popular' | 'id'
  query_log_dedupe_sec: number
  hot_cache_sec: number
  vod_search_optimise: Array<'frontend' | 'collect'>
  api_global_rate_max: number
  api_global_rate_window_sec: number
}

export type SearchConfigUi = {
  enabled: boolean
  query_log: boolean
  cache_minutes: number
  suggest_limit: number
  rate_max: number
  rate_window: number
  verify: boolean
  suggest_min_chars: number
  suggest_cache_sec: number
  suggest_rate_ip: number
  suggest_rate_window_sec: number
  api_rate_max: number
  api_rate_window_sec: number
  api_dedupe_sec: number
  suggest_order: 'popular' | 'id'
  query_log_dedupe_sec: number
  hot_cache_sec: number
  vod_search_optimise: Array<'frontend' | 'collect'>
  api_global_rate_max: number
  api_global_rate_window_sec: number
}

export function v11SearchToUi(cfg: V11SearchConfig): SearchConfigUi {
  return {
    enabled: Boolean(cfg.enabled),
    query_log: Boolean(cfg.query_log),
    cache_minutes: Number(cfg.cache_minutes ?? 5),
    suggest_limit: Number(cfg.suggest_limit ?? 10),
    rate_max: Number(cfg.rate_max ?? 30),
    rate_window: Number(cfg.rate_window ?? 60),
    verify: Boolean(cfg.verify),
    suggest_min_chars: Number(cfg.suggest_min_chars ?? 2),
    suggest_cache_sec: Number(cfg.suggest_cache_sec ?? 180),
    suggest_rate_ip: Number(cfg.suggest_rate_ip ?? 90),
    suggest_rate_window_sec: Number(cfg.suggest_rate_window_sec ?? 60),
    api_rate_max: Number(cfg.api_rate_max ?? 120),
    api_rate_window_sec: Number(cfg.api_rate_window_sec ?? 60),
    api_dedupe_sec: Number(cfg.api_dedupe_sec ?? 1),
    suggest_order: cfg.suggest_order === 'id' ? 'id' : 'popular',
    query_log_dedupe_sec: Number(cfg.query_log_dedupe_sec ?? 120),
    hot_cache_sec: Number(cfg.hot_cache_sec ?? 600),
    vod_search_optimise: Array.isArray(cfg.vod_search_optimise) ? [...cfg.vod_search_optimise] : ['frontend', 'collect'],
    api_global_rate_max: Number(cfg.api_global_rate_max ?? 3000),
    api_global_rate_window_sec: Number(cfg.api_global_rate_window_sec ?? 60),
  }
}

export function uiSearchToV11Update(ui: Partial<SearchConfigUi>): Record<string, unknown> {
  const body: Record<string, unknown> = {}
  if (ui.enabled !== undefined) body.enabled = Boolean(ui.enabled)
  if (ui.query_log !== undefined) body.query_log = Boolean(ui.query_log)
  if (ui.cache_minutes !== undefined) body.cache_minutes = Number(ui.cache_minutes)
  if (ui.suggest_limit !== undefined) body.suggest_limit = Number(ui.suggest_limit)
  if (ui.rate_max !== undefined) body.rate_max = Number(ui.rate_max)
  if (ui.rate_window !== undefined) body.rate_window = Number(ui.rate_window)
  if (ui.verify !== undefined) body.verify = Boolean(ui.verify)
  for (const key of ['suggest_min_chars', 'suggest_cache_sec', 'suggest_rate_ip', 'suggest_rate_window_sec', 'api_rate_max', 'api_rate_window_sec', 'api_dedupe_sec', 'query_log_dedupe_sec', 'hot_cache_sec', 'api_global_rate_max', 'api_global_rate_window_sec'] as const) {
    if (ui[key] !== undefined) body[key] = Number(ui[key])
  }
  if (ui.suggest_order !== undefined) body.suggest_order = ui.suggest_order
  if (ui.vod_search_optimise !== undefined) body.vod_search_optimise = [...ui.vod_search_optimise]
  return body
}

export function fetchSearchConfig() {
  return http.get<V11SearchConfig>('/admin/config/search').then(v11SearchToUi)
}

export function saveSearchConfig(ui: Partial<SearchConfigUi>) {
  const body = uiSearchToV11Update(ui)
  if (!Object.keys(body).length) return Promise.resolve(v11SearchToUi({} as V11SearchConfig))
  return http.put<V11SearchConfig>('/admin/config/search', body).then(v11SearchToUi)
}
