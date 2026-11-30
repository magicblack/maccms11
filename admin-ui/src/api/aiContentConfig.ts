/**
 * AI 标注/SEO 建议运行参数（v11 `GET/PUT /admin/config/ai_content`，
 * 阶段 16D +  / #87-D 扩键）。
 *
 * 页面「标注与建议」区块读写本 scope；模型服务区仍走全局 `ai`（16C）。
 * secret `api_key`：掩码原样提交 = 未改；空串 = 清空。
 *
 * ：填了 `api_key` 时 AI 标注与建议走本 scope 的服务商（`provider` 决定驱动，`api_base` 为空用内置地址），
 * 否则整条回退全局 `ai`。设置页的模型候选与测试连接走 `GET /admin/ai/content/models`、`POST /admin/ai/content/test`。
 */
import { http } from '@/adapters/http'
import { adminAiContentModels, adminAiContentTest } from '@/api/generated/endpoints/admin-ai-suggestions'
import type { AiContentModelListItemsItem } from '@/api/generated/models/aiContentModelListItemsItem'
import type { AiContentTestResult } from '@/api/generated/models/aiContentTestResult'
import type { AiContentConfig } from '@/api/generated/models/aiContentConfig'
import type { AiContentConfigUpdate } from '@/api/generated/models/aiContentConfigUpdate'
import { FLAT_SCOPE_SECRET_MASK } from '@/api/flatUiConfigScope'

export type { AiContentConfig as V11AiContentConfig, AiContentConfigUpdate }

export const AI_CONTENT_SECRET_MASK = FLAT_SCOPE_SECRET_MASK

/** 九种输出语言 */
export const AI_CONTENT_LANGUAGES = ['zh-cn', 'zh-tw', 'en-us', 'ko-kr', 'ja-jp', 'de-de', 'fr-fr', 'es-es', 'pt-pt'] as const

/** 六个服务商（顺序照 v10 插件设置页） */
export const AI_CONTENT_PROVIDERS = ['claude', 'openai', 'gemini', 'deepseek', 'qwen', 'glm'] as const
export type AiContentProvider = (typeof AI_CONTENT_PROVIDERS)[number]

export type { AiContentModelListItemsItem as AiContentModelOption, AiContentTestResult }

export function isAiContentProvider(v: unknown): v is AiContentProvider {
  return (AI_CONTENT_PROVIDERS as readonly unknown[]).includes(v)
}

function bool01(v: unknown): string {
  return v === true || v === 1 || v === '1' ? '1' : '0'
}

function parseBool(v: unknown): boolean {
  return v === true || v === 1 || v === '1'
}

function parseIntOr(v: unknown, fallback: number): number {
  const n = Number(v)
  return Number.isFinite(n) ? Math.trunc(n) : fallback
}

/** 契约 → 页面扁平键（与 configaicontent 的 contentFields 同级，无嵌套） */
export function v11AiContentToUi(cfg: AiContentConfig): Record<string, unknown> {
  return {
    enabled: bool01(cfg.enabled),
    use_ai_search_credentials: bool01(cfg.use_ai_search_credentials),
    provider: cfg.provider ?? 'openai',
    model: cfg.model ?? '',
    api_base: cfg.api_base ?? '',
    api_key: cfg.api_key ?? '',
    timeout: String(cfg.timeout ?? 20),
    max_tokens: String(cfg.max_tokens ?? 2000),
    batch_size: String(cfg.batch_size ?? 20),
    auto_adopt_empty: bool01(cfg.auto_adopt_empty),
    revoke_window_minutes: String(cfg.revoke_window_minutes ?? 60),
    language: cfg.language ?? 'zh-cn',
    prompt_video: cfg.prompt_video ?? '',
    prompt_article: cfg.prompt_article ?? '',
    prompt_topic: cfg.prompt_topic ?? '',
  }
}

export function uiAiContentToV11Update(ui: Record<string, unknown>): AiContentConfigUpdate {
  const body: AiContentConfigUpdate = {}
  const src = ui || {}
  if ('enabled' in src) body.enabled = parseBool(src.enabled)
  if ('use_ai_search_credentials' in src) {
    body.use_ai_search_credentials = parseBool(src.use_ai_search_credentials)
  }
  if ('provider' in src) body.provider = String(src.provider ?? 'openai') as AiContentConfigUpdate['provider']
  if ('model' in src) body.model = String(src.model ?? '')
  if ('api_base' in src) body.api_base = String(src.api_base ?? '')
  if ('api_key' in src) {
    const raw = String(src.api_key ?? '')
    if (raw !== AI_CONTENT_SECRET_MASK) body.api_key = raw
  }
  if ('timeout' in src) body.timeout = parseIntOr(src.timeout, 20)
  if ('max_tokens' in src) body.max_tokens = parseIntOr(src.max_tokens, 2000)
  if ('batch_size' in src) body.batch_size = parseIntOr(src.batch_size, 20)
  if ('auto_adopt_empty' in src) body.auto_adopt_empty = parseBool(src.auto_adopt_empty)
  if ('revoke_window_minutes' in src) {
    body.revoke_window_minutes = parseIntOr(src.revoke_window_minutes, 60)
  }
  if ('language' in src) body.language = String(src.language ?? 'zh-cn') as AiContentConfigUpdate['language']
  for (const key of ['prompt_video', 'prompt_article', 'prompt_topic'] as const) {
    if (key in src) body[key] = String(src[key] ?? '')
  }
  return body
}

export function fetchAiContentConfig() {
  return http.get<AiContentConfig>('/admin/config/ai_content')
}

export function saveAiContentConfig(body: AiContentConfigUpdate) {
  return http.put<AiContentConfig>('/admin/config/ai_content', body)
}

export function fetchAiContentConfigForUiPage() {
  return fetchAiContentConfig().then(v11AiContentToUi)
}

export async function saveAiContentFromUi(ui: Record<string, unknown>) {
  await saveAiContentConfig(uiAiContentToV11Update(ui))
}

/** 服务商的模型候选（v10 `getAvailableModels()`）；只是候选，模型名仍可手填 */
export async function fetchAiContentModels(provider: AiContentProvider): Promise<AiContentModelListItemsItem[]> {
  const data = (await adminAiContentModels({ provider })) as unknown as { items?: AiContentModelListItemsItem[] }
  return data.items || []
}

/** 用已保存的 `ai_content` 通道测试连接（每分钟 3 次） */
export async function testAiContentConnection(): Promise<AiContentTestResult> {
  return (await adminAiContentTest()) as unknown as AiContentTestResult
}
