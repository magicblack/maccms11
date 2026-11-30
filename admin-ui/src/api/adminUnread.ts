/**
 * 后台顶栏未读提醒：所有登录管理员可调，返回值按权限过滤。
 */
import { http } from '@/adapters/http'

export type UnreadKind = 'comment' | 'gbook' | 'report' | 'playfail'

export interface UnreadCounts {
  counts: Partial<Record<UnreadKind, number>>
  total: number
}

/** `GET /admin/unread` */
export function fetchUnreadCounts() {
  return http.get<UnreadCounts>('/admin/unread')
}

/** `POST /admin/unread/read`：无该类权限 403 */
export function markUnreadRead(kind: UnreadKind) {
  return http.post<UnreadCounts>('/admin/unread/read', { kind })
}
