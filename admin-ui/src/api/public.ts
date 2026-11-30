/**
 * 公开 API（`/api/*`，无需 Bearer）
 */
import { http } from '@/adapters/http'

export type PublicSiteInfo = {
  name: string
  url?: string
  maintenance?: boolean
}

export type PublicTypeNode = {
  id: number
  name: string
  en: string
  mid: number
  pid: number
  children?: PublicTypeNode[]
}

export function fetchPublicSite() {
  return http.get<PublicSiteInfo>('/api/site', { skipAuth: true })
}

export function fetchPublicTypes(params?: { lang?: string; mid?: number }) {
  return http.get<{ items: PublicTypeNode[] }>('/api/types', {
    skipAuth: true,
    params,
  })
}
