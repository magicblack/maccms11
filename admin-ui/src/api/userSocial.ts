/**
 * 会员社交与分销统计（v11 `admin-user` 标签里 #252 的两个只读端点）。
 *
 * - `GET /admin/users/invites`（v10 `User::invite`）：邀请统计——只列 `invite_count > 0` 的会员，
 *   `invite_count` 降序、同数 `id` 降序，每人带最多 5 个被邀会员；`summary` 是全站口径，
 *   **不受 `wd` 影响**。
 * - `GET /admin/users/{id}/reward`（v10 `User::reward`）：某会员的三级分销统计——下线列表、
 *   各级下线数与累计返佣积分；`level` 不传列一二三级，传 1/2/3 只列该级（其它值 422）。
 *
 * 两条都要求 `user.read`，未知查询键一律 422，所以这里只发契约里有的参数。
 */
import {
  adminUserInviteStats,
  adminUserRewardStats,
} from '@/api/generated/endpoints/admin-user'
import type { AdminInviteStatsInvitee } from '@/api/generated/models/adminInviteStatsInvitee'
import type { AdminInviteStatsInviter } from '@/api/generated/models/adminInviteStatsInviter'
import type { AdminInviteStatsSummary } from '@/api/generated/models/adminInviteStatsSummary'
import type { AdminRewardStatsDownline } from '@/api/generated/models/adminRewardStatsDownline'
import type { AdminRewardStatsSummary } from '@/api/generated/models/adminRewardStatsSummary'
import type { Pagination } from '@/api/generated/models/pagination'
import type { V11Data } from '@/api/generated/helpers'

export type InviteStatInviter = AdminInviteStatsInviter
export type InviteStatInvitee = AdminInviteStatsInvitee
export type InviteStatSummary = AdminInviteStatsSummary
export type RewardStatDownline = AdminRewardStatsDownline
export type RewardStatSummary = AdminRewardStatsSummary

export async function fetchInviteStats(query: {
  page?: number
  limit?: number
  wd?: string
} = {}): Promise<{
  list: InviteStatInviter[]
  summary: InviteStatSummary | null
  total: number
  page: number
  limit: number
}> {
  const data = (await adminUserInviteStats({
    page: query.page ?? 1,
    per_page: query.limit ?? 20,
    wd: query.wd || undefined,
  })) as unknown as V11Data<{
    items?: InviteStatInviter[]
    pagination?: Pagination
    summary?: InviteStatSummary
  }>
  const pagination = data?.pagination
  return {
    list: Array.isArray(data?.items) ? data.items : [],
    summary: data?.summary ?? null,
    total: Number(pagination?.total) || 0,
    page: Number(pagination?.page) || query.page || 1,
    limit: Number(pagination?.per_page) || query.limit || 20,
  }
}

export async function fetchRewardStats(
  userId: number,
  query: { page?: number; limit?: number; level?: number; wd?: string } = {},
): Promise<{
  list: RewardStatDownline[]
  summary: RewardStatSummary | null
  total: number
  page: number
  limit: number
}> {
  const data = (await adminUserRewardStats(userId, {
    page: query.page ?? 1,
    per_page: query.limit ?? 20,
    level: query.level as 1 | 2 | 3 | undefined,
    // v10 `User::reward()` 的 `wd`：按下线用户名模糊匹配
    wd: String(query.wd ?? '').trim() || undefined,
  })) as unknown as V11Data<{
    items?: RewardStatDownline[]
    pagination?: Pagination
    summary?: RewardStatSummary
  }>
  const pagination = data?.pagination
  return {
    list: Array.isArray(data?.items) ? data.items : [],
    summary: data?.summary ?? null,
    total: Number(pagination?.total) || 0,
    page: Number(pagination?.page) || query.page || 1,
    limit: Number(pagination?.per_page) || query.limit || 20,
  }
}
