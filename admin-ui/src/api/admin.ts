/**
 * 管理员账号（v11 `/admin/admins`，阶段 12A）。
 *
 * 契约里有几条硬约束，直接决定页面怎么写：
 * - `password` 固定回显占位串（不透出真实哈希）；编辑时原样提交视为不修改，
 *   真正改口令走独立的 `PUT /admin/admins/{id}/password`；改状态走独立的 `/status`，
 *   基本信息的更新端点**不含** `status`；
 * - **禁止自我提权**：改自己的 `auth` 会 403；授予的权限还必须是操作者自身的子集，
 *   所以权限候选取当前登录管理员的 `auth`（后端权限点清单只在路由表里，没有目录端点），
 *   这样天然不会给出越界选项；
 * - 禁用最后一个启用中的超管会被拒（422），文案由后端返回。
 */
import { http } from '@/adapters/http'
import { tr } from '@/api/i18nLabels'

/** 列表/详情共用同一形状（沿用页面既有字段命名，映射在 api 层完成） */
export type AdminRow = {
  admin_id: number
  admin_name: string
  admin_status: number
  admin_auth: string[]
  admin_lang: string
  admin_last_login_time: string | null
  admin_last_login_ip: string
  admin_login_num: number
}

type V11Admin = {
  id: number
  name: string
  status: number
  auth: string[]
  lang: string
  login_at: string | null
  login_ip: string
  login_count: number
  last_login_at: string | null
  last_login_ip: string
}

export const ADMIN_PASSWORD_MASK = '********'

export const ADMIN_STATUS_OPTIONS = [
  { get label() { return tr('api.common.status.normal') }, value: 1 },
  { get label() { return tr('api.common.status.disabled') }, value: 0 },
]

/** 口令强度同前台注册：8-72 位且同时含字母与数字 */
export function adminPasswordRule(): string {
  return tr('api.admin.passwordRule')
}

function toRow(item: V11Admin): AdminRow {
  return {
    admin_id: Number(item.id),
    admin_name: String(item.name ?? ''),
    admin_status: Number(item.status ?? 0),
    admin_auth: Array.isArray(item.auth) ? item.auth : [],
    admin_lang: String(item.lang ?? ''),
    admin_last_login_time: item.last_login_at ?? null,
    admin_last_login_ip: String(item.last_login_ip ?? ''),
    admin_login_num: Number(item.login_count ?? 0),
  }
}

export async function fetchAdminList(params: {
  page?: number
  per_page?: number
  name?: string
  status?: number
}): Promise<{ items: AdminRow[]; total: number }> {
  const data = (await http.get<{ items?: V11Admin[]; pagination?: { total?: number } }>(
    '/admin/admins',
    {
      params: {
        page: params.page ?? 1,
        per_page: params.per_page ?? 20,
        name: params.name || undefined,
        status: params.status,
      },
    },
  )) as unknown as { items?: V11Admin[]; pagination?: { total?: number } }
  return {
    items: (data?.items || []).map(toRow),
    total: Number(data?.pagination?.total || 0),
  }
}

/** 当前登录管理员（含自身权限点，用来限定可授予范围与判断「是不是在改自己」） */
export async function fetchCurrentAdmin(): Promise<{ id: number; name: string; auth: string[] }> {
  const data = (await http.get<{ id: number; name: string; auth?: string[] }>('/admin/auth/me')) as unknown as {
    id: number
    name: string
    auth?: string[]
  }
  return { id: Number(data?.id || 0), name: String(data?.name || ''), auth: data?.auth || [] }
}

export async function createAdmin(payload: {
  name: string
  password: string
  status: number
  auth: string[]
}) {
  return http.post<unknown>('/admin/admins', payload)
}

/** 基本信息与权限点：不提交的键保持原值，且不含 status */
export async function updateAdmin(id: number | string, payload: { name?: string; auth?: string[] }) {
  return http.put<unknown>(`/admin/admins/${encodeURIComponent(String(id))}`, payload)
}

export async function updateAdminStatus(id: number | string, status: number) {
  return http.put<unknown>(`/admin/admins/${encodeURIComponent(String(id))}/status`, { status })
}

export async function updateAdminPassword(id: number | string, newPassword: string) {
  return http.put<unknown>(`/admin/admins/${encodeURIComponent(String(id))}/password`, {
    new_password: newPassword,
  })
}

export async function removeAdmin(id: number | string) {
  return http.delete<unknown>(`/admin/admins/${encodeURIComponent(String(id))}`)
}

/** 权限点目录的一个模块。 */
export type PermissionGroup = {
  key: string
  name: string
  points: { point: string; name: string }[]
}

/** 权限点目录：管理员编辑页勾选树的数据源；名称按当前界面语言取（`lang` 查询参数）。 */
export async function fetchPermissionCatalog(lang?: string): Promise<{ total: number; groups: PermissionGroup[] }> {
  const data = (await http.get<{ total?: number; groups?: PermissionGroup[] }>('/admin/permissions', {
    params: lang ? { lang } : undefined,
  })) as unknown as { total?: number; groups?: PermissionGroup[] }
  return { total: Number(data?.total ?? 0), groups: Array.isArray(data?.groups) ? data.groups : [] }
}
