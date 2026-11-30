/**
 * 短信通道配置（v11 `config.sms` scope，阶段 10 任务包 10C）。
 *
 * 14 个键；`access_key_secret`、`tencent_v5_appkey` 是 secret 字段（读取回显 `********`，原样回写
 * 视为「不修改」）。驱动须是 `SmsDriverRegistry` 登记值（当前 `aliyun` /
 * `tencent` / `tencent_v5`），未登记 422 `sms_driver_invalid`。`tencent_v5` 是腾讯云旧版接口
 * （v10 `Qcloud.php`，SDK AppID + AppKey，）。
 */
import { ApiError, HttpError, http } from '@/adapters/http'
import { tr } from '@/api/i18nLabels'

export const SMS_SECRET_MASK = '********'

/** 空串 = 不启用（v10 出厂 `sms.type=''`，）：发验证码 403 `sms_not_configured`。 */
export const SMS_DRIVER_OPTIONS = [
  { get label() { return tr('api.common.status.none') }, value: '' },
  { get label() { return tr('api.smsConfig.aliyun') }, value: 'aliyun' },
  { get label() { return tr('api.smsConfig.tencent') }, value: 'tencent' },
  { label: 'views.system.configsms.driverTencentV5', value: 'tencent_v5' },
]

export type SmsFieldKind = 'select' | 'text' | 'secret' | 'number'

export type SmsFieldDef = {
  key: string
  label: string
  kind: SmsFieldKind
  tip?: string
  /** 透传到控件的 data-testid，供自动化定位 */
  testid: string
}

/** 字段定义与类型转换**同源**（口径：数值用短文本、转换放 api 层） */
export const SMS_FIELDS: SmsFieldDef[] = [
  { key: 'driver', get label() { return tr('api.smsConfig.driver') }, kind: 'select', testid: 'sms-driver' },
  { key: 'access_key_id', label: 'AccessKeyId / SecretId', kind: 'text', testid: 'sms-access-key-id' },
  {
    key: 'access_key_secret',
    label: 'AccessKeySecret / SecretKey',
    kind: 'secret',
    get tip() { return tr('api.common.secretTip') },
    testid: 'sms-access-key-secret',
  },
  { key: 'app_id', get label() { return tr('api.smsConfig.appId') }, kind: 'text', testid: 'sms-app-id' },
  {
    key: 'tencent_v5_appkey',
    label: 'views.system.configsms.tencentV5Appkey',
    kind: 'secret',
    tip: 'views.system.configsms.tencentV5AppkeyTip',
    testid: 'sms-tencent-v5-appkey',
  },
  { key: 'sign_name', get label() { return tr('api.smsConfig.signName') }, kind: 'text', testid: 'sms-sign-name' },
  { key: 'template_code_register', get label() { return tr('api.smsConfig.tplRegister') }, kind: 'text', testid: 'sms-template-register' },
  { key: 'template_code_bind', get label() { return tr('api.smsConfig.tplBind') }, kind: 'text', testid: 'sms-template-bind' },
  {
    key: 'template_code_find_password',
    get label() { return tr('api.smsConfig.tplFindPass') },
    kind: 'text',
    testid: 'sms-template-find-password',
  },
  { key: 'verify_code_ttl_seconds', get label() { return tr('api.smsConfig.ttl') }, kind: 'number', tip: '60–3600', testid: 'sms-ttl' },
  {
    key: 'verify_code_max_attempts',
    get label() { return tr('api.smsConfig.maxAttempts') },
    kind: 'number',
    tip: '1–20',
    testid: 'sms-max-attempts',
  },
  { key: 'verify_code_rate_max', get label() { return tr('api.smsConfig.rateMax') }, kind: 'number', testid: 'sms-rate-max' },
  { key: 'verify_code_rate_window', get label() { return tr('api.smsConfig.rateWindow') }, kind: 'number', testid: 'sms-rate-window' },
  { key: 'hourly_limit', get label() { return tr('api.smsConfig.hourlyLimit') }, kind: 'number', testid: 'sms-hourly-limit' },
]

const NUMERIC_KEYS = SMS_FIELDS.filter((f) => f.kind === 'number').map((f) => f.key)

function toForm(cfg: Record<string, unknown>): Record<string, string> {
  const out: Record<string, string> = {}
  for (const def of SMS_FIELDS) {
    const raw = cfg[def.key]
    out[def.key] = raw === undefined || raw === null ? '' : String(raw)
  }
  return out
}

export async function fetchSmsConfig(): Promise<Record<string, string>> {
  return toForm((await http.get<Record<string, unknown>>('/admin/config/sms')) as Record<string, unknown>)
}

/** 只提交改动过的键；数值转 number（类型转换放 api 层） */
export async function saveSmsConfig(patch: Record<string, string>): Promise<Record<string, string>> {
  const body: Record<string, unknown> = { ...patch }
  for (const key of NUMERIC_KEYS) {
    if (key in body && typeof body[key] === 'string') {
      body[key] = body[key] === '' ? 0 : Number(body[key])
    }
  }
  return toForm((await http.put<Record<string, unknown>>('/admin/config/sms', body)) as Record<string, unknown>)
}

/* ── 连通性测试（阶段 13 任务包 13C） ── */

/**
 * 连通性测试的失败原因分类。后端只回分类、不回显任何凭据，这里再把它翻成页面
 * 文案——技术细节不上页面。
 */
export const SMS_TEST_REASON_LABEL: Record<string, string> = {
  get ok() { return tr('api.common.sentOk') },
  get timeout() { return tr('api.smsConfig.timeout') },
  get client_error() { return tr('api.smsConfig.clientError') },
  get server_error() { return tr('api.smsConfig.serverError') },
  get connection_failed() { return tr('api.smsConfig.connectionFailed') },
  get host_blocked() { return tr('api.smsConfig.hostBlocked') },
  get driver_invalid() { return tr('api.smsConfig.driverInvalid') },
  get not_configured() { return tr('api.smsConfig.notConfigured') },
}

export type SmsTestResult = { ok: boolean; reason: string }

/**
 * 模板变量：一行一条 `变量名=值`（也接受 `&` 分隔）。空行忽略，值两侧空白去除。
 */
export function parseSmsTemplateParams(text: string): Record<string, string> {
  const params: Record<string, string> = {}
  for (const chunk of text.split(/[\n&]/)) {
    const line = chunk.trim()
    if (!line) continue
    const at = line.indexOf('=')
    if (at <= 0) continue
    const name = line.slice(0, at).trim()
    if (name) params[name] = line.slice(at + 1).trim()
  }
  return params
}

/** 手机号口径：5–20 位数字（先在前端挡一次，避免明知必错的请求） */
export function isValidSmsPhone(to: string): boolean {
  return /^\d{5,20}$/.test(to)
}

/**
 * 连通性测试：同步发一条测试短信（不入队、不写台账）。返回 `ok=false` 时
 * `reason` 是失败分类。
 */
export async function testSmsConnection(
  to: string,
  templateCode: string,
  params: Record<string, string>,
): Promise<SmsTestResult> {
  const body: Record<string, unknown> = { to, template_code: templateCode }
  if (Object.keys(params).length) body.params = params

  return (await http.post<SmsTestResult>('/admin/config/sms/test', body)) as SmsTestResult
}

/** 测试失败（请求层面，非 `ok=false`）的页面提示。 */
export function smsTestErrorMessage(e: unknown): string {
  if (e instanceof ApiError) {
    switch (e.error) {
      case 'too_many_requests':
        return tr('api.smsConfig.tooFrequent')
      case 'forbidden':
        return tr('api.smsConfig.forbidden')
      default:
        return e.message || tr('api.smsConfig.testFailed')
    }
  }
  if (e instanceof HttpError) return tr('api.common.err.requestFailed')
  return e instanceof Error && e.message ? e.message : tr('api.smsConfig.testFailed')
}
