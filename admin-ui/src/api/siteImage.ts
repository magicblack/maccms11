/**
 * 站点图片资产（19Q）：logo / waplogo / App 启动图 / 首页轮播。
 *
 * 与旧文本框字段的关键差别：这些字段**不直接存 URL**，而是引用附件
 * （`annex_id` → `annex.path`），由后端解析成可访问地址下发到
 * `config.site.site_logo` 等。所以编辑流程是「从附件台账挑一张 →
 * 提交 annex_id」，而不是手填路径。
 *
 * 端点（`admin-config` 标签，19Q）：
 * - `PUT    /admin/config/site/images/{field}`    设置单值图片（3 个 field）
 * - `DELETE /admin/config/site/images/{field}`    清空单值图片
 * - `POST   /admin/config/site/banner`            追加一张轮播图（上限 20）
 * - `DELETE /admin/config/site/banner`            移除一张（按 `url` 精确匹配）
 */
import { http } from '@/adapters/http'
import type { SiteBannerRemoveRequest } from '@/api/generated/models'

export const SITE_IMAGE_FIELDS = ['site_logo', 'site_waplogo', 'site_app_launch_image'] as const
export type SiteImageField = (typeof SITE_IMAGE_FIELDS)[number]

export const SITE_BANNER_MAX = 20

export async function setSiteImage(field: SiteImageField, annexId: number): Promise<string> {
  const data = await http.put<Record<string, string>>(`/admin/config/site/images/${field}`, { annex_id: annexId })
  return String(data[field] ?? '')
}

export function clearSiteImage(field: SiteImageField) {
  return http.delete<unknown>(`/admin/config/site/images/${field}`)
}

export function addSiteBanner(annexId: number) {
  return http.post<{ site_banner: string[] }>('/admin/config/site/banner', { annex_id: annexId })
}

export function removeSiteBanner(url: string) {
  return http.delete<{ site_banner: string[] }>('/admin/config/site/banner', {
    url,
  } satisfies SiteBannerRemoveRequest)
}
