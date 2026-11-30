/** MacCMS 后台登录参数 */
export interface MacLoginParams {
  admin_name: string
  admin_pwd: string
  /** 后端开启后台登录验证码时必填（缺失/错误 422 `captcha_invalid`） */
  captcha_id?: string
  captcha_code?: string
}

/** 登录后用户信息 */
export interface MacUserInfo {
  admin_id?: number
  admin_name?: string
  username?: string
  avatar?: string
  /** 后端契约 LangCode（zh-Hans / zh-Hant / en / ja / ko / de / es / fr / pt） */
  lang?: string
}

/** 系统配置页 GET 响应 */
export interface SystemFormPageData {
  /** 页面标题的 i18n key（或字面文案）；由页面渲染时按当前语言翻译，不在取数时翻好 */
  title?: string
  config?: Record<string, unknown>
  meta?: Record<string, unknown>
  list?: Record<string, unknown>
  domain_list?: Record<string, Record<string, string>>
}
