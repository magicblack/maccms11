/** 会员组 API（`/admin/user-groups`，字段与 OpenAPI `UserGroup` 一致） */
import { http } from '@/adapters/http'
import type { UserGroup, UserGroupWrite } from '@/api/generated/models'

export type { UserGroup, UserGroupWrite }

export type UserGroupListResult = {
  items: UserGroup[]
  pagination: { page: number; per_page: number; total: number; total_pages?: number }
}

/** 系统内置：1=游客 2=默认会员，不可删、不可停用 */
export const BUILTIN_USER_GROUP_IDS = new Set([1, 2])

export function isBuiltinUserGroup(id: number): boolean {
  return BUILTIN_USER_GROUP_IDS.has(Number(id))
}

export function fetchUserGroupList(params?: { page?: number; per_page?: number }) {
  return http.get<UserGroupListResult>('/admin/user-groups', {
    params: {
      page: params?.page ?? 1,
      per_page: params?.per_page ?? 100,
    },
  })
}

/** 拉全部分页（会员下拉等场景；组数量通常很少） */
export async function fetchAllUserGroups(): Promise<UserGroup[]> {
  const first = await fetchUserGroupList({ page: 1, per_page: 100 })
  const items = [...(first.items || [])]
  const totalPages = first.pagination?.total_pages ?? 1
  for (let page = 2; page <= totalPages; page++) {
    const next = await fetchUserGroupList({ page, per_page: 100 })
    items.push(...(next.items || []))
  }
  return items
}

export function fetchUserGroup(id: number) {
  return http.get<UserGroup>(`/admin/user-groups/${id}`)
}

export function createUserGroup(body: UserGroupWrite & { name: string }) {
  return http.post<UserGroup>('/admin/user-groups', body)
}

export function updateUserGroup(id: number, body: UserGroupWrite) {
  return http.put<UserGroup>(`/admin/user-groups/${id}`, body)
}

export function deleteUserGroup(id: number) {
  return http.delete<null>(`/admin/user-groups/${id}`)
}

export async function deleteUserGroups(ids: number[]) {
  const targets = ids.map(Number).filter((id) => id > 0 && !isBuiltinUserGroup(id))
  for (const id of targets) {
    await deleteUserGroup(id)
  }
}

export function patchUserGroupStatus(id: number, status: 0 | 1) {
  return updateUserGroup(id, { status })
}
