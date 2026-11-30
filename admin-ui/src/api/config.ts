/** v11 SiteConfig / LangConfig ↔ admin-ui 配置页（2B 已落地项） */
import { parsePublishGroups, publishGroupsToJson } from '@/utils/publishGroups'

export type V11SiteConfig = {
  name: string
  url: string
  icp: string
  copyright: string
  maintenance: boolean
  close_reason: string
  /** 子目录部署前缀，`/` 或 `/a/` */
  install_dir: string
  keywords: string
  description: string
  qq: string
  email: string
  site_logo: string
  site_waplogo: string
  site_app_launch_image: string
  site_banner: string[]
  /** 地址发布页门闸（18W-4）：全局一份，不按站点区分 */
  publish_status: boolean
  publish_permanent_text: string
  publish_permanent_url: string
  /** 旧式纯文本域名组：每行 `显示文字|URL`，仅供导入历史配置 */
  publish_links: string
  /** 结构化域名组，**JSON 字符串**（服务端写入后返回规范化重编码的结果） */
  publish_groups: string
  /** v10 `site_tj` */
  analytics_code: string
  /** ，v10 `site.mainland_ip_limit` */
  mainland_ip_limit: number
  /** ，v10 `site.mob_status`：0 关闭 / 1 多域名 / 2 单域名自适应 */
  mob_status: number
  /** ，v10 `site.site_polyfill` */
  polyfill: boolean
  /** ，v10 `url_domain_deploy`：插件域名部署 */
  plugin_domain_deploy: boolean
}

export type V11LangConfig = {
  enabled: string[]
  default: string
}

const V11_TO_UI_LANG: Record<string, string> = {
  'zh-Hans': 'zh-cn',
  'zh-Hant': 'zh-tw',
  en: 'en-us',
  ja: 'ja-jp',
  ko: 'ko-kr',
  de: 'de-de',
  es: 'es-es',
  fr: 'fr-fr',
  pt: 'pt-pt',
}

const UI_TO_V11_LANG: Record<string, string> = Object.fromEntries(
  Object.entries(V11_TO_UI_LANG).map(([v11, ui]) => [ui, v11]),
)

function uiLangCode(code: string): string {
  const lower = code.trim().toLowerCase()
  return V11_TO_UI_LANG[code] || V11_TO_UI_LANG[lower] || lower
}

function v11LangCode(code: string): string {
  const lower = code.trim().toLowerCase()
  return UI_TO_V11_LANG[lower] || UI_TO_V11_LANG[code] || code
}

const SITE_DEFAULTS: Record<string, unknown> = {
  site_name: '演示站点', // i18n-ignore：写进站点配置的默认值
  site_url: '',
  site_wapurl: '',
  site_keywords: '',
  site_description: '',
  site_icp: '',
  site_qq: '',
  site_email: '',
  install_dir: '/',
  site_logo: '',
  site_waplogo: '',
  site_banner: [] as string[],
  site_app_launch_image: '',
  template_dir: 'default',
  mob_template_dir: 'default',
  site_polyfill: '0',
  plugin_domain_deploy: '0',
  mob_status: '0',
  site_tj: '',
  site_status: '1',
  site_close_tip: '',
  mainland_ip_limit: '0',
  publish_status: '0',
  publish_permanent_text: '',
  publish_permanent_url: '',
  publish_links: '',
  publish_groups_ui: [] as unknown[],
}

export function v11SiteToUiConfig(site: V11SiteConfig, lang?: V11LangConfig): Record<string, unknown> {
  const config: Record<string, unknown> = {
    site: {
      ...SITE_DEFAULTS,
      site_name: site.name,
      site_url: site.url,
      site_icp: site.icp,
      site_keywords: site.keywords ?? '',
      site_description: site.copyright,
      site_qq: site.qq ?? '',
      site_email: site.email ?? '',
      site_logo: site.site_logo ?? '',
      site_waplogo: site.site_waplogo ?? '',
      site_app_launch_image: site.site_app_launch_image ?? '',
      site_banner: Array.isArray(site.site_banner) ? [...site.site_banner] : [],
      site_status: site.maintenance ? '0' : '1',
      site_close_tip: site.close_reason,
      install_dir: site.install_dir ?? '/',
      publish_status: site.publish_status ? '1' : '0',
      publish_permanent_text: site.publish_permanent_text ?? '',
      publish_permanent_url: site.publish_permanent_url ?? '',
      publish_links: site.publish_links ?? '',
      publish_groups_ui: parsePublishGroups(site.publish_groups),
      site_tj: site.analytics_code ?? '',
      mainland_ip_limit: String(site.mainland_ip_limit ?? 0),
      mob_status: String(site.mob_status ?? 0),
      site_polyfill: site.polyfill ? '1' : '0',
      plugin_domain_deploy: site.plugin_domain_deploy ? '1' : '0',
    },
    app: {},
  }
  if (lang) {
    config.app = {
      content_lang_list: (lang.enabled || []).map(uiLangCode),
      content_lang_default: uiLangCode(lang.default || 'zh-Hans'),
    }
  }
  return config
}

/** 从表单 payload.site 提取 v11 可写字段 */
export function uiSiteToV11Update(site: Record<string, unknown>): Partial<V11SiteConfig> {
  const body: Partial<V11SiteConfig> = {}
  if ('site_name' in site) body.name = String(site.site_name ?? '')
  if ('site_url' in site) body.url = String(site.site_url ?? '')
  if ('site_icp' in site) body.icp = String(site.site_icp ?? '')
  if ('site_keywords' in site) body.keywords = String(site.site_keywords ?? '')
  if ('site_description' in site) body.copyright = String(site.site_description ?? '')
  if ('site_qq' in site) body.qq = String(site.site_qq ?? '')
  if ('site_email' in site) body.email = String(site.site_email ?? '')
  if ('site_status' in site) {
    body.maintenance = String(site.site_status) === '0'
  }
  if ('site_close_tip' in site) body.close_reason = String(site.site_close_tip ?? '')
  if ('install_dir' in site) body.install_dir = String(site.install_dir ?? '/')
  if ('publish_status' in site) body.publish_status = String(site.publish_status) === '1'
  if ('publish_permanent_text' in site) body.publish_permanent_text = String(site.publish_permanent_text ?? '')
  if ('publish_permanent_url' in site) body.publish_permanent_url = String(site.publish_permanent_url ?? '')
  if ('publish_links' in site) body.publish_links = String(site.publish_links ?? '')
  if ('publish_groups_ui' in site) body.publish_groups = publishGroupsToJson(site.publish_groups_ui)
  if ('site_tj' in site) body.analytics_code = String(site.site_tj ?? '')
  if ('site_polyfill' in site) body.polyfill = String(site.site_polyfill) === '1'
  if ('plugin_domain_deploy' in site) body.plugin_domain_deploy = String(site.plugin_domain_deploy) === '1'
  if ('mainland_ip_limit' in site) {
    const n = Number(site.mainland_ip_limit)
    if (n === 0 || n === 1 || n === 2) body.mainland_ip_limit = n
  }
  if ('mob_status' in site) {
    const n = Number(site.mob_status)
    if (n === 0 || n === 1 || n === 2) body.mob_status = n
  }
  return body
}

/** 从表单 payload.app 提取 v11 LangConfigUpdate */
export function uiLangToV11Update(app: Record<string, unknown>): Partial<V11LangConfig> {
  const body: Partial<V11LangConfig> = {}
  if ('content_lang_list' in app || 'content_lang_list[]' in app) {
    const raw = app.content_lang_list ?? app['content_lang_list[]']
    const list = Array.isArray(raw)
      ? raw.map(String)
      : String(raw || '')
          .split(/[\n,，]/)
          .map((s) => s.trim())
          .filter(Boolean)
    body.enabled = list.map(v11LangCode).filter(Boolean)
  }
  if ('content_lang_default' in app) {
    body.default = v11LangCode(String(app.content_lang_default ?? ''))
  }
  return body
}
