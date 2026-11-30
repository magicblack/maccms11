/**
 * AI 搜索配置（v11 `GET/PUT /admin/config/ai_search`， / #87-B）。
 *
 * 契约相对 v10 表单的差异（本模块负责对齐）：
 * - `module.*` 九个开关 → 扁平 `module: string[]`（不含 `plot`）
 * - `external_sources.*` → `ext_*` 扁平键
 * - `semantic_weight`（0–1）→ `semantic_weight_percent`（0–100）
 * - 五个 secret 键非空回显 `********`；提交占位串 = 未改，空串 = 清空
 *
 * 页面 UI 仍用 v10 嵌套路径（`ai_search.module.vod`、`ai_search.external_sources…`），
 * 读写时在本层展开/折叠，避免整页字段表重写。
 */
import { http } from '@/adapters/http'
import type { AiSearchConfig } from '@/api/generated/models/aiSearchConfig'
import type { AiSearchConfigUpdate } from '@/api/generated/models/aiSearchConfigUpdate'

export type { AiSearchConfig as V11AiSearchConfig, AiSearchConfigUpdate }

export const AI_SEARCH_SECRET_MASK = '********'

/** v11 允许的 module 取值（不含 v10 的 plot） */
export const AI_SEARCH_MODULES = ['vod', 'art', 'manga', 'topic', 'actor', 'role', 'website'] as const

const SECRET_KEYS = [
  'api_key',
  'google_books_api_key',
  'ext_tmdb_api_key',
  'ext_douban_api_key',
  'ext_imdb_api_key',
] as const

const BOOL_KEYS = [
  'enabled',
  'debug_log',
  'external_enabled',
  'semantic_enabled',
  'rate_limit_enabled',
  'require_login',
  'responses_enabled',
  'anilist_enabled',
  'google_books_enabled',
  'ext_enabled',
  'ext_use_live',
  'ext_use_cache',
  'ext_tmdb_enabled',
  'ext_douban_enabled',
  'ext_imdb_enabled',
] as const

const INT_KEYS = [
  'timeout',
  'max_terms',
  'min_query_len',
  'external_max_links',
  'semantic_weight_percent',
  'semantic_candidates',
  'rate_limit_window',
  'rate_limit_max',
  'max_question_chars',
  'anon_captcha_after',
  'daily_budget',
  'llm_call_cap',
  'circuit_fail_threshold',
  'circuit_hold_seconds',
  'catalog_per_source',
  'internal_result_limit',
  'ext_cache_ttl',
  'ext_merge_limit',
  'ext_sync_interval',
] as const

const STRING_KEYS = [
  'provider',
  'model',
  'response_language',
  'api_base',
  'embedding_model',
  'ext_tmdb_base_url',
  'ext_tmdb_image_base_url',
  'ext_tmdb_language',
  'ext_tmdb_region',
  'ext_douban_search_url',
  'ext_douban_recent_url',
  'ext_douban_referer',
  'ext_douban_user_agent',
  'ext_imdb_search_url',
  'ext_imdb_recent_seed_query',
  'ext_imdb_user_agent',
] as const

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

/** 语义权重：UI 仍标 0–1 时兼容小数；>1 则按百分比 */
function weightToPercent(raw: unknown): number {
  const n = Number(raw)
  if (!Number.isFinite(n)) return 45
  if (n > 0 && n <= 1) return Math.round(n * 100)
  return Math.max(0, Math.min(100, Math.trunc(n)))
}

function domainsToUi(list: unknown): string {
  if (Array.isArray(list)) return list.map(String).filter(Boolean).join(',')
  return String(list ?? '')
}

function domainsToV11(raw: unknown): string[] {
  return String(raw ?? '')
    .split(/[,|\n]+/)
    .map((s) => s.trim())
    .filter(Boolean)
}

/**
 * 契约扁平对象 → 页面用的 v10 嵌套 `ai_search` 形状（radio 用 '0'/'1'，数值用字符串）。
 */
export function v11AiSearchToUi(cfg: AiSearchConfig): Record<string, unknown> {
  const modules = new Set((cfg.module || []).map(String))
  const moduleUi: Record<string, string> = {}
  for (const m of AI_SEARCH_MODULES) {
    moduleUi[m] = modules.has(m) ? '1' : '0'
  }
  // plot 不迁移：表单若仍渲染该开关，固定关且保存时丢弃
  moduleUi.plot = '0'

  return {
    enabled: bool01(cfg.enabled),
    provider: cfg.provider ?? '',
    model: cfg.model ?? '',
    response_language: cfg.response_language ?? 'auto',
    api_base: cfg.api_base ?? '',
    api_key: cfg.api_key ?? '',
    timeout: String(cfg.timeout ?? 12),
    max_terms: String(cfg.max_terms ?? 4),
    min_query_len: String(cfg.min_query_len ?? 2),
    debug_log: bool01(cfg.debug_log),
    external_enabled: bool01(cfg.external_enabled),
    external_domains: domainsToUi(cfg.external_domains),
    external_max_links: String(cfg.external_max_links ?? 3),
    semantic_enabled: bool01(cfg.semantic_enabled),
    embedding_model: cfg.embedding_model ?? '',
    // 页面键仍叫 semantic_weight；展示百分比整数（与契约一致，tip 需同步）
    semantic_weight: String(cfg.semantic_weight_percent ?? 45),
    semantic_candidates: String(cfg.semantic_candidates ?? 40),
    rate_limit_enabled: bool01(cfg.rate_limit_enabled),
    rate_limit_window: String(cfg.rate_limit_window ?? 60),
    rate_limit_max: String(cfg.rate_limit_max ?? 20),
    max_question_chars: String(cfg.max_question_chars ?? 800),
    require_login: bool01(cfg.require_login),
    responses_enabled: bool01(cfg.responses_enabled),
    anon_captcha_after: String(cfg.anon_captcha_after ?? 10),
    daily_budget: String(cfg.daily_budget ?? 500),
    llm_call_cap: String(cfg.llm_call_cap ?? 3),
    circuit_fail_threshold: String(cfg.circuit_fail_threshold ?? 8),
    circuit_hold_seconds: String(cfg.circuit_hold_seconds ?? 1800),
    anilist_enabled: bool01(cfg.anilist_enabled),
    google_books_enabled: bool01(cfg.google_books_enabled),
    google_books_api_key: cfg.google_books_api_key ?? '',
    catalog_per_source: String(cfg.catalog_per_source ?? 3),
    internal_result_limit: String(cfg.internal_result_limit ?? 8),
    module: moduleUi,
    external_sources: {
      enabled: bool01(cfg.ext_enabled),
      use_live: bool01(cfg.ext_use_live),
      use_cache: bool01(cfg.ext_use_cache),
      cache_ttl: String(cfg.ext_cache_ttl ?? 21600),
      merge_limit: String(cfg.ext_merge_limit ?? 4),
      sync_interval: String(cfg.ext_sync_interval ?? 21600),
      sources: {
        tmdb: {
          enabled: bool01(cfg.ext_tmdb_enabled),
          api_key: cfg.ext_tmdb_api_key ?? '',
          base_url: cfg.ext_tmdb_base_url ?? '',
          image_base_url: cfg.ext_tmdb_image_base_url ?? '',
          language: cfg.ext_tmdb_language ?? '',
          region: cfg.ext_tmdb_region ?? '',
        },
        douban: {
          enabled: bool01(cfg.ext_douban_enabled),
          api_key: cfg.ext_douban_api_key ?? '',
          search_url: cfg.ext_douban_search_url ?? '',
          recent_url: cfg.ext_douban_recent_url ?? '',
          referer: cfg.ext_douban_referer ?? '',
          user_agent: cfg.ext_douban_user_agent ?? '',
        },
        imdb: {
          enabled: bool01(cfg.ext_imdb_enabled),
          api_key: cfg.ext_imdb_api_key ?? '',
          search_url: cfg.ext_imdb_search_url ?? '',
          recent_seed_query: cfg.ext_imdb_recent_seed_query ?? '',
          user_agent: cfg.ext_imdb_user_agent ?? '',
        },
      },
    },
  }
}

/**
 * 页面嵌套 payload（`fieldsToPayload` 产出的 `ai_search` 子树）→ PUT 体。
 * secret 仍为掩码时不进 patch；显式空串会清空。
 */
export function uiAiSearchToV11Update(ui: Record<string, unknown>): AiSearchConfigUpdate {
  const body: AiSearchConfigUpdate = {}
  const src = ui || {}

  for (const key of BOOL_KEYS) {
    if (key.startsWith('ext_')) continue // 从 external_sources 取
    if (key in src) (body as Record<string, unknown>)[key] = parseBool(src[key])
  }

  for (const key of INT_KEYS) {
    if (key === 'semantic_weight_percent') continue
    if (key.startsWith('ext_')) continue
    if (key in src) (body as Record<string, unknown>)[key] = parseIntOr(src[key], 0)
  }

  for (const key of STRING_KEYS) {
    if (key.startsWith('ext_')) continue
    if (key in src) (body as Record<string, unknown>)[key] = String(src[key] ?? '')
  }

  if ('semantic_weight' in src || 'semantic_weight_percent' in src) {
    body.semantic_weight_percent = weightToPercent(src.semantic_weight ?? src.semantic_weight_percent)
  }

  if ('external_domains' in src) {
    body.external_domains = domainsToV11(src.external_domains)
  }

  const mod = src.module
  if (mod && typeof mod === 'object') {
    const list: string[] = []
    for (const m of AI_SEARCH_MODULES) {
      if (parseBool((mod as Record<string, unknown>)[m])) list.push(m)
    }
    body.module = list
  }

  const ext = src.external_sources
  if (ext && typeof ext === 'object') {
    const e = ext as Record<string, unknown>
    if ('enabled' in e) body.ext_enabled = parseBool(e.enabled)
    if ('use_live' in e) body.ext_use_live = parseBool(e.use_live)
    if ('use_cache' in e) body.ext_use_cache = parseBool(e.use_cache)
    if ('cache_ttl' in e) body.ext_cache_ttl = parseIntOr(e.cache_ttl, 21600)
    if ('merge_limit' in e) body.ext_merge_limit = parseIntOr(e.merge_limit, 4)
    if ('sync_interval' in e) body.ext_sync_interval = parseIntOr(e.sync_interval, 21600)

    const sources = (e.sources || {}) as Record<string, Record<string, unknown>>
    const tmdb = sources.tmdb || {}
    if ('enabled' in tmdb) body.ext_tmdb_enabled = parseBool(tmdb.enabled)
    if ('base_url' in tmdb) body.ext_tmdb_base_url = String(tmdb.base_url ?? '')
    if ('image_base_url' in tmdb) body.ext_tmdb_image_base_url = String(tmdb.image_base_url ?? '')
    if ('language' in tmdb) body.ext_tmdb_language = String(tmdb.language ?? '')
    if ('region' in tmdb) body.ext_tmdb_region = String(tmdb.region ?? '')
    if ('api_key' in tmdb) assignSecret(body, 'ext_tmdb_api_key', tmdb.api_key)

    const douban = sources.douban || {}
    if ('enabled' in douban) body.ext_douban_enabled = parseBool(douban.enabled)
    if ('search_url' in douban) body.ext_douban_search_url = String(douban.search_url ?? '')
    if ('recent_url' in douban) body.ext_douban_recent_url = String(douban.recent_url ?? '')
    if ('referer' in douban) body.ext_douban_referer = String(douban.referer ?? '')
    if ('user_agent' in douban) body.ext_douban_user_agent = String(douban.user_agent ?? '')
    if ('api_key' in douban) assignSecret(body, 'ext_douban_api_key', douban.api_key)

    const imdb = sources.imdb || {}
    if ('enabled' in imdb) body.ext_imdb_enabled = parseBool(imdb.enabled)
    if ('search_url' in imdb) body.ext_imdb_search_url = String(imdb.search_url ?? '')
    if ('recent_seed_query' in imdb) body.ext_imdb_recent_seed_query = String(imdb.recent_seed_query ?? '')
    if ('user_agent' in imdb) body.ext_imdb_user_agent = String(imdb.user_agent ?? '')
    if ('api_key' in imdb) assignSecret(body, 'ext_imdb_api_key', imdb.api_key)
  }

  assignSecret(body, 'api_key', src.api_key)
  assignSecret(body, 'google_books_api_key', src.google_books_api_key)

  return body
}

function assignSecret(body: AiSearchConfigUpdate, key: (typeof SECRET_KEYS)[number], raw: unknown) {
  if (raw === undefined) return
  const s = String(raw)
  if (s === AI_SEARCH_SECRET_MASK) return
  ;(body as Record<string, unknown>)[key] = s
}

export function fetchAiSearchConfig() {
  return http.get<AiSearchConfig>('/admin/config/ai_search')
}

export function fetchAiSearchConfigForUi() {
  return fetchAiSearchConfig().then((cfg) => ({
    title: 'api.config.aiSearch',
    config: { ai_search: v11AiSearchToUi(cfg) },
    meta: { v11_ai_search: true },
  }))
}

export async function saveAiSearch(payload: Record<string, unknown>) {
  const body = uiAiSearchToV11Update(payload)
  await http.put<AiSearchConfig>('/admin/config/ai_search', body)
  return null
}
