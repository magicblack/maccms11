import { http } from '@/adapters/http'
import type { PbKitItem } from '@/views/theme_design/types'
import type { PbPagePickerGroups } from '@/views/theme_design/page-builder/PbPagePicker.vue'

export type PbCatalogResponse = {
  version: number
  items: PbKitItem[]
  page_registry?: PbPagePickerGroups
  route_preview_paths?: Record<string, string>
  route_palette?: Record<string, string[]>
}

export function fetchPageBuilderCatalog(dir: string) {
  return http.get<PbCatalogResponse>(`/admin/theme-design/${dir}/page-builder/catalog`)
}

export type PbInitPageResponse = {
  route: string
  page: Record<string, unknown>
  preview_path: string
}

export function initPageBuilderRoute(dir: string, route: string) {
  return http.post<PbInitPageResponse>(`/admin/theme-design/${dir}/page-builder/init-page`, { route })
}
