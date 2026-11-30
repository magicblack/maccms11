/**
 * 第三方应用凭据（v11 `/admin/open-apps`，阶段 15A）。
 *
 * 几个与页面直觉不同的口径：
 * - `app_key`/`app_secret` 由服务端生成，创建请求不接受这两个字段；
 * - 密钥明文只在「新建成功」与「重置密钥成功」两次响应里各出现一次，
 *   其余任何读取恒为 `********`，表单不得回传掩码值；
 * - PUT 只接受 `name`/`scope`/`daily_quota`/`remark`，提交 `status`、
 *   `app_key`、`app_secret` 一律 422——启停走 status 端点、重置走 reset-secret 端点；
 * - 列表查询键只认 `page`/`per_page`(≤100)/`status`(0|1)，未知键 422；
 * - 删除不级联：历史调用流水按 app_key 保留。
 */
import { http } from '@/adapters/http'
import { tr } from '@/api/i18nLabels'

export type OpenAppItem = {
  id: number
  name: string
  app_key: string
  /** 读取接口恒为 `********`；只有新建/重置的响应里是明文 */
  app_secret: string
  status: number
  scope: string[]
  daily_quota: number
  remark: string
  last_called_at: string | null
  created_at: string
  updated_at: string
}

type V11OpenAppList = {
  items: OpenAppItem[]
  pagination: { page: number; per_page: number; total: number }
}

/** scope 枚举（契约 OpenAppScopeItem），文案避开内部术语 */
export const APP_PERMISSION_OPTIONS = [
  { get label() { return tr('api.openapp.read') }, value: 'content:read' },
  { get label() { return tr('api.openapp.ingest') }, value: 'content:ingest' },
] as const

export const APP_STATUS_OPTIONS = [
  { get label() { return tr('api.common.status.enabled') }, value: 1 },
  { get label() { return tr('api.common.status.disabled') }, value: 0 },
]

export const APP_NAME_MAX_LENGTH = 80
export const APP_REMARK_MAX_LENGTH = 255
export const APP_PER_PAGE_MAX = 100

/** 新建/编辑的可写字段白名单，多传键即 422，所以在 api 层过滤 */
function toWriteBody(data: {
  name: string
  scope?: string[]
  daily_quota?: number
  remark?: string
}): Record<string, unknown> {
  const body: Record<string, unknown> = { name: data.name.trim() }
  if (data.scope !== undefined) body.scope = data.scope
  if (data.daily_quota !== undefined) body.daily_quota = Number(data.daily_quota)
  if (data.remark !== undefined) body.remark = data.remark.trim()
  return body
}

export async function fetchOpenAppList(params: {
  page?: number
  per_page?: number
  status?: number
}): Promise<{ items: OpenAppItem[]; total: number }> {
  const query: Record<string, number> = {
    page: params.page ?? 1,
    per_page: Math.min(params.per_page ?? 20, APP_PER_PAGE_MAX),
  }
  if (params.status !== undefined) query.status = params.status

  const data = (await http.get<V11OpenAppList>('/admin/open-apps', {
    params: query,
  })) as unknown as V11OpenAppList
  return {
    items: data.items || [],
    total: Number(data.pagination?.total || 0),
  }
}

export function createOpenApp(data: {
  name: string
  scope?: string[]
  daily_quota?: number
  remark?: string
}) {
  return http.post<OpenAppItem>('/admin/open-apps', toWriteBody(data))
}

export function updateOpenApp(
  id: number,
  data: { name: string; scope?: string[]; daily_quota?: number; remark?: string },
) {
  return http.put<OpenAppItem>(`/admin/open-apps/${encodeURIComponent(String(id))}`, toWriteBody(data))
}

export function updateOpenAppStatus(id: number, status: number) {
  return http.put<OpenAppItem>(`/admin/open-apps/${encodeURIComponent(String(id))}/status`, { status })
}

/** 响应里的 app_secret 是新明文，仅此一次 */
export function resetOpenAppSecret(id: number) {
  return http.post<OpenAppItem>(`/admin/open-apps/${encodeURIComponent(String(id))}/reset-secret`, {})
}

export function deleteOpenApp(id: number) {
  return http.delete<unknown>(`/admin/open-apps/${encodeURIComponent(String(id))}`)
}

/** 15C 逐日用量点：`date` 为 `YYYYMMDD` 字符串，数组由近到远 */
export type OpenAppUsagePoint = { date: string; used: number; rejected: number }

/** 后端允许 1–90，页面只给这三档 */
export const APP_USAGE_DAYS_OPTIONS = [7, 30, 90] as const
export const APP_USAGE_DAYS_DEFAULT = 7

export async function fetchOpenAppUsage(id: number, days: number): Promise<OpenAppUsagePoint[]> {
  const data = (await http.get<{ items?: OpenAppUsagePoint[] }>(
    `/admin/open-apps/${encodeURIComponent(String(id))}/usage`,
    { params: { days: Number(days) } },
  )) as unknown as { items?: OpenAppUsagePoint[] }
  return data.items || []
}

/** 流水保留天数（config scope `open_app`，0–3650，0＝不自动清理，默认 90） */
export type OpenAppLogConfig = { log_retain_days: number }

export const APP_LOG_RETAIN_MIN = 0
export const APP_LOG_RETAIN_MAX = 3650
export const APP_LOG_RETAIN_DEFAULT = 90

export async function fetchOpenAppLogConfig(): Promise<OpenAppLogConfig> {
  const data = (await http.get<Partial<OpenAppLogConfig>>('/admin/config/open_app')) as unknown as Partial<
    OpenAppLogConfig
  >
  const days = Number(data?.log_retain_days)
  return { log_retain_days: Number.isFinite(days) ? days : APP_LOG_RETAIN_DEFAULT }
}

export function saveOpenAppLogConfig(days: number) {
  return http.put<OpenAppLogConfig>('/admin/config/open_app', { log_retain_days: Number(days) })
}
