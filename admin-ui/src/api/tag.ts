/**
 * 标签字典 API（v11 `/admin/tags`）
 */
import { noticeLookupForbidden } from '@/composables/lookupForbiddenNotice'
import { http } from '@/adapters/http'

export type TagRow = {
  tag_id: number
  tag_name: string
  tag_slug?: string
  tag_use_count?: number
}

export type TagListResult = {
  list: TagRow[]
  total: number
  page: number
  limit: number
}

function mapV11TagList(data: {
  items: { id: number; name: string; slug?: string; use_count?: number }[]
  pagination: { page: number; per_page: number; total: number }
}): TagListResult {
  return {
    list: (data.items || []).map((item) => ({
      tag_id: item.id,
      tag_name: item.name,
      tag_slug: item.slug,
      tag_use_count: item.use_count,
    })),
    total: data.pagination?.total ?? 0,
    page: data.pagination?.page ?? 1,
    limit: data.pagination?.per_page ?? 20,
  }
}

export function fetchTagList(params?: { page?: number; limit?: number }) {
  return http
    .get<Parameters<typeof mapV11TagList>[0]>('/admin/tags', {
      params: { page: params?.page ?? 1, per_page: params?.limit ?? 50 },
    })
    .then(mapV11TagList)
}

/** 供表单 AutoComplete 使用的标签名列表 */
export async function fetchTagNameOptions(limit = 50): Promise<{ value: string }[]> {
  try {
    const data = await fetchTagList({ page: 1, limit })
    return (data.list || []).map((row) => ({ value: row.tag_name }))
  } catch (e) {
    noticeLookupForbidden(e)
    return []
  }
}

export async function saveTag(payload: Record<string, unknown>) {
  const id = Number(payload.tag_id || 0)
  const body = { name: String(payload.tag_name || '').trim() }
  if (id > 0) {
    const data = await http.put<{ id: number; name: string; slug?: string; use_count?: number }>(
      `/admin/tags/${id}`,
      body,
    )
    return {
      tag_id: data.id,
      tag_name: data.name,
      tag_slug: data.slug,
      tag_use_count: data.use_count,
    } satisfies TagRow
  }
  const data = await http.post<{ id: number; name: string; slug?: string; use_count?: number }>(
    '/admin/tags',
    body,
  )
  return {
    tag_id: data.id,
    tag_name: data.name,
    tag_slug: data.slug,
    tag_use_count: data.use_count,
  } satisfies TagRow
}

export function deleteTags(ids: Array<number | string> | string) {
  const list = Array.isArray(ids) ? ids.map((id) => Number(id)) : String(ids).split(',').map(Number)
  return http.delete<null>('/admin/tags', { ids: list })
}
