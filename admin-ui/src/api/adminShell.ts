/**
 * 后台框架：清除缓存、锁屏解锁、心跳。
 */
import { http } from '@/adapters/http'

/** `POST /admin/cache/clear`（权限点 cache.clear）；不带请求体，否则后端 422 */
export function clearAdminCache() {
  return http.post<Record<string, unknown>>('/admin/cache/clear')
}

/** `POST /admin/auth/unlock`：校验当前管理员密码，错误 422 `admin_unlock_password_incorrect` */
export function unlockAdmin(password: string) {
  return http.post<Record<string, never>>('/admin/auth/unlock', { password })
}

/** 心跳：任意鉴权请求都会让服务端令牌滑动续期 7200 秒，取最轻的 `GET /admin/auth/me` */
export function adminHeartbeat() {
  return http.get<{ id: number }>('/admin/auth/me')
}
