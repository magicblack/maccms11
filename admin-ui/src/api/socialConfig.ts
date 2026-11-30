/**
 * 互动与社交配置（v11 `GET/PUT /admin/config/{scope}`）
 */
import { http } from '@/adapters/http'

export type SocialConfigScope =
  | 'comment'
  | 'social'
  | 'gbook'
  | 'danmaku'
  | 'chatroom'
  | 'pm'
  | 'share'
  | 'follow'
  | 'sse'

export function fetchSocialConfigScope<T extends Record<string, unknown>>(scope: SocialConfigScope) {
  return http.get<T>(`/admin/config/${scope}`)
}

export function saveSocialConfigScope<T extends Record<string, unknown>>(
  scope: SocialConfigScope,
  body: Partial<T>,
) {
  return http.put<T>(`/admin/config/${scope}`, body)
}
