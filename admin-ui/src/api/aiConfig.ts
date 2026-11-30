/**
 * AI 基础设施配置（v11 `GET/PUT /admin/config/ai`，阶段 16 任务包 16C）。
 *
 * 这是**模型服务**那一层：驱动、接口地址、密钥、模型名、超时/令牌上限，
 * 以及两道「防止一次循环 bug 烧钱」的闸门（按日调用次数与按日花费）。
 * 16D 的 AI 标注/SEO 建议靠它产出——`secret`/`endpoint`/`model` 为空时
 * 建议永远停在「排队中…」（采纳会 422 `ai_suggestion_not_ready`）。
 *
 * 契约要点（页面必须守住）：
 * - `secret` 非空时读取回显固定占位 `********`；**提交这个占位串原样视为「未修改」**，
 *   真正改密钥要提交新的明文（留空同样不改）——所以保存时「没动过的密钥不进 patch」；
 * - `driver` 只认 `AiDriverRegistry` 登记过的值（`openai_compatible`、`anthropic`、`gemini`），
 *   未登记 422 `ai_driver_invalid`；
 * - `endpoint` 保存前过 SSRF 静态校验（字面量私网/回环/链路本地/保留地址一律 422
 *   `ai_endpoint_blocked`）；
 * - 数值下限都是 1（`daily_call_limit`/`daily_spend_limit_cents` **刻意不支持 0＝不限**）。
 *
 * 本模块只放取值与数据获取，**不放展示文案**——文案走 `views.system.configaicontent.*`。
 */
import { http } from '@/adapters/http'

export type V11AiConfig = {
  driver: string
  endpoint: string
  secret: string
  model: string
  timeout_seconds: number
  max_output_tokens: number
  daily_call_limit: number
  daily_spend_limit_cents: number
  cost_per_1k_output_tokens_cents: number
  prompt_template: string
  prompt_version: string
  /** ：会员 AI 用量（出厂关闭 = 不限、不扣） */
  member_quota_enabled: boolean
  member_quota_daily: number
  /** 每项 `<组 id>:<额度>` */
  member_quota_groups: string[]
  /** ：会员文生图（出厂关闭）与语音转写（端点或密钥为空 = 未配置） */
  member_image_enabled: boolean
  member_image_prompt_max: number
  member_image_concurrency: number
  asr_endpoint: string
  asr_secret: string
  asr_model: string
  asr_max_bytes: number
  asr_max_seconds: number
  /** ：AI 片单生成（出厂关闭；视觉模型为空 = 图片模式不可用） */
  playlist_enabled: boolean
  playlist_max_items: number
  playlist_concurrency: number
  playlist_vision_model: string
}

export type AiConfigPatch = Partial<V11AiConfig>

/** 密钥读取时的固定占位串；提交它等于「不修改」 */
export const AI_SECRET_MASK = '********'

/** 已登记的驱动值（新增驱动时同步这里与 `AiDriverRegistry::DRIVERS`） */
export const AI_DRIVER_VALUES = ['openai_compatible', 'anthropic', 'gemini'] as const

/**
 * 契约里的取值范围/长度（**只放数据，不放文案**）。
 *
 * 前端拿它做提交前自检，把「注定 422 的输入」挡在本地；后端仍是权威，
 * 这里只是省一次往返与一次误导性的错误提示。数值下限都是 1——
 * `daily_call_limit`/`daily_spend_limit_cents` **刻意不支持 0＝不限**。
 */
export const AI_CONFIG_LIMITS = {
  endpoint: { maxLength: 255 },
  model: { maxLength: 100 },
  secret: { maxLength: 255 },
  prompt_version: { maxLength: 40 },
  prompt_template: { maxLength: 4000 },
  timeout_seconds: { min: 1, max: 120 },
  max_output_tokens: { min: 1, max: 32000 },
  daily_call_limit: { min: 1, max: 1000000 },
  daily_spend_limit_cents: { min: 1, max: 100000000 },
  cost_per_1k_output_tokens_cents: { min: 0, max: 1000000 },
  member_quota_daily: { min: 0, max: 1000000 },
  member_image_prompt_max: { min: 1, max: 2000 },
  member_image_concurrency: { min: 1, max: 20 },
  asr_endpoint: { maxLength: 255 },
  asr_secret: { maxLength: 255 },
  asr_model: { maxLength: 100 },
  asr_max_bytes: { min: 1024, max: 26214400 },
  asr_max_seconds: { min: 1, max: 600 },
  playlist_max_items: { min: 1, max: 50 },
  playlist_concurrency: { min: 1, max: 10 },
  playlist_vision_model: { maxLength: 100 },
} as const

/** `member_quota_groups` 每项的格式（同后端 `item_pattern`）与条数上限 */
export const AI_MEMBER_QUOTA_GROUP_PATTERN = /^[0-9]{1,10}:[0-9]{1,7}$/
export const AI_MEMBER_QUOTA_GROUPS_MAX = 100

/** AI 标注运行参数的取值范围（`config.ai_content`，16D + #39） */
export const AI_CONTENT_LIMITS = {
  batch_size: { min: 1, max: 100 },
  revoke_window_minutes: { min: 1, max: 10080 },
  content_timeout: { min: 5, max: 300 },
  content_max_tokens: { min: 256, max: 32000 },
} as const

/** 只认十进制整数（页面数值走短文本口径，别把 1.5 / 1e3 / ' 20 ' 当合法） */
export function isIntegerInRange(raw: unknown, min: number, max: number): boolean {
  const s = String(raw ?? '').trim()
  if (!/^\d+$/.test(s)) return false
  const n = Number(s)
  return n >= min && n <= max
}

/**
 * 提交前自检用：判断地址是否明显指向本机/内网/保留段。
 *
 * 契约的 SSRF 校验由后端做（`ai_endpoint_blocked`），这里只覆盖**字面量**里最常见的几类，
 * 让站长在本地就被拦住而不是等 422；域名解析到内网这种后端才能判，不在这里猜。
 */
export function looksLikePrivateEndpoint(raw: unknown): boolean {
  const s = String(raw ?? '').trim()
  if (!s) return false
  let host = ''
  try {
    host = new URL(s).hostname.toLowerCase()
  } catch {
    return false // 连 URL 都解析不了的交由后端判（多半是格式问题）
  }
  if (host === 'localhost' || host.endsWith('.localhost')) return true
  if (host === '::1' || host === '[::1]') return true
  if (host === '0.0.0.0') return true
  const ipv4 = host.match(/^(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3})$/)
  if (!ipv4) return false
  const [a, b] = [Number(ipv4[1]), Number(ipv4[2])]
  if (a === 127 || a === 10 || a === 0) return true
  if (a === 192 && b === 168) return true
  if (a === 172 && b >= 16 && b <= 31) return true
  if (a === 169 && b === 254) return true
  return false
}

export function fetchAiConfig() {
  return http.get<V11AiConfig>('/admin/config/ai')
}

/** 只提交改动过的键；`secret` 未改动时不要放进 patch（会被当占位串忽略，但少一次歧义） */
export function saveAiConfig(patch: AiConfigPatch) {
  return http.put<V11AiConfig>('/admin/config/ai', patch)
}
