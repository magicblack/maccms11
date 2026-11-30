/**
 * AI 标注与 SEO 建议（v11 `admin-ai-suggestions` 标签，阶段 16 任务包 16D）。
 *
 * 对的是 **用户组「AI标注」那个待采纳队列页**（v10 `ai_annotation`），不是系统组的
 * 「AI 标注设置」配置页（那个走 `config.ai_content`，见 `api/aiContentConfig.ts`）。
 *
 * 与 v10 的模型差异（页面排版要按 v11 走，别照搬 v10 的「内容级三行」）：
 * - v10 一行 = 一条内容的**一组字段**建议（tags/summary/type_id，采纳时可挑字段）；
 *   v11 一行 = **一个字段**的建议（`type` ∈ tag/summary/seo_title/seo_description），
 *   同一条内容会占多行；
 * - v11 多了 SEO 两类、撤销（reverted）与带令牌二次确认的批量采纳；分类建议（`type_id`）
 *   带置信度 `confidence`。
 *
 *  照 v10：「批量生成」不填内容 id 时服务端按 v10 `pickPending` 自动挑选；失败的建议可「重新生成」；
 * 列表不传 `status` 默认只看待采纳。
 *
 * 异步语义：入队返回的建议 `suggested_value` 为 `null`（AI 调用异步、惰性回填），
 * 此时采纳会得到 422 `ai_suggestion_not_ready` —— 页面必须能表达「排队中」。
 *
 * 本模块只放取值/枚举与数据获取，**不放展示文案**——文案走 `views.ai_annotation.*`。
 */
import type { AiSuggestion } from '@/api/generated/models/aiSuggestion'
import {
  adminAiSuggestionsAccept,
  adminAiSuggestionsBatchAccept,
  adminAiSuggestionsGenerate,
  adminAiSuggestionsIndex,
  adminAiSuggestionsRegenerate,
  adminAiSuggestionsReject,
  adminAiSuggestionsRevoke,
  adminAiSuggestionsStore,
} from '@/api/generated/endpoints/admin-ai-suggestions'

export type { AiSuggestion }

/** 建议类型（v11 是字段级建议；顺序即页面下拉顺序） */
export const AI_SUGGESTION_TYPES = ['tag', 'summary', 'type_id', 'seo_title', 'seo_description'] as const
export type AiSuggestionType = (typeof AI_SUGGESTION_TYPES)[number]

/** 批量生成缺省类型 = v10 一次标注产出的三类（服务端不传 `types` 时同此） */
export const AI_SUGGESTION_DEFAULT_GENERATE_TYPES: AiSuggestionType[] = ['tag', 'summary', 'type_id']

/** 建议状态；`reverted` 只能由撤销产生（窗口 `config.ai_content.revoke_window_minutes`）；`all` 仅作列表筛选，不按状态过滤 */
export const AI_SUGGESTION_STATUSES = ['pending', 'accepted', 'rejected', 'reverted', 'all'] as const
export type AiSuggestionStatus = (typeof AI_SUGGESTION_STATUSES)[number]

/** 内容类型：1=视频 2=文章 12=漫画 */
export const AI_SUGGESTION_MIDS = [1, 2, 12] as const

/** 入队结果的跳过原因（契约：`pending_exists` / `content_not_found` / `no_type_candidates`） */
export const AI_SUGGESTION_SKIP_REASONS = ['pending_exists', 'content_not_found', 'no_type_candidates'] as const

export type AiSuggestionQuery = {
  page?: number
  limit?: number
  mid?: number | ''
  rid?: string
  type?: string
  status?: string
}

export type AiSuggestionPage = {
  list: AiSuggestion[]
  total: number
  page: number
  limit: number
}

export type AiSuggestionEnqueueResult = {
  enqueued: number[]
  skipped: { rid: number; reason: string }[]
}

export type AiSuggestionBatchAcceptResult = {
  accepted: number[]
  failed: { id: number; error: string }[]
}

function toInt(value: string | number | undefined): number | undefined {
  if (value === undefined || value === '') return undefined
  const n = Number(value)
  return Number.isFinite(n) ? n : undefined
}

export async function fetchAiSuggestionList(query: AiSuggestionQuery = {}): Promise<AiSuggestionPage> {
  const data = (await adminAiSuggestionsIndex({
    page: query.page ?? 1,
    per_page: query.limit ?? 20,
    mid: toInt(query.mid) as 1 | 2 | 12 | undefined,
    rid: toInt(query.rid),
    type: (query.type || undefined) as AiSuggestionType | undefined,
    status: (query.status || undefined) as AiSuggestionStatus | undefined,
  })) as unknown as { items?: AiSuggestion[]; pagination?: { total?: number; page?: number; per_page?: number } }
  return {
    list: data.items || [],
    total: data.pagination?.total ?? 0,
    page: data.pagination?.page ?? query.page ?? 1,
    limit: data.pagination?.per_page ?? query.limit ?? 20,
  }
}

/**
 * 按内容范围批量入队（v10 的「批量生成」）。
 * `rids` 超过 `config.ai_content.batch_size` 会被 422 挡；已存在 pending 的条目进 `skipped`。
 */
export async function enqueueAiSuggestions(payload: {
  mid: number
  type: AiSuggestionType
  rids: number[]
}): Promise<AiSuggestionEnqueueResult> {
  return (await adminAiSuggestionsStore(payload as never)) as unknown as AiSuggestionEnqueueResult
}

export type AiSuggestionGenerateResult = {
  enqueued: number[]
  skipped: { rid: number; type: string; reason: string }[]
}

/**
 * v10「批量生成」：`rids` 为空时服务端逐类型挑选尚无建议的已上架内容（id 倒序取 `batch_size` 条）；
 * 生成失败的待确认建议会就地重新生成。
 */
export async function generateAiSuggestions(payload: {
  mid: number
  types: AiSuggestionType[]
  rids?: number[]
}): Promise<AiSuggestionGenerateResult> {
  const body = { mid: payload.mid, types: payload.types, ...(payload.rids?.length ? { rids: payload.rids } : {}) }
  return (await adminAiSuggestionsGenerate(body as never)) as unknown as AiSuggestionGenerateResult
}

/** 重新生成失败的建议（v10 失败行的「重新生成」）；未失败的 422 `ai_suggestion_not_failed` */
export async function regenerateAiSuggestion(id: number): Promise<AiSuggestion> {
  return (await adminAiSuggestionsRegenerate(id)) as unknown as AiSuggestion
}

export async function acceptAiSuggestion(id: number): Promise<AiSuggestion> {
  return (await adminAiSuggestionsAccept(id)) as unknown as AiSuggestion
}

export async function rejectAiSuggestion(id: number): Promise<AiSuggestion> {
  return (await adminAiSuggestionsReject(id)) as unknown as AiSuggestion
}

export async function revokeAiSuggestion(id: number): Promise<AiSuggestion> {
  return (await adminAiSuggestionsRevoke(id)) as unknown as AiSuggestion
}

/**
 * 批量采纳（v11 取舍 1 的「二次确认」）。
 *
 * `confirm_token` 由列表接口随每条建议下发，服务端会按该建议**当前**的
 * `id|status|original_value|suggested_value` 重算校验：任意一条失配 → 整批 409
 * `ai_suggestion_batch_confirm_stale` 且**不做任何修改**（不是传个 true 就放行的确认）。
 * 因此调用方在 409 后必须**重新拉列表**让用户重新确认，不能自动重试。
 * `expected_count` 由这里按 `items.length` 填好，避免调用方传错。
 */
export async function batchAcceptAiSuggestions(
  items: { id: number; confirmToken: string }[],
): Promise<AiSuggestionBatchAcceptResult> {
  return (await adminAiSuggestionsBatchAccept({
    items: items.map((i) => ({ id: i.id, confirm_token: i.confirmToken })),
    expected_count: items.length,
  })) as unknown as AiSuggestionBatchAcceptResult
}
