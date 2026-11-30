/** MacCMS 后台 JSON 响应契约（与 PHP 控制器一致） */
export interface MacApiResponse<T = unknown> {
  code: number
  msg: string
  data: T
}

export interface MacAdminUser {
  admin_id: number
  admin_name: string
  admin_auth?: string
}

export interface MacMenuModule {
  id: string
  title: string
  icon: string
  items: MacMenuLeaf[]
}

export interface MacMenuLeaf {
  id: string
  title: string
  controller: string
  action: string
  param: string
  icon: string
}
