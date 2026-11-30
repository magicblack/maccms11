/**
 * 系统模块 API（v11 配置组）。
 *
 * 已接线：`system/config`、`meilisearch/index`、
 * `system/configaisearch`、`system/configuseraccess`、
 * 以及 #87-D 的 `configaiseo` / `configaicover` / `configassistant` / `configthemeai`。
 * `configaicontent` 走独立页面模块，不经本文件。
 */
import { http } from '@/adapters/http'
import { fetchAdminAssistantConfigForUi, saveAdminAssistant } from '@/api/adminAssistantConfig'
import { fetchAiCoverConfigForUi, saveAiCover } from '@/api/aiCoverConfig'
import { fetchAiSearchConfigForUi } from '@/api/aiSearchConfig'
import { fetchAiSeoConfigForUi, saveAiSeo } from '@/api/aiSeoConfig'
import {
  uiLangToV11Update,
  uiSiteToV11Update,
  v11SiteToUiConfig,
  type V11LangConfig,
  type V11SiteConfig,
} from '@/api/config'
import { fetchMeiliConfigForUi } from '@/api/meiliConfig'
import { OPTION_CONFIG_FIELD_MAP, loadOptionsAsConfigFields, saveConfigFieldsToOptions } from '@/api/options'
import { fetchSeoModulesForUi, saveSeoModulesFromUi } from '@/api/sitemap'
import { fetchThemeAiConfigForUi, saveThemeAi } from '@/api/themeAiConfig'
import type { SystemFormPageData } from '@/api/types'
import { fetchUserAccessConfigForUi } from '@/api/userAccessConfig'
import {
  adminSystemAbout,
  adminSystemUpdateCheck,
} from '@/api/generated/endpoints/admin-dashboard'
import { adminSystemResources } from '@/api/generated/endpoints/admin-metrics'
import type { SystemAbout } from '@/api/generated/models/systemAbout'
import type { SystemResourceSnapshot } from '@/api/generated/models/systemResourceSnapshot'
import type { SystemUpdateCheck } from '@/api/generated/models/systemUpdateCheck'

/**
 * 未映射 scope 的显式错误：调用方（`useSystemConfigPage`）据此静默/中性提示，
 * 而不是把它当成真实失败弹「加载失败」。
 */
export class UnmappedScopeError extends Error {
  constructor() {
    super('')
    this.name = 'UnmappedScopeError'
  }
}

/** 页面 key → v11 是否有对应数据源 */
const MAPPED_SCOPES = new Set([
  'system/config',
  'meilisearch/index',
  'system/configaisearch',
  'system/configuseraccess',
  'system/configaiseo',
  'system/configaicover',
  'system/configassistant',
  'system/configthemeai',
])

export function fetchSystemPage(controller: string, action: string) {
  const page = `${controller}/${action}`
  if (page === 'system/config') {
    return Promise.all([
      http.get<V11SiteConfig>('/admin/config/site'),
      http.get<V11LangConfig>('/admin/config/lang'),
      loadOptionsAsConfigFields(),
      fetchAiSeoConfigForUi().catch(() => null),
      fetchAiCoverConfigForUi().catch(() => null),
      fetchSeoModulesForUi().catch(() => null),
    ]).then(([site, lang, optionFields, aiSeo, aiCover, seoModules]) => {
      const v11Part = v11SiteToUiConfig(site, lang)
      const app = (v11Part.app as Record<string, unknown>) || {}
      return {
        title: 'api.config.system',
        config: {
          ...v11Part,
          app: { ...app, ...optionFields },
          ...(aiSeo?.config || {}),
          ...(aiCover?.config || {}),
          ...(seoModules ? { seo: seoModules } : {}),
        },
        meta: {
          v11_site_only: true,
          v11_lang: true,
          v11_options: true,
          v11_ai_seo: Boolean(aiSeo),
          v11_ai_cover: Boolean(aiCover),
        },
      } satisfies SystemFormPageData
    })
  }
  if (page === 'meilisearch/index') {
    return fetchMeiliConfigForUi()
  }
  if (page === 'system/configaisearch') {
    return fetchAiSearchConfigForUi()
  }
  if (page === 'system/configuseraccess') {
    return fetchUserAccessConfigForUi()
  }
  if (page === 'system/configaiseo') {
    return fetchAiSeoConfigForUi()
  }
  if (page === 'system/configaicover') {
    return fetchAiCoverConfigForUi()
  }
  if (page === 'system/configassistant') {
    return fetchAdminAssistantConfigForUi()
  }
  if (page === 'system/configthemeai') {
    return fetchThemeAiConfigForUi()
  }
  // 未映射：返回空结构（零请求），页面照旧渲染空表单
  return Promise.resolve({
    title: '',
    config: {},
    meta: { unmapped_scope: page },
  } satisfies SystemFormPageData)
}

/** 该页面在 v11 是否有数据源（页面可据此决定是否显示保存/重置） */
export function isMappedScope(controller: string, action: string): boolean {
  return MAPPED_SCOPES.has(`${controller}/${action}`)
}

/** `system/config` 保存与回读比对只认这些 site 键（其余走专用 scope / 端点） */
const SYSTEM_CONFIG_SITE_KEYS = new Set([
  'site_name',
  'site_url',
  'site_icp',
  'site_keywords',
  'site_description',
  'site_qq',
  'site_email',
  'site_status',
  'site_close_tip',
  'install_dir',
  'publish_status',
  'publish_permanent_text',
  'publish_permanent_url',
  'publish_links',
  'publish_groups_ui',
  'site_tj',
  'mainland_ip_limit',
  'mob_status',
  // ：插件域名部署；site_polyfill此前漏登记，保存时被这里滤掉、存不进去
  'site_polyfill',
  'plugin_domain_deploy',
])

/** 去掉 `saveSystemForm` 不会写的 app/site 键，避免保存后误报「未能保存」 */
export function pruneSystemConfigSavePayload(payload: Record<string, unknown>): Record<string, unknown> {
  const out: Record<string, unknown> = {}
  if (payload.site && typeof payload.site === 'object') {
    const site: Record<string, unknown> = {}
    for (const [k, v] of Object.entries(payload.site as Record<string, unknown>)) {
      if (SYSTEM_CONFIG_SITE_KEYS.has(k)) site[k] = v
    }
    if (Object.keys(site).length) out.site = site
  }
  if (payload.app && typeof payload.app === 'object') {
    const raw = payload.app as Record<string, unknown>
    const app: Record<string, unknown> = {}
    if ('content_lang_list' in raw || 'content_lang_list[]' in raw) {
      app.content_lang_list = raw.content_lang_list ?? raw['content_lang_list[]']
    }
    if ('content_lang_default' in raw) app.content_lang_default = raw.content_lang_default
    for (const { configKey } of OPTION_CONFIG_FIELD_MAP) {
      const field = configKey.replace(/^app\./, '')
      if (field in raw) app[field] = raw[field]
    }
    if (Object.keys(app).length) out.app = app
  }
  if (payload.seo && typeof payload.seo === 'object') out.seo = payload.seo
  return out
}

export async function saveSystemForm(postPath: string, payload: Record<string, unknown>) {
  if (postPath === 'system/config') {
    const tasks: Promise<unknown>[] = []
    const site = payload.site
    if (site && typeof site === 'object') {
      const body = uiSiteToV11Update(site as Record<string, unknown>)
      if (Object.keys(body).length) {
        tasks.push(http.put<V11SiteConfig>('/admin/config/site', body))
      }
    }
    const app = payload.app
    if (app && typeof app === 'object') {
      const appRecord = app as Record<string, unknown>
      const langBody = uiLangToV11Update(appRecord)
      if (Object.keys(langBody).length) {
        tasks.push(http.put<V11LangConfig>('/admin/config/lang', langBody))
      }
      tasks.push(saveConfigFieldsToOptions(appRecord))
    }
    if (payload.seo && typeof payload.seo === 'object') {
      tasks.push(saveSeoModulesFromUi(payload))
    }
    if (tasks.length) await Promise.all(tasks)
    return null
  }
  if (postPath === 'system/configaiseo') {
    await saveAiSeo((payload.ai_seo || {}) as Record<string, unknown>)
    return null
  }
  if (postPath === 'system/configaicover') {
    await saveAiCover((payload.ai_cover || {}) as Record<string, unknown>)
    return null
  }
  if (postPath === 'system/configassistant') {
    await saveAdminAssistant((payload.admin_assistant || {}) as Record<string, unknown>)
    return null
  }
  if (postPath === 'system/configthemeai') {
    await saveThemeAi((payload.theme_ai || {}) as Record<string, unknown>)
    return null
  }
  // 未映射 scope 的保存：显式拒绝，调用方给中性提示（不假装成功）
  throw new UnmappedScopeError()
}

export function fetchOpenApiSpec() {
  return http.get<Record<string, unknown>>('/admin/api_doc/openapi')
}

/** 欢迎页「系统状态」：程序与运行环境信息（`GET /admin/system/about`，权限 dashboard.read） */
export async function fetchSystemAbout(): Promise<SystemAbout> {
  return (await adminSystemAbout()) as unknown as SystemAbout
}

/**
 * 资源用量快照（`GET /admin/system/resources`）：CPU/内存/Load/磁盘，**按节点**返回
 * （多节点部署时每节点一行），各块带 `stale`/`source`；只读快照，不在请求内采集。
 */
export async function fetchSystemResources(): Promise<SystemResourceSnapshot> {
  return (await adminSystemResources()) as unknown as SystemResourceSnapshot
}

/**
 * 版本检查（`GET /admin/system/update-check`，）：只检查不升级。
 * `configured=false` 表示没配检查地址（不发请求）；上游失败也是 200，原因在 `error`。
 */
export async function fetchSystemUpdateCheck(): Promise<SystemUpdateCheck> {
  return (await adminSystemUpdateCheck()) as unknown as SystemUpdateCheck
}

/** 待执行的数据库迁移 */
export type SystemMigrationRun = {
  status: 'queued' | 'running' | 'done' | 'failed'
  output: string
  queued_at: string
  started_at: string | null
  finished_at: string | null
}

export type SystemMigrationStatus = {
  pending: number
  pending_versions: string[]
  run: SystemMigrationRun | null
}

export function fetchSystemMigrations() {
  return http.get<SystemMigrationStatus>('/admin/system/migrations')
}

export function runSystemMigrations() {
  return http.post<SystemMigrationStatus>('/admin/system/migrations/run')
}

/** 官方安全更新状态 */
export type UpdateStatus = {
  channel: 'stable' | 'security'
  state: string
  current_version: string
  latest_version: string | null
  severity: 'security' | 'normal' | null
  published_at: string | null
  expires_at: string | null
  last_checked_at: string | null
  signature_verified: boolean
  staged_version: string | null
  install_task_id: string | null
  auto_install_security: boolean
  last_auto_install: {
    version: string
    installed_at: string | null
    task_id: string
  } | null
  error: string | null
}

export function fetchUpdateStatus() {
  return http.get<UpdateStatus>('/admin/system/update-status')
}

/** 手动刷新（`update.check` 权限；不受成功缓存影响，受限流 429） */
export function refreshUpdate() {
  return http.post<UpdateStatus>('/admin/system/update-check/refresh')
}

/** 确认安装：只创建受限任务，安装由宿主执行器完成（`update.install`） */
export function installUpdate(version: string, confirmVersion: string) {
  return http.post<UpdateStatus>('/admin/system/update/install', {
    version,
    confirm_version: confirmVersion,
  })
}

export function cancelUpdate(taskId: string) {
  return http.post<UpdateStatus>('/admin/system/update/cancel', { task_id: taskId })
}

/** 站点安装授权开关（默认关闭；`update.policy`） */
export function setUpdatePolicy(enabled: boolean) {
  return http.post<UpdateStatus>('/admin/system/update/policy', { enabled })
}
