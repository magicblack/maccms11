/**
 * 多站（站群）能力（v11 `admin-site` 标签，阶段 18W-1）。
 *
 * 模型与 v10 一致：**一行一个站点**，站点自带模板/广告/地图/静态四个目录，
 * 域名绑定是另一张表（`domain`），站点与域名的对应关系：
 * - 列表项里的 `site_url`/`site_wapurl` 只是**写入时的便捷字段**（各插一行
 *   `domain`，`bind_type=site`/`mobile`），读回来的是详情接口的
 *   `pc_domains`/`wap_domains` 数组；
 * - `GET /admin/domains` 只支持分页、不支持按站点过滤，所以「某站点绑了哪些
 *   域名」要么走详情接口（只有域名字符串），要么拉域名列表按 `bind_type` +
 *   `bind_id` 自己筛（解绑需要 domain.id，只能走后者）。
 *
 * 本模块只放枚举、取值与数据获取，**不放展示文案**。
 */
import type { Site } from '@/api/generated/models/site'
import type { SiteDetail } from '@/api/generated/models/siteDetail'
import type { SiteWriteRequest } from '@/api/generated/models/siteWriteRequest'
import type { Domain } from '@/api/generated/models/domain'
import type { Pagination } from '@/api/generated/models/pagination'
import type { V11Data } from '@/api/generated/helpers'
import {
  adminSiteCreate,
  adminSiteDelete,
  adminSiteList,
  adminSiteShow,
  adminSiteUpdate,
  adminSiteUpdateStatus,
  adminSiteImportApply,
  adminSiteImportPreview
} from '@/api/generated/endpoints/admin-site'
import { adminDomainDelete, adminDomainList } from '@/api/generated/endpoints/admin-domain'
import { http } from '@/adapters/http'
import type { SiteImportPreviewResult } from '@/api/generated/models/siteImportPreviewResult'
import type { SiteImportApplyResult } from '@/api/generated/models/siteImportApplyResult'
import { fetchTemplates } from '@/api/templateActive'
import { fetchTemplateConfig, templateItemsToSelectOptions } from '@/api/templateConfig'

export type { Site, SiteDetail, SiteWriteRequest, Domain }

/** 站点启停：0=禁用 1=启用 */
export const SITE_STATUS_OPTIONS = [
  { value: '1', labelKey: 'components.configFields.open' },
  { value: '0', labelKey: 'components.configFields.close' },
] as const

/** 站点自带的四个目录字段（v10 同名语义） */
export const SITE_DIR_FIELDS = ['template_dir', 'mob_template_dir', 'ads_dir', 'map_dir', 'html_dir'] as const

export async function fetchSiteList(params?: { page?: number; per_page?: number }): Promise<{
  items: Site[]
  pagination: Pagination
}> {
  const data = (await adminSiteList(params)) as unknown as V11Data<{
    items?: Site[]
    pagination?: Pagination
  }>
  return {
    items: Array.isArray(data?.items) ? data.items : [],
    pagination: data?.pagination ?? { page: 1, per_page: 20, total: 0, total_pages: 1 },
  }
}

export async function fetchSiteDetail(id: number): Promise<SiteDetail> {
  return (await adminSiteShow(id)) as unknown as SiteDetail
}

export async function createSite(body: SiteWriteRequest): Promise<Site> {
  return (await adminSiteCreate(body)) as unknown as Site
}

export async function updateSite(id: number, body: SiteWriteRequest): Promise<Site> {
  return (await adminSiteUpdate(id, body)) as unknown as Site
}

export async function deleteSite(id: number): Promise<void> {
  await adminSiteDelete(id)
}

export async function updateSiteStatus(id: number, status: 0 | 1): Promise<Site> {
  return (await adminSiteUpdateStatus(id, { status })) as unknown as Site
}

/**
 * 某站点绑定的域名行（含 `domain.id`，解绑要用）。
 * 域名列表端点不支持按站点过滤，这里翻页拉全量再筛——域名总量很小。
 */
export async function fetchSiteDomains(siteId: number): Promise<Domain[]> {
  const all: Domain[] = []
  let page = 1
  for (;;) {
    const data = (await adminDomainList({ page, per_page: 100 })) as unknown as V11Data<{
      items?: Domain[]
      pagination?: Pagination
    }>
    const items = Array.isArray(data?.items) ? data.items : []
    all.push(...items)
    const totalPages = data?.pagination?.total_pages ?? 1
    if (page >= totalPages || items.length < 100) break
    page += 1
  }
  return all.filter(
    (d) => (d.bind_type === 'site' || d.bind_type === 'mobile') && Number(d.bind_id) === siteId,
  )
}

/** 解绑一个域名（删掉那行 `domain`）——`DELETE /admin/sites/{id}` 要求先解绑 */
export async function unbindDomain(domainId: number): Promise<void> {
  await adminDomainDelete(domainId)
}

/* ── 18W-2：站点批量导入导出 ── */

export type { SiteImportPreviewResult, SiteImportApplyResult }

/** 导入模式：`replace` = 照 v10 整表覆盖（文件里没有的站点会被删），`merge` = 只 upsert */
export const SITE_IMPORT_MODES = ['replace', 'merge'] as const
export type SiteImportMode = (typeof SITE_IMPORT_MODES)[number]

/** v10 导出文件的固定文件名（响应头里也给，这里作为兜底） */
export const SITE_EXPORT_FILENAME = 'mac_domains.txt'

/**
 * 导出站点（octet-stream）。生成的客户端已按二进制返回 `Blob`，
 * 这里再取出响应头里的文件名——服务端给的是 `attachment; filename="mac_domains.txt"`。
 */
export async function exportSites(): Promise<{ blob: Blob; filename: string }> {
  // 走适配器的 asBlob 分支（生成客户端默认按 JSON 解析，二进制会解析失败）
  const blob = await http.get<Blob>('/admin/sites/export', { asBlob: true })
  return { blob, filename: SITE_EXPORT_FILENAME }
}

/** 预览：只解析校验，不写库 */
export async function previewSiteImport(file: File, mode: SiteImportMode): Promise<SiteImportPreviewResult> {
  return (await adminSiteImportPreview({ file, mode })) as unknown as SiteImportPreviewResult
}

/** 确认导入：冲突行逐行跳过，不阻断整批 */
export async function applySiteImport(file: File, mode: SiteImportMode): Promise<SiteImportApplyResult> {
  return (await adminSiteImportApply({ file, mode })) as unknown as SiteImportApplyResult
}

/** 站点可选模板：优先 `GET /admin/config/template` 附带的清单（仅需 config.read） */
export async function fetchSiteTemplateOptions(): Promise<{ label: string; value: string }[]> {
  const tpl = await fetchTemplateConfig()
  if (tpl.available_templates?.length) {
    return templateItemsToSelectOptions(tpl.available_templates)
  }
  const items = await fetchTemplates()
  return templateItemsToSelectOptions(items)
}
