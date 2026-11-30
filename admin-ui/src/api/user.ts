/** 后台会员 API（`/admin/users`，字段与 OpenAPI `AdminUserSummary` / `AdminUserDetail` 一致） */
import { http } from '@/adapters/http'
import type {
  AdminUserBatchStatusWrite,
  AdminUserCreate,
  AdminUserDetail,
  AdminUserGroupsWrite,
  AdminUserPasswordWrite,
  AdminUserProfileUpdate,
  AdminUserStatusWrite,
  AdminUserSummary,
} from '@/api/generated/models'
import { tr } from '@/api/i18nLabels'

export type {
  AdminUserCreate,
  AdminUserDetail,
  AdminUserSummary,
  AdminUserGroupsWrite,
  AdminUserProfileUpdate,
}

/** 访问风控关联研判（19S）：同 IP/同设备指纹关联到的账号与近 30 天 IP */
export type AccessRelation = {
  user_id: number
  name: string
  related_accounts: { user_id: number; name: string; via: 'ip' | 'ua' | 'both' }[]
  // ：字段名同契约 `AccessRelation.related_ips`（原先读的 `blocked` 接口从不返回）。
  related_ips: { ip: string; count: number; last_seen_at: string; is_blocked: boolean; ip_block_id: number | null }[]
}

export type AdminUserListResult = {
  items: AdminUserSummary[]
  pagination: { page: number; per_page: number; total: number; total_pages?: number }
}

export const USER_STATUS_OPTIONS = [
  { get label() { return tr('api.user.pending') }, value: '0' },
  { get label() { return tr('api.common.status.normal') }, value: '1' },
  { get label() { return tr('api.user.banned') }, value: '2' },
]

export const USER_STATUS_LABEL: Record<number, string> = {
  get 0() { return tr('api.user.pending') },
  get 1() { return tr('api.common.status.normal') },
  get 2() { return tr('api.user.banned') },
}

export function fetchUserList(params: {
  page?: number
  limit?: number
  status?: string
  group_id?: string | number
  name?: string
  /** ：按当前昵称找人（评论/留言署名是昵称快照），与 `name` 互不覆盖 */
  nick_name?: string
}) {
  const query: Record<string, string | number> = {
    page: params.page ?? 1,
    per_page: params.limit ?? 20,
  }
  if (params.status !== undefined && params.status !== '') query.status = Number(params.status)
  if (params.group_id !== undefined && params.group_id !== '') query.group_id = Number(params.group_id)
  if (params.name?.trim()) query.name = params.name.trim()
  if (params.nick_name?.trim()) query.nick_name = params.nick_name.trim()
  return http.get<AdminUserListResult>('/admin/users', { params: query })
}

export function fetchUserDetail(id: number) {
  return http.get<AdminUserDetail>(`/admin/users/${id}`)
}

export function updateUserStatus(id: number, status: AdminUserStatusWrite['status']) {
  return http.put<AdminUserDetail>(`/admin/users/${id}/status`, { status } satisfies AdminUserStatusWrite)
}

/**
 * 批量改会员状态（阶段 18R 新增端点）。`status=2`（封禁）会**同步让这些会员
 * 当前的登录凭证立即失效**，调用方要先二次确认；`ids` 上限 1000 条。
 */
export function batchUpdateUserStatus(ids: Array<number | string>, status: 0 | 1 | 2) {
  const normalized = Array.from(
    new Set(ids.map((v) => Number(v)).filter((n) => Number.isInteger(n) && n > 0)),
  ).slice(0, 1000)
  if (!normalized.length) return null
  return http.put<{ updated: number }>('/admin/users/batch-status', {
    ids: normalized,
    status,
  } satisfies AdminUserBatchStatusWrite)
}

/** 一键生成邀请码：给全部空邀请码会员生成，返回本次生成数 */
export function generateUserInviteCodes() {
  return http.post<{ generated: number }>('/admin/users/invite-codes')
}

export function updateUserGroups(id: number, body: AdminUserGroupsWrite) {
  return http.put<AdminUserDetail>(`/admin/users/${id}/groups`, body)
}

export function resetUserPassword(id: number, newPassword: string) {
  return http.put<null>(`/admin/users/${id}/password`, {
    new_password: newPassword,
  } satisfies AdminUserPasswordWrite)
}

/** 新建会员（19S）：只收 name/password/nick_name/qq/email/phone，不收组/VIP/积分 */
export function createUser(body: AdminUserCreate) {
  return http.post<AdminUserDetail>('/admin/users', body)
}

/** 编辑会员资料（19S）：部分更新；status/password/组/VIP/积分各有专职端点，不在这里 */
export function updateUserProfile(id: number, body: AdminUserProfileUpdate) {
  return http.put<AdminUserDetail>(`/admin/users/${id}`, body)
}

/**
 * 批量删除会员（19S）：照 v10 直接物理删除，**不做财务足迹检查**；ids 上限 1000。
 * 调用方必须先二次确认（删除不可恢复）。
 */
export function batchDeleteUsers(ids: Array<number | string>) {
  const normalized = Array.from(
    new Set(ids.map((v) => Number(v)).filter((n) => Number.isInteger(n) && n > 0)),
  ).slice(0, 1000)
  if (!normalized.length) return null
  return http.delete<{ deleted: number }>('/admin/users', { ids: normalized })
}

/** 访问风控关联研判（19S）：同 IP / 同 UA 指纹关联账号 + 近 30 天用过的 IP（附封禁标记） */
export function fetchUserAccessRelations(id: number) {
  return http.get<AccessRelation>(`/admin/users/${id}/access-relations`)
}
