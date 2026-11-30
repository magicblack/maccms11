/**
 * Sitemap 管理（v11 `GET /admin/sitemaps`、`POST /admin/sitemaps/build`，
 * 阶段 14 任务包 14C）以及同一阶段并入 `config.seo` 组的标题模板与
 * 分片上限扩展键（`GET/PUT /admin/config/seo`）。
 *
 * 契约说明（写进注释、不上页面）：
 * - 清单按域名一项，从对象存储 manifest 读取；`generated=false` 表示
 *   「未生成过」，取默认空值，不是错误；`mobile` 域名不参与、不出现在清单。
 * - build 是入队不同步生成（复用 `sitemap_build` 定时任务基础设施），
 *   201 只代表已排队，前端须如实提示排队并让用户自行刷新查看。
 * - 标题模板的占位符白名单校验在服务端（422），前端不重复实现。
 * - 13E 已落地的 `auto_push_enabled`/`daily_quota`/`baidu_site`/
 *   `baidu_token`/`bing_key` 属于 SEO 推送切片，这里不重复接。
 */
import { http } from '@/adapters/http'
import type { SeoConfig, SitemapManifestEntry } from '@/api/generated/models'
import { tr } from '@/api/i18nLabels'

/** 14C 在 `config.seo` 组内新增的键（9 个标题模板 + 2 个分片上限）。 */
export const SEO_EXT_KEYS = [
  'title_template_home',
  'description_template_home',
  'keywords_template_home',
  'title_template_type',
  'description_template_type',
  'keywords_template_type',
  'title_template_detail',
  'description_template_detail',
  'keywords_template_detail',
  'sitemap_chunk_url_limit',
  'sitemap_chunk_byte_limit',
] as const

export type SeoExtKey = (typeof SEO_EXT_KEYS)[number]

const SEO_EXT_INT_KEYS: readonly SeoExtKey[] = ['sitemap_chunk_url_limit', 'sitemap_chunk_byte_limit']

export type SeoExtUiConfig = Record<SeoExtKey, string>

function toInt(value: string, label: string): number {
  const n = Number(String(value).trim())
  if (!Number.isInteger(n)) {
    throw new TypeError(tr('api.common.err.notInt', { label }))
  }
  return n
}

const SEO_EXT_INT_LABELS: Record<string, string> = {
  get sitemap_chunk_url_limit() { return tr('api.sitemap.chunkUrlLimit') },
  get sitemap_chunk_byte_limit() { return tr('api.sitemap.chunkByteLimit') },
}

export async function fetchSeoExtForUi(): Promise<SeoExtUiConfig> {
  const raw = await http.get<SeoConfig>('/admin/config/seo')
  const source = raw as unknown as Record<string, unknown>
  const ui = {} as SeoExtUiConfig
  for (const key of SEO_EXT_KEYS) {
    ui[key] = String(source[key] ?? '')
  }
  return ui
}

/** 保存 14C 扩展键。payload 形如 `{ seo: { title_template_home: '...', sitemap_chunk_url_limit: '50000' } }`。 */
export async function saveSeoExtFromUi(payload: Record<string, unknown>): Promise<null> {
  const ui = (payload.seo || {}) as Partial<SeoExtUiConfig>
  const body: Record<string, string | number> = {}
  for (const key of SEO_EXT_KEYS) {
    const value = ui[key]
    if (typeof value !== 'string') continue
    if (SEO_EXT_INT_KEYS.includes(key)) {
      if (value.trim()) {
        body[key] = toInt(value, SEO_EXT_INT_LABELS[key] || key)
      }
      continue
    }
    body[key] = value
  }
  if (!Object.keys(body).length) return null
  await http.put<SeoConfig>('/admin/config/seo', body)
  return null
}

/** ：模块首页 SEO（`config.seo` 的 `<模块>_name/_key/_des`，v10 `seo.<模块>.name/key/des`）。 */
export const SEO_MODULE_KEYS = ['vod', 'art', 'actor', 'role', 'plot', 'website'] as const
const SEO_MODULE_FIELDS = ['name', 'key', 'des'] as const

export type SeoModuleUiConfig = Record<string, { name: string; key: string; des: string }>

/** 回填成表单用的嵌套形状 `{ vod: { name, key, des }, … }`（与 v10 `config.seo` 同形）。 */
export async function fetchSeoModulesForUi(): Promise<SeoModuleUiConfig> {
  const source = (await http.get<SeoConfig>('/admin/config/seo')) as unknown as Record<string, unknown>
  const ui: SeoModuleUiConfig = {}
  for (const mod of SEO_MODULE_KEYS) {
    ui[mod] = { name: '', key: '', des: '' }
    for (const field of SEO_MODULE_FIELDS) {
      ui[mod][field] = String(source[`${mod}_${field}`] ?? '')
    }
  }
  return ui
}

/** 保存模块首页 SEO。payload 形如 `{ seo: { vod: { name: '...', key: '...', des: '...' } } }`；没出现的模块不提交。 */
export async function saveSeoModulesFromUi(payload: Record<string, unknown>): Promise<null> {
  const ui = (payload.seo || {}) as Record<string, Record<string, unknown> | undefined>
  const body: Record<string, string> = {}
  for (const mod of SEO_MODULE_KEYS) {
    const group = ui[mod]
    if (!group || typeof group !== 'object') continue
    for (const field of SEO_MODULE_FIELDS) {
      if (typeof group[field] === 'string') body[`${mod}_${field}`] = group[field] as string
    }
  }
  if (!Object.keys(body).length) return null
  await http.put<SeoConfig>('/admin/config/seo', body)
  return null
}

export async function fetchSitemapList(): Promise<SitemapManifestEntry[]> {
  const data = await http.get<{ items: SitemapManifestEntry[] }>('/admin/sitemaps')
  return data.items || []
}

/**
 * 触发 sitemap 生成：入队不同步生成，返回排队记录；调用方须提示
 * 「已排队」并提供刷新手段，不能暗示生成已完成。
 */
export async function buildSitemap(): Promise<{ id: number; status: string }> {
  const run = await http.post<{ id: number; status: string }>('/admin/sitemaps/build', {})
  return { id: run.id, status: run.status }
}

export type { SitemapManifestEntry }
