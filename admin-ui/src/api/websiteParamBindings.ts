/**
 * 网站参数页（config_1/2/3/4）里 v10 表单键 ↔ v11 `GET/PUT /admin/config/{scope}` 的接线。
 * 只映射后端已有 scope；无 scope 的字段仍由 `withWiredGuard` 禁用。
 */
import { set } from 'lodash-es'
import { fetchAdminConfigScope, linesToList, listToLines, saveAdminConfigScope } from '@/api/adminScopedConfig'
import { OPTION_CONFIG_FIELD_MAP } from '@/api/options'
import type { SearchConfig } from '@/api/generated/models/searchConfig'
import type { SecurityConfig } from '@/api/generated/models/securityConfig'

export type WebsiteParamScopeBaselines = {
  search: Record<string, string>
  content_list: Record<string, string>
  security: Record<string, string>
  /** ：`site` / `legacy` 中由 {@link SCOPE_FIELDS} 回显的键 */
  site: Record<string, string>
  legacy: Record<string, string>
  /** template scope 中本页负责的键 */
  template: Record<string, string>
  socialWords: string
  /** legacy.search_hot 归一化为逗号串（与 UI `app.search_hot` 同形） */
  searchHot: string
}

function boolToUi(v: boolean): string {
  return v ? '1' : '0'
}

function uiBool(v: unknown): boolean {
  return String(v) === '1' || v === true
}

function toStrRow(data: object): Record<string, string> {
  const row: Record<string, string> = {}
  for (const [k, val] of Object.entries(data)) {
    if (typeof val === 'boolean') row[k] = boolToUi(val)
    else if (Array.isArray(val)) row[k] = val.join(',')
    else row[k] = val === null || val === undefined ? '' : String(val)
  }
  return row
}

function patchFromUiRow(
  current: Record<string, string> | undefined,
  loaded: Record<string, string>,
  boolKeys: string[],
  intKeys: string[] = [],
): Record<string, unknown> {
  const patch: Record<string, unknown> = {}
  if (!current) return patch
  for (const [k, v] of Object.entries(current)) {
    if (String(v ?? '') === (loaded[k] ?? '')) continue
    if (boolKeys.includes(k)) patch[k] = uiBool(v)
    else if (intKeys.includes(k)) patch[k] = Number(v)
    else patch[k] = String(v ?? '')
  }
  return patch
}

/** 后台操作审计（`security` scope，）；密钥读取为掩码，未改动时不提交 */
const AUDIT_BOOL_KEYS = ['admin_audit_enabled', 'admin_audit_get', 'admin_audit_encrypt']
const AUDIT_KEYS = [...AUDIT_BOOL_KEYS, 'admin_audit_crypto_secret', 'admin_audit_extra_redact']

function pickAuditKeys(security: SecurityConfig): Record<string, unknown> {
  return {
    admin_audit_enabled: security.admin_audit_enabled,
    admin_audit_get: security.admin_audit_get,
    admin_audit_encrypt: security.admin_audit_encrypt,
    admin_audit_crypto_secret: security.admin_audit_crypto_secret,
    admin_audit_extra_redact: security.admin_audit_extra_redact,
  }
}

type BoundScope = 'site' | 'search' | 'content_list' | 'security' | 'legacy'
type ScopeFieldKind = 'bool' | 'int' | 'text' | 'secret' | 'list'
type ScopeField = {
  /** 界面 `app.<ui>` */
  ui: string
  /** v11 scope 内的键 */
  key: string
  kind: ScopeFieldKind
  tab: 'config_2' | 'config_3'
  /** list：v10 选项值带的前缀（`vod_en` ↔ `en`） */
  prefix?: string
}

/**
 * ：网站参数页其余 v10 表单键 → v11 scope 键，落点同迁移（`SiteConfigStep::KEY_MAP`、`LegacyConfigStep`）。
 * 界面值：bool 为 `'1'/'0'`，list 为带前缀的数组，其余为字符串；secret 读回是掩码，未改不提交。
 */
const SCOPE_FIELDS: Record<BoundScope, ScopeField[]> = {
  site: [
    { ui: 'copyright_status', key: 'copyright_status', kind: 'int', tab: 'config_2' },
    { ui: 'copyright_notice', key: 'copyright_notice', kind: 'text', tab: 'config_2' },
  ],
  content_list: [{ ui: 'popedom_filter', key: 'popedom_filter', kind: 'bool', tab: 'config_2' }],
  search: [
    { ui: 'search_len', key: 'search_len', kind: 'int', tab: 'config_2' },
    { ui: 'search_timespan', key: 'timespan', kind: 'int', tab: 'config_2' },
    { ui: 'search_vod_rule', key: 'match_vod', kind: 'list', tab: 'config_2', prefix: 'vod_' },
    { ui: 'search_art_rule', key: 'match_art', kind: 'list', tab: 'config_2', prefix: 'art_' },
    { ui: 'vod_search_optimise', key: 'vod_search_optimise', kind: 'list', tab: 'config_2' },
    { ui: 'vod_search_optimise_cache_minutes', key: 'cache_minutes', kind: 'int', tab: 'config_2' },
  ],
  security: [
    { ui: 'anti_scrape_api_enabled', key: 'anti_scrape_api_enabled', kind: 'bool', tab: 'config_2' },
    { ui: 'anti_scrape_api_window_sec', key: 'anti_scrape_api_window_sec', kind: 'int', tab: 'config_2' },
    { ui: 'anti_scrape_api_max', key: 'anti_scrape_api_max', kind: 'int', tab: 'config_2' },
    { ui: 'anti_scrape_api_search_window_sec', key: 'anti_scrape_api_search_window_sec', kind: 'int', tab: 'config_2' },
    { ui: 'anti_scrape_api_search_max', key: 'anti_scrape_api_search_max', kind: 'int', tab: 'config_2' },
    { ui: 'anti_scrape_api_exempt', key: 'anti_scrape_api_exempt', kind: 'text', tab: 'config_2' },
    { ui: 'anti_scrape_index_enabled', key: 'anti_scrape_index_enabled', kind: 'bool', tab: 'config_2' },
    { ui: 'anti_scrape_index_window_sec', key: 'anti_scrape_index_window_sec', kind: 'int', tab: 'config_2' },
    { ui: 'anti_scrape_index_max', key: 'anti_scrape_index_max', kind: 'int', tab: 'config_2' },
  ],
  legacy: [
    { ui: 'browser_junmp', key: 'browser_jump', kind: 'bool', tab: 'config_2' },
    { ui: 'api_jwt_enabled', key: 'jwt_enabled', kind: 'bool', tab: 'config_2' },
    { ui: 'api_jwt_secret', key: 'jwt_secret', kind: 'secret', tab: 'config_2' },
    { ui: 'api_jwt_ttl', key: 'jwt_ttl', kind: 'int', tab: 'config_2' },
    { ui: 'api_jwt_iss', key: 'jwt_iss', kind: 'text', tab: 'config_2' },
    { ui: 'player_sort', key: 'player_sort', kind: 'bool', tab: 'config_3' },
    { ui: 'encrypt', key: 'encrypt', kind: 'text', tab: 'config_3' },
    { ui: 'extra_var', key: 'extra_var', kind: 'text', tab: 'config_3' },
  ],
}

function fieldListFromUi(field: ScopeField, value: unknown): string[] {
  const list = Array.isArray(value) ? value.map(String) : String(value ?? '').split(',').filter(Boolean)
  const prefix = field.prefix ?? ''
  return list.map((v) => (prefix && v.startsWith(prefix) ? v.slice(prefix.length) : v))
}

function fieldToUi(field: ScopeField, value: unknown): unknown {
  if (field.kind === 'bool') return boolToUi(Boolean(value))
  if (field.kind === 'list') return (Array.isArray(value) ? value : []).map((v) => `${field.prefix ?? ''}${v}`)
  return value === null || value === undefined ? '' : String(value)
}

/** 与 `toStrRow()` 的基线同形，用于判断有无改动 */
function fieldUiToBaselineForm(field: ScopeField, value: unknown): string {
  if (field.kind === 'bool') return boolToUi(uiBool(value))
  if (field.kind === 'list') return fieldListFromUi(field, value).join(',')
  return String(value ?? '')
}

function fieldFromUi(field: ScopeField, value: unknown): unknown {
  if (field.kind === 'bool') return uiBool(value)
  if (field.kind === 'int') return Number(value)
  if (field.kind === 'list') return fieldListFromUi(field, value)
  return String(value ?? '')
}

function applyScopeFields(config: Record<string, unknown>, scope: BoundScope, data: object) {
  const row = data as Record<string, unknown>
  for (const field of SCOPE_FIELDS[scope]) set(config, `app.${field.ui}`, fieldToUi(field, row[field.key]))
}

function scopeFieldPatch(
  config: Record<string, unknown>,
  baseline: Record<string, string>,
  scope: BoundScope,
  tabId: string,
): Record<string, unknown> {
  const app = (config.app || {}) as Record<string, unknown>
  const patch: Record<string, unknown> = {}
  for (const field of SCOPE_FIELDS[scope]) {
    if (field.tab !== tabId) continue
    const value = app[field.ui]
    // secret 的基线就是读回的掩码，未改动时在这里跳过，不会把掩码当新值提交
    if (fieldUiToBaselineForm(field, value) === (baseline[field.key] ?? '')) continue
    patch[field.key] = fieldFromUi(field, value)
  }
  return patch
}

/** 网站参数各 tab 中已接 v11 后端的 `config` 点路径 */
export const WEBSITE_PARAM_WIRED_KEYS = new Set<string>([
  'legacy.pathinfo_depr',
  'legacy.url_html_suffix',
  'site.site_name',
  'site.site_url',
  'site.site_icp',
  'site.site_keywords',
  'site.site_description',
  'site.site_qq',
  'site.site_email',
  'site.site_images',
  'site.site_banner_manager',
  'site.template_dir',
  'site.mob_template_dir',
  'site.mob_status',
  'site.html_dir',
  'site.mob_html_dir',
  'site.mob_ads_dir',
  'site.site_status',
  'site.site_close_tip',
  'site.install_dir',
  'site.publish_status',
  'site.publish_permanent_text',
  'site.publish_permanent_url',
  'site.publish_groups_ui',
  'site.publish_links',
  'site.site_tj',
  'site.mainland_ip_limit',
  'site.site_polyfill',
  'site.plugin_domain_deploy',
  'app.content_lang_list',
  'app.content_lang_default',
  // search scope
  'app.search',
  'app.search_verify',
  'app.wall_filter',
  // template scope
  'app.page_404',
  // content_list scope
  'app.show',
  'app.show_verify',
  // content_list.ajax_page（v10 app.ajax_page，片段接口开关；）
  'app.ajax_page',
  // security scope
  'app.admin_login_verify',
  // security scope：后台操作审计
  'app.admin_audit_enabled',
  'app.admin_audit_get',
  'app.admin_audit_encrypt',
  'app.admin_audit_crypto_secret',
  'app.admin_audit_extra_redact',
  // social.words（预留参数 tab 的通用敏感词，与会员用户名过滤词不同）
  'app.filter_words',
  // legacy.search_hot（预留参数 tab「搜索热词」，v10 app.search_hot；）
  'app.search_hot',
  ...OPTION_CONFIG_FIELD_MAP.map((m) => m.configKey),
  // 
  ...Object.values(SCOPE_FIELDS)
    .flat()
    .map((f) => `app.${f.ui}`),
])

export function emptyWebsiteParamBaselines(): WebsiteParamScopeBaselines {
  return {
    search: {},
    content_list: {},
    security: {},
    site: {},
    legacy: {},
    template: {},
    socialWords: '',
    searchHot: '',
  }
}

/** UI 逗号/全角逗号/换行 → 词数组（保存 legacy.search_hot） */
function searchHotToList(raw: unknown): string[] {
  return String(raw ?? '')
    .split(/[,，\n]/)
    .map((s) => s.trim())
    .filter(Boolean)
}

/** legacy.search_hot 数组 → UI 逗号串 */
function searchHotToUi(list: unknown): string {
  if (!Array.isArray(list)) return ''
  return list
    .map((s) => String(s ?? '').trim())
    .filter(Boolean)
    .join(',')
}

/** 拉取 scope 并写入 `config`（`app.*` / `legacy.*`），同时填充 baselines */
export async function loadWebsiteParamScopes(
  config: Record<string, unknown>,
  baselines: WebsiteParamScopeBaselines,
): Promise<void> {
  const [search, contentList, security, social, legacy, template, site] = await Promise.all([
    fetchAdminConfigScope<SearchConfig>('search'),
    fetchAdminConfigScope<{ enabled: boolean; verify: boolean; ajax_page: boolean }>('content_list'),
    fetchAdminConfigScope<SecurityConfig>('security'),
    fetchAdminConfigScope<{ words: string[] }>('social'),
    fetchAdminConfigScope<{ search_hot?: string[] }>('legacy'),
    fetchAdminConfigScope<{ page_404?: string }>('template'),
    fetchAdminConfigScope<Record<string, unknown>>('site'),
  ])

  const searchUi = toStrRow(search)
  baselines.search = { ...searchUi }
  set(config, 'app.search', boolToUi(search.enabled))
  set(config, 'app.search_verify', boolToUi(search.verify))
  set(config, 'app.wall_filter', String(search.wall_filter ?? 0))

  const tplUi = { page_404: String(template.page_404 ?? '') }
  baselines.template = { ...tplUi }
  set(config, 'app.page_404', tplUi.page_404)

  const clUi = toStrRow(contentList as Record<string, unknown>)
  baselines.content_list = { ...clUi }
  set(config, 'app.show', boolToUi(contentList.enabled))
  set(config, 'app.show_verify', boolToUi(contentList.verify))
  set(config, 'app.ajax_page', boolToUi(contentList.ajax_page))

  const secUi = toStrRow({ admin_login_verify: security.admin_login_verify, ...pickAuditKeys(security) })
  baselines.security = { ...toStrRow(security as object as Record<string, unknown>), ...secUi }
  set(config, 'app.admin_login_verify', boolToUi(security.admin_login_verify))
  for (const key of AUDIT_KEYS) set(config, `app.${key}`, secUi[key] ?? '')

  const wordsText = listToLines(social.words)
  baselines.socialWords = wordsText
  set(config, 'app.filter_words', wordsText.replace(/\n/g, ','))

  const searchHotUi = searchHotToUi(legacy.search_hot)
  baselines.searchHot = searchHotUi
  set(config, 'app.search_hot', searchHotUi)

  baselines.site = toStrRow(site)
  baselines.legacy = toStrRow(legacy as Record<string, unknown>)
  applyScopeFields(config, 'site', site)
  applyScopeFields(config, 'search', search)
  applyScopeFields(config, 'content_list', contentList)
  applyScopeFields(config, 'security', security)
  applyScopeFields(config, 'legacy', legacy)
}

/** 按 tab 保存已改动的 scope；返回是否有任意写入 */
export async function saveWebsiteParamScopes(
  config: Record<string, unknown>,
  baselines: WebsiteParamScopeBaselines,
  tabId: string,
): Promise<boolean> {
  const tasks: Promise<unknown>[] = []

  if (tabId === 'config_1' || tabId === 'config_2') {
    const app = (config.app || {}) as Record<string, unknown>
    const curSec: Record<string, string> = {
      admin_login_verify: String(app.admin_login_verify ?? ''),
    }
    if (tabId === 'config_2') {
      for (const key of AUDIT_KEYS) curSec[key] = String(app[key] ?? '')
    }
    const secPatch = {
      ...patchFromUiRow(curSec, baselines.security, ['admin_login_verify', ...AUDIT_BOOL_KEYS]),
      ...scopeFieldPatch(config, baselines.security, 'security', tabId),
    }
    if (Object.keys(secPatch).length) tasks.push(saveAdminConfigScope('security', secPatch))
  }

  if (tabId === 'config_2') {
    const app = (config.app || {}) as Record<string, unknown>
    const searchCur = {
      enabled: String(app.search ?? ''),
      verify: String(app.search_verify ?? ''),
      wall_filter: String(app.wall_filter ?? ''),
    }
    const searchPatch = {
      ...patchFromUiRow(searchCur, baselines.search, ['enabled', 'verify'], ['wall_filter']),
      ...scopeFieldPatch(config, baselines.search, 'search', tabId),
    }
    if (Object.keys(searchPatch).length) tasks.push(saveAdminConfigScope('search', searchPatch))

    const tplCur = { page_404: String(app.page_404 ?? '').trim() }
    const tplPatch = patchFromUiRow(tplCur, baselines.template, [])
    if (Object.keys(tplPatch).length) tasks.push(saveAdminConfigScope('template', tplPatch))

    const clCur = {
      enabled: String(app.show ?? ''),
      verify: String(app.show_verify ?? ''),
      ajax_page: String(app.ajax_page ?? ''),
    }
    const clPatch = {
      ...patchFromUiRow(clCur, baselines.content_list, ['enabled', 'verify', 'ajax_page']),
      ...scopeFieldPatch(config, baselines.content_list, 'content_list', tabId),
    }
    if (Object.keys(clPatch).length) tasks.push(saveAdminConfigScope('content_list', clPatch))

    const sitePatch = scopeFieldPatch(config, baselines.site, 'site', tabId)
    if (Object.keys(sitePatch).length) tasks.push(saveAdminConfigScope('site', sitePatch))
  }

  // legacy：config_2（引导页、JWT）与 config_3（播放器排序、加密、自定义参数、热词）各自只提交本 tab 的键
  const legacyPatch: Record<string, unknown> = scopeFieldPatch(config, baselines.legacy, 'legacy', tabId)

  if (tabId === 'config_3') {
    const app = (config.app || {}) as Record<string, unknown>
    const wordsText = String(app.filter_words ?? '')
      .split(/[,，\n]/)
      .map((s) => s.trim())
      .filter(Boolean)
      .join('\n')
    const normalized = wordsText.replace(/\n/g, ',')
    const baselineNorm = baselines.socialWords.replace(/\n/g, ',')
    if (normalized !== baselineNorm) {
      tasks.push(
        saveAdminConfigScope('social', {
          words: linesToList(wordsText),
        }),
      )
    }

    const searchHotList = searchHotToList(app.search_hot)
    const searchHotUi = searchHotList.join(',')
    if (searchHotUi !== (baselines.searchHot ?? '')) legacyPatch.search_hot = searchHotList
  }
  if (Object.keys(legacyPatch).length) tasks.push(saveAdminConfigScope('legacy', legacyPatch))

  if (!tasks.length) return false
  await Promise.all(tasks)
  return true
}

/** 保存后重读 scope，刷新 baselines 与表单 */
export async function reloadWebsiteParamScopes(
  config: Record<string, unknown>,
  baselines: WebsiteParamScopeBaselines,
): Promise<void> {
  await loadWebsiteParamScopes(config, baselines)
}
