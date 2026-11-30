/**
 * AI 内容同步生成与批量生成：
 * `POST /admin/ai/content/generate`（每分钟 20 次）、`POST /admin/ai/content/batch`（每分钟 5 次，ids 截到 `batch_size`）。
 *
 * 结果只返回、不改内容；`content_id>0` 与批量会在 AI 内容任务看板留下任务。本模块只放取值与数据获取，文案走 `views.ai_task.*`。
 */
import { adminAiContentBatch, adminAiContentGenerate } from '@/api/generated/endpoints/admin-ai-suggestions'
import type { AiContentBatchResult } from '@/api/generated/models/aiContentBatchResult'
import type { AiContentBatchResultItemsItem } from '@/api/generated/models/aiContentBatchResultItemsItem'
import type { AiContentGenerateRequestData } from '@/api/generated/models/aiContentGenerateRequestData'
import type { AiContentGenerateResult } from '@/api/generated/models/aiContentGenerateResult'

export type { AiContentBatchResult, AiContentBatchResultItemsItem, AiContentGenerateRequestData, AiContentGenerateResult }

export const AI_CONTENT_TYPES = ['video', 'article', 'topic'] as const
export type AiContentType = (typeof AI_CONTENT_TYPES)[number]

export async function generateAiContent(contentType: AiContentType, data: AiContentGenerateRequestData): Promise<AiContentGenerateResult> {
  return (await adminAiContentGenerate({ content_type: contentType, content_id: 0, data })) as unknown as AiContentGenerateResult
}

export async function batchGenerateAiContent(contentType: AiContentType, ids: number[]): Promise<AiContentBatchResult> {
  return (await adminAiContentBatch({ content_type: contentType, ids })) as unknown as AiContentBatchResult
}

/** 解析「1, 2 3」这类输入为去重的正整数 id；有非法项返回 null */
export function parseIdList(raw: string): number[] | null {
  const parts = raw.split(/[\s,，]+/).filter((p) => p !== '')
  if (!parts.length || parts.some((p) => !/^[1-9]\d{0,9}$/.test(p))) return null
  return [...new Set(parts.map(Number))]
}

/** v10 「全部复制」的文本格式（`assets/js/aicontent.js:345-357`）：三行，标签以 `, ` 连接 */
export function copyAllText(labels: { seoTitle: string; description: string; tags: string }, r: { seo_title: string; description: string; tags: string[] }): string {
  return `${labels.seoTitle}${r.seo_title}\n${labels.description}${r.description}\n${labels.tags}${r.tags.join(', ')}`
}
