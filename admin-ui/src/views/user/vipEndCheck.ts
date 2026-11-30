/**
 * 会员编辑抽屉保存前的付费组到期时间预检。
 *
 * v10 `common/model/User.php:120-145 saveData()`：`max(group_id)>2` 且到期时间不晚于当前时间时整条拒绝，什么都不写。
 * v11 的抽屉要串行发资料、状态、组、密码四个请求，所以在发任何请求之前先挡掉「付费组 + 到期时间为空或已过去」。
 * 控件值是服务器时区的墙钟时间，这里按浏览器本地时间比较——两地时区不同时只是近似，最终以后端
 * `user_vip_end_at_must_future` 为准（组请求排在最前，后端拒绝时资料与状态都还没写）。
 */

/** 会员组 id ≤ 2 是游客/默认会员（免费），> 2 是付费组。 */
export function hasPaidGroup(groupIds: number[]): boolean {
  return groupIds.some((id) => Number(id) > 2)
}

const WALL_CLOCK = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})(?::(\d{2}))?/

/** 到期时间（`YYYY-MM-DD HH:mm[:ss]`）是否晚于 `now`；空串或无法解析返回 false。 */
export function vipEndAtIsFuture(value: string | null | undefined, now: number = Date.now()): boolean {
  const m = WALL_CLOCK.exec(String(value || '').trim())
  if (!m) return false
  const at = new Date(+m[1], +m[2] - 1, +m[3], +m[4], +m[5], +(m[6] ?? 0)).getTime()
  return at > now
}

/** 付费组时到期时间必须晚于当前时间；免费组不检查。返回 true 表示可以保存。 */
export function vipEndAtAcceptable(groupIds: number[], vipEndAt: string | null | undefined, now: number = Date.now()): boolean {
  return !hasPaidGroup(groupIds) || vipEndAtIsFuture(vipEndAt, now)
}
