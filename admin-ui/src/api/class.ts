/**
 * 扩展分类字典 API（v11 `/admin/classes`）
 */
import { http } from '@/adapters/http'
import { tr } from '@/api/i18nLabels'

export type ClassRow = {
  class_id: number
  class_name: string
  class_mid: number | string
  class_use_count?: number
}

export type ClassListResult = {
  list: ClassRow[]
  total: number
  page: number
  limit: number
}

export const CLASS_MID_OPTIONS = [
  { get label() { return tr('api.common.mod.all') }, value: 0 },
  { get label() { return tr('api.common.mod.vod') }, value: 1 },
  { get label() { return tr('api.common.mod.art') }, value: 2 },
  { get label() { return tr('api.common.mod.actor') }, value: 8 },
  { get label() { return tr('api.common.mod.website') }, value: 11 },
  { get label() { return tr('api.common.mod.manga') }, value: 12 },
]

function mapV11ClassList(data: {
  items: { id: number; name: string; mid: number; use_count?: number }[]
  pagination: { page: number; per_page: number; total: number }
}): ClassListResult {
  return {
    list: (data.items || []).map((item) => ({
      class_id: item.id,
      class_name: item.name,
      class_mid: item.mid,
      class_use_count: item.use_count,
    })),
    total: data.pagination?.total ?? 0,
    page: data.pagination?.page ?? 1,
    limit: data.pagination?.per_page ?? 20,
  }
}

export function fetchClassList(params?: { page?: number; limit?: number; mid?: number | string }) {
  const query: Record<string, number> = {
    page: params?.page ?? 1,
    per_page: params?.limit ?? 20,
  }
  if (params?.mid != null && params.mid !== '' && Number(params.mid) > 0) {
    query.mid = Number(params.mid)
  }
  return http
    .get<Parameters<typeof mapV11ClassList>[0]>('/admin/classes', { params: query })
    .then(mapV11ClassList)
}

export async function saveClass(payload: Record<string, unknown>) {
  const id = Number(payload.class_id || 0)
  const body = {
    name: String(payload.class_name || '').trim(),
    mid: Number(payload.class_mid ?? 1),
  }
  if (id > 0) {
    const data = await http.put<{ id: number; name: string; mid: number; use_count?: number }>(
      `/admin/classes/${id}`,
      body,
    )
    return {
      class_id: data.id,
      class_name: data.name,
      class_mid: data.mid,
      class_use_count: data.use_count,
    } satisfies ClassRow
  }
  const data = await http.post<{ id: number; name: string; mid: number; use_count?: number }>(
    '/admin/classes',
    body,
  )
  return {
    class_id: data.id,
    class_name: data.name,
    class_mid: data.mid,
    class_use_count: data.use_count,
  } satisfies ClassRow
}

export function deleteClasses(ids: Array<number | string> | string) {
  const list = Array.isArray(ids) ? ids.map((id) => Number(id)) : String(ids).split(',').map(Number)
  return http.delete<null>('/admin/classes', { ids: list })
}
