/**
 * 邮件通道（v11 `admin-mail` 标签 + 通用 `config` 端点，契约
 * `docs/contracts/admin-mail.md`，阶段 10 任务包 10B）。
 *
 * 三个入口：
 * - `GET/PUT /admin/config/mail`      配置（复用阶段 1 的通用 config scope）
 * - `POST /admin/config/mail/test`    连通性测试
 * - `GET /admin/mail-logs`            发信台账（只读）
 */
import type { MailTestRequest } from '@/api/generated/models/mailTestRequest'
import type { MailLogItem } from '@/api/generated/models/mailLogItem'
import type { V11Data } from '@/api/generated/helpers'
import { adminMailLogList, adminMailTest } from '@/api/generated/endpoints/admin-mail'
import { http } from '@/adapters/http'
import { tr } from '@/api/i18nLabels'

/** 服务端读取敏感字段时回显的固定掩码（`SecretMask::MASK`）。 */
export const MAIL_SECRET_MASK = '********'

export type V11MailConfig = {
  driver: string
  host: string
  port: number
  encryption: '' | 'ssl' | 'tls' | 'auto'
  username: string
  password: string
  from_address: string
  from_name: string
  verify_code_rate_max: number
  verify_code_rate_window: number
  verify_code_ttl_seconds: number
  verify_code_max_attempts: number
  hourly_limit: number
  template_override_enabled: boolean
  template_verify_register_subject: string
  template_verify_register_body: string
  template_verify_find_password_subject: string
  template_verify_find_password_body: string
  template_verify_bind_subject: string
  template_verify_bind_body: string
  template_notify_copy_subject: string
  template_notify_copy_body: string
  unsubscribe_secret: string
  test_rate_max: number
  test_rate_window: number
  test_to: string
  template_test_subject: string
  template_test_body: string
}

/**
 * 驱动下拉。合法集合的唯一权威在后端 `MailDriverRegistry`（首批只有 `smtp`），
 * 未登记的值 `PUT` 会 422 `mail_driver_invalid`；这里只是把已知值做成可选列表。
 * 空串 = 不启用（v10 `email.type` 为空，）：发验证码 403 `mail_not_configured`。
 */
export const MAIL_DRIVER_OPTIONS = [
  { get label() { return tr('api.common.status.none') }, value: '' },
  { label: 'SMTP', value: 'smtp' },
]

export const MAIL_ENCRYPTION_OPTIONS = [
  { get label() { return tr('api.mail.secureAuto') }, value: 'auto' },
  { get label() { return tr('api.mail.securePlain') }, value: '' },
  { get label() { return tr('api.mail.secureSsl') }, value: 'ssl' },
  { label: 'TLS（STARTTLS）', value: 'tls' },
]

/** 台账筛选：`type` 0=邮件 1=短信（短信驱动属 10C）。 */
export const MAIL_LOG_TYPE_OPTIONS = [
  { get label() { return tr('api.mail.typeMail') }, value: 0 },
  { get label() { return tr('api.mail.typeSms') }, value: 1 },
]

/** 台账筛选：`status` 0=待发/失败 1=已发送。 */
export const MAIL_LOG_STATUS_OPTIONS = [
  { get label() { return tr('api.mail.pendingOrFailed') }, value: 0 },
  { get label() { return tr('api.mail.sent') }, value: 1 },
]

/** 验证码场景（10B 只交付注册与找回两个）。 */
export const MAIL_SCENE_OPTIONS = [
  { get label() { return tr('api.mail.register') }, value: 'register' },
  { get label() { return tr('api.mail.findPass') }, value: 'find_password' },
]

export function mailSceneLabel(value: string | undefined | null): string {
  if (!value) return '—'
  return MAIL_SCENE_OPTIONS.find((o) => o.value === value)?.label || value
}

export function mailLogTypeLabel(value: number | string | undefined): string {
  return Number(value) === 1 ? tr('api.mail.typeSms') : tr('api.mail.typeMail')
}

export function mailLogStatusLabel(value: number | string | undefined): string {
  return Number(value) === 1 ? tr('api.mail.sent') : tr('api.mail.pendingOrFailed')
}

/** 连通性测试的失败原因分类（后端不回显任何凭据） */
export const MAIL_TEST_REASON_LABEL: Record<string, string> = {
  get ok() { return tr('api.common.sentOk') },
  get timeout() { return tr('api.mail.timeout') },
  get client_error() { return tr('api.mail.clientError') },
  get server_error() { return tr('api.mail.serverError') },
  get connection_failed() { return tr('api.mail.connectionFailed') },
  get host_blocked() { return tr('api.mail.hostBlocked') },
  get test_environment_blocked() { return tr('api.mail.testEnvBlocked') },
  get not_configured() { return tr('api.mail.notConfigured') },
}

/* v11 OpenAPI ↔ UI */

export function fetchMailConfig() {
  return http.get<V11MailConfig>('/admin/config/mail')
}

/**
 * 保存配置。**只提交改动过的键**（局部更新）。
 *
 * 两个 secret 字段（`password`/`unsubscribe_secret`）读取时回显掩码，原样提交即
 * 表示「不修改」；要清空就提交空串。这里不做任何转换，把掩码原样带上即可。
 */
/** 表单以短文本收集的数值键（口径：数值用 a-input，**类型转换放 api 层**） */
const NUMERIC_KEYS = [
  'port',
  'verify_code_rate_max',
  'verify_code_rate_window',
  'verify_code_ttl_seconds',
  'verify_code_max_attempts',
  'hourly_limit',
  'test_rate_max',
  'test_rate_window',
] as const

/** 表单以单选（'0'/'1'）收集的布尔键 */
const BOOLEAN_KEYS = ['template_override_enabled'] as const

/** 表单字符串 → 接口类型（数值转 number、布尔转 boolean；空串按 0 处理） */
function coerce(patch: Record<string, unknown>): Record<string, unknown> {
  const body: Record<string, unknown> = { ...patch }
  for (const key of NUMERIC_KEYS) {
    if (key in body && typeof body[key] === 'string') body[key] = body[key] === '' ? 0 : Number(body[key])
  }
  for (const key of BOOLEAN_KEYS) {
    if (key in body && typeof body[key] === 'string') body[key] = body[key] === '1'
  }
  return body
}

export function saveMailConfig(patch: Record<string, unknown>) {
  return http.put<V11MailConfig>('/admin/config/mail', coerce(patch) as Partial<V11MailConfig>)
}

/**
 * 连通性测试：同步发一封测试邮件到 `to`。
 * 返回 `ok=false` 时 `reason` 是失败分类，**不含任何凭据**，可直接展示。
 */
/** `to` 为空时不传，服务端改用已保存的 `mail.test_to`。 */
export async function testMail(to: string) {
  const body: MailTestRequest = to ? { to } : {}
  return (await adminMailTest(body)) as unknown as V11Data<{ ok: boolean; reason: string }>
}

export type MailLogRow = MailLogItem & { created_ts: number }

export type MailLogQuery = {
  target?: string
  scene?: string
  type?: number
  status?: number
  /** `YYYY-MM-DD`，契约要求成对出现且区间 ≤ 90 天 */
  from?: string
  to?: string
}

function isoToUnix(iso: string | null | undefined): number {
  if (!iso) return 0
  const d = new Date(iso)
  return Number.isNaN(d.getTime()) ? 0 : Math.floor(d.getTime() / 1000)
}

export async function fetchMailLogList(
  params?: MailLogQuery & { page?: number; limit?: number },
): Promise<{ list: MailLogRow[]; total: number; page: number; limit: number }> {
  const page = params?.page ?? 1
  const limit = params?.limit ?? 20
  const query: Record<string, string | number> = { page, per_page: limit }
  if (params?.target) query.target = params.target
  if (params?.scene) query.scene = params.scene
  if (params?.type !== undefined) query.type = params.type
  if (params?.status !== undefined) query.status = params.status
  // `from`/`to` 必须成对，单给一个后端会 422
  if (params?.from && params?.to) {
    query.from = params.from
    query.to = params.to
  }

  const data = (await adminMailLogList(query)) as unknown as V11Data<{
    items: MailLogItem[]
    pagination: { page: number; per_page: number; total: number }
  }>
  const pg = data.pagination
  return {
    list: (data.items || []).map((item) => ({ ...item, created_ts: isoToUnix(item.created_at) })),
    total: pg?.total ?? 0,
    page: pg?.page ?? page,
    limit: pg?.per_page ?? limit,
  }
}
