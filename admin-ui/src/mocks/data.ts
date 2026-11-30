/** Mock 登录账号（VITE_ENABLE_MOCK=true 时生效） */
export const MOCK_ADMIN = {
  admin_name: 'admin',
  admin_pwd: '123456',
} as const

export const MOCK_USER = {
  admin_id: 1,
  admin_name: 'admin',
  admin_auth: '*',
} as const
