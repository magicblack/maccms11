import { clearV11Token, http, setV11Token } from '@/adapters/http'
import { adminAdminUpdate } from '@/api/generated/endpoints/admin-admins'
import type { MacLoginParams, MacUserInfo } from './types'

export type LoginResult = MacUserInfo & {
  token?: string
}

/** 图形验证码（`GET /api/captcha`，免鉴权）。`image` 是 data URI，可直接塞 `<img src>`。 */
export type CaptchaChallenge = {
  captcha_id: string
  image: string
}

export async function fetchCaptcha(): Promise<CaptchaChallenge> {
  return http.get<CaptchaChallenge>('/api/captcha', { skipAuth: true })
}

/** 登录页引导：插件 ext + 是否须图形验证码（`GET /admin/auth/login-page`，免鉴权） */
export async function fetchAdminLoginPageBootstrap(): Promise<{
  ext: Record<string, unknown>
  captcha_required: boolean
}> {
  // `httpRequest` 已解包信封，返回的是 `data` 本体（不是 `{ status, data }`）
  const data = await http.get<{
    ext?: Record<string, unknown>
    captcha_required?: boolean
  }>('/admin/auth/login-page', { skipAuth: true })
  return {
    ext: (data.ext ?? {}) as Record<string, unknown>,
    captcha_required: Boolean(data.captcha_required),
  }
}

/** 登录（`/admin/auth/login` + `/admin/auth/me`） */
export async function loginApi(params: MacLoginParams): Promise<LoginResult> {
  // `captcha_id`/`captcha_code` 是否必填由后端 `config.security.admin_login_verify`
  // 决定（默认关）；开启时缺失/错误会 422 `captcha_invalid`，登录页据此把验证码
  // 那块显示出来让站长重试。
  const auth = await http.post<{ token: string; expires_in: number }>(
    '/admin/auth/login',
    {
      name: params.admin_name,
      password: params.admin_pwd,
      ...(params.captcha_id ? { captcha_id: params.captcha_id } : {}),
      ...(params.captcha_code ? { captcha_code: params.captcha_code } : {}),
    },
    { skipAuth: true },
  )
  setV11Token(auth.token)
  const me = await http.get<{ id: number; name: string; auth: string[]; lang: string }>(
    '/admin/auth/me',
  )
  return {
    admin_id: me.id,
    admin_name: me.name,
    username: me.name,
    lang: me.lang,
    token: auth.token,
  }
}

/** 管理员改自己的界面语言（`PUT /admin/admins/{id}` 的 `lang` 键，只写单键） */
export function updateMyLang(adminId: number, langCode: string) {
  return adminAdminUpdate(adminId, { lang: langCode })
}

/** 登出（本地状态优先；远端失败不阻断退出） */
export async function logoutApi(): Promise<void> {
  try {
    await http.post('/admin/auth/logout')
  } catch {
    /* 后端不可用 / token 已失效：仍清除本地 token */
  } finally {
    clearV11Token()
  }
}

/** 管理员自助改密（成功后全部 token 立即失效，需重新登录） */
export function updateAdminPassword(oldPassword: string, newPassword: string) {
  return http.put<null>('/admin/auth/password', {
    old_password: oldPassword,
    new_password: newPassword,
  })
}
