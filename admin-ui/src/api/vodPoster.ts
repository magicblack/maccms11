/**
 * 视频海报管理：`GET /admin/vods/posters`。
 * 设推荐/取消推荐复用 `POST /admin/vods/batch` 的 `set.level`（见 `patchVodField`）。
 */
import { http } from '@/adapters/http'

export type VodPosterFilter = 'all' | 'recommended' | 'not_recommended'

export type VodPosterItem = {
  id: number
  name: string
  pic: string
  level: number
  hits: number
  remarks: string
}

export type VodPosterPage = {
  items: VodPosterItem[]
  pagination: { page: number; per_page: number; total: number; total_pages: number }
  recommended_count: number
}

export function fetchVodPosters(filter: VodPosterFilter, page: number, perPage: number): Promise<VodPosterPage> {
  return http.get<VodPosterPage>('/admin/vods/posters', { params: { filter, page, per_page: perPage } })
}
