/**
 * 异常访问检测与 IP 封禁（v11 `admin-security` 标签，阶段 17 任务包 17D）。
 *
 * 异常事件由 `php think anomaly:detect` 周期性写入，页面只读；封禁台账支持
 * 手动创建与软解封。列表响应**不含** `active` 字段——生效态用
 * `isIpBlockActive()` 自行判定（`revoked_at == null && expires_at > now`）。
 *
 * 本模块只放取值/枚举与数据获取，**不放展示文案**。
 */
import type { AccessAnomaly } from '@/api/generated/models/accessAnomaly'
import type { IpBlock } from '@/api/generated/models/ipBlock'
import type { IpBlockSource } from '@/api/generated/models/ipBlockSource'
import type { AdminUserAccessLogList200AllOfDataItemsItem } from '@/api/generated/models/adminUserAccessLogList200AllOfDataItemsItem'
import {
  adminAccessAnomaliesIndex,
  adminIpBlocksDestroy,
  adminIpBlocksIndex,
  adminIpBlocksStore,
  adminIpBlocksUnban,
  adminUserAccessLogDelete,
  adminUserAccessLogList,
} from '@/api/generated/endpoints/admin-security'
import type { MonitorAbnormalAccessItem } from '@/api/generated/models/monitorAbnormalAccessItem'
import type { MonitorAbnormalAccessPage } from '@/api/generated/models/monitorAbnormalAccessPage'
import { adminMonitorAccess } from '@/api/generated/endpoints/admin-monitor'

export type { AccessAnomaly, IpBlock, MonitorAbnormalAccessItem }

/** 五类异常检测类型（契约枚举；`err4` 为 #606 新增） */
export const ANOMALY_TYPES = ['high_frequency', 'sensitive_path', 'login_bruteforce', 'ua_anomaly', 'err4'] as const
export type AnomalyType = (typeof ANOMALY_TYPES)[number]

/** 三种处置方式（契约枚举） */
export const ANOMALY_DISPOSITIONS = ['block', 'throttle', 'ignore'] as const
export type AnomalyDisposition = (typeof ANOMALY_DISPOSITIONS)[number]

/** 封禁来源（契约枚举） */
export const IP_BLOCK_SOURCES = ['auto', 'manual'] as const
export type IpBlockSourceValue = (typeof IP_BLOCK_SOURCES)[number]

/** 手动封禁有效期下限/上限（秒，契约 `duration_seconds`） */
export const IP_BLOCK_DURATION_MIN = 60
export const IP_BLOCK_DURATION_MAX = 2592000

export type AccessAnomalyQuery = {
  page?: number
  limit?: number
  type?: AnomalyType | ''
  disposition?: AnomalyDisposition | ''
  ipOrSegment?: string
  from?: string
  to?: string
}

export type IpBlockQuery = {
  page?: number
  limit?: number
  source?: IpBlockSourceValue | ''
  /** 1=仅生效中，0=已失效，空=全部 */
  active?: 0 | 1 | ''
}

export type AccessAnomalyPage = {
  list: AccessAnomaly[]
  total: number
  page: number
  limit: number
}

export type IpBlockPage = {
  list: IpBlock[]
  total: number
  page: number
  limit: number
}

export type CreateIpBlockInput = {
  ipOrCidr: string
  /** ：可空 */
  reason?: string
  durationSeconds?: number
  /** 永久封禁（与 `durationSeconds` 互斥； 异常访问页照 v10 永久封禁） */
  permanent?: boolean
}

/** 会员风控日志的 10 种动作（契约枚举，同 v10 `UserAccessLog::$actions`） */
export const USER_ACCESS_ACTIONS = ['login', 'login_fail', 'register', 'play', 'down', 'fav', 'want', 'buy', 'api_token', 'comment'] as const
export type UserAccessAction = (typeof USER_ACCESS_ACTIONS)[number]

/** 风控日志每页上限（同 v10，） */
export const USER_ACCESS_LOG_MAX_PER_PAGE = 200

export type UserAccessLogRow = AdminUserAccessLogList200AllOfDataItemsItem

export type UserAccessLogQuery = {
  page?: number
  limit?: number
  userId?: number | null
  action?: UserAccessAction | ''
  ip?: string
  userName?: string
  anonymized?: 0 | 1 | ''
}

export type UserAccessLogPage = {
  list: UserAccessLogRow[]
  total: number
  page: number
  limit: number
}

/** 封禁是否仍生效（勿读列表里的 `active`——那只是查询参数） */
export function isIpBlockActive(row: Pick<IpBlock, 'revoked_at' | 'expires_at'>): boolean {
  if (row.revoked_at != null) return false
  const exp = new Date(row.expires_at).getTime()
  return !Number.isNaN(exp) && exp > Date.now()
}

export async function fetchAccessAnomalyList(query: AccessAnomalyQuery = {}): Promise<AccessAnomalyPage> {
  const data = (await adminAccessAnomaliesIndex({
    page: query.page ?? 1,
    per_page: query.limit ?? 20,
    type: query.type || undefined,
    disposition: query.disposition || undefined,
    ip_or_segment: query.ipOrSegment || undefined,
    from: query.from || undefined,
    to: query.to || undefined,
  })) as unknown as { items?: AccessAnomaly[]; pagination?: { total?: number; page?: number; per_page?: number } }
  return {
    list: data.items || [],
    total: data.pagination?.total ?? 0,
    page: data.pagination?.page ?? query.page ?? 1,
    limit: data.pagination?.per_page ?? query.limit ?? 20,
  }
}

export async function fetchIpBlockList(query: IpBlockQuery = {}): Promise<IpBlockPage> {
  const data = (await adminIpBlocksIndex({
    page: query.page ?? 1,
    per_page: query.limit ?? 20,
    source: (query.source || undefined) as IpBlockSource | undefined,
    active: query.active === '' || query.active === undefined ? undefined : query.active,
  })) as unknown as { items?: IpBlock[]; pagination?: { total?: number; page?: number; per_page?: number } }
  return {
    list: data.items || [],
    total: data.pagination?.total ?? 0,
    page: data.pagination?.page ?? query.page ?? 1,
    limit: data.pagination?.per_page ?? query.limit ?? 20,
  }
}

export async function createIpBlock(input: CreateIpBlockInput): Promise<IpBlock> {
  return (await adminIpBlocksStore({
    ip_or_cidr: input.ipOrCidr.trim(),
    reason: (input.reason ?? '').trim(),
    duration_seconds: input.durationSeconds,
    permanent: input.permanent,
  })) as unknown as IpBlock
}

/** 按目标解封，幂等：没有生效封禁时 `revoked=0` */
export async function unbanIp(ipOrCidr: string): Promise<number> {
  const data = (await adminIpBlocksUnban({ ip_or_cidr: ipOrCidr.trim() })) as unknown as { revoked?: number }
  return data?.revoked ?? 0
}

export async function fetchUserAccessLogList(query: UserAccessLogQuery = {}): Promise<UserAccessLogPage> {
  const limit = Math.min(query.limit ?? 20, USER_ACCESS_LOG_MAX_PER_PAGE)
  const data = (await adminUserAccessLogList({
    page: query.page ?? 1,
    per_page: limit,
    user_id: query.userId ?? undefined,
    action: query.action || undefined,
    ip: query.ip?.trim() || undefined,
    user_name: query.userName?.trim() || undefined,
    anonymized: query.anonymized === '' || query.anonymized === undefined ? undefined : query.anonymized,
  })) as unknown as { items?: UserAccessLogRow[]; pagination?: { total?: number; page?: number; per_page?: number } }
  return {
    list: data.items || [],
    total: data.pagination?.total ?? 0,
    page: data.pagination?.page ?? query.page ?? 1,
    limit: data.pagination?.per_page ?? limit,
  }
}

/** 删除风控日志：传 id 列表删所选；`'all'` 清空 */
export async function deleteUserAccessLogs(target: number[] | 'all'): Promise<number> {
  const body = target === 'all' ? { all: true as const } : { ids: target }
  const data = (await adminUserAccessLogDelete(body)) as unknown as { deleted?: number }
  return data?.deleted ?? 0
}

/** v10 异常访问页的时间窗（小时，契约 1..168）与等级（0 低 / 1 中 / 2 高） */
export const ABNORMAL_ACCESS_HOURS = [1, 24, 168] as const
export const ABNORMAL_ACCESS_PER_PAGE = 30
/** 超出 IP 追踪基数的聚合项：不是真实 IP，不能封禁 */
export const ABNORMAL_ACCESS_OVERFLOW_IP = '__overflow'

export interface AbnormalAccessQuery {
  hours?: number
  level?: 0 | 1 | 2
  page?: number
}

export interface AbnormalAccessResult {
  list: MonitorAbnormalAccessItem[]
  total: number
  page: number
  bannedCount: number
  trackEnabled: boolean
}

/** `GET /admin/monitor/access`：按 IP 汇总的异常访问，每页固定 30 条 */
export async function fetchAbnormalAccess(query: AbnormalAccessQuery = {}): Promise<AbnormalAccessResult> {
  const data = (await adminMonitorAccess({
    hours: query.hours ?? 24,
    level: query.level,
    page: query.page ?? 1,
  })) as unknown as MonitorAbnormalAccessPage
  return {
    list: data.items || [],
    total: data.pagination?.total ?? 0,
    page: data.pagination?.page ?? query.page ?? 1,
    bannedCount: data.banned_count ?? 0,
    trackEnabled: data.track_enabled === true,
  }
}

export async function revokeIpBlock(id: number): Promise<void> {
  await adminIpBlocksDestroy(id)
}
