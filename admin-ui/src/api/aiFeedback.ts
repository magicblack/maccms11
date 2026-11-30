/**
 * AI 找片反馈（v11 `GET /admin/ai-feedback`，）：前台对回答的评价（`feedback`，up/down）与报错（`bug_report`），只读。
 * 可按 `kind` / `rating` / `response_id` 过滤，多余查询键 422。
 */
import { http } from '@/adapters/http'

export type AiFeedbackKind = 'feedback' | 'bug_report'
export type AiFeedbackRating = 'up' | 'down'

export type AiFeedbackRow = {
  id: number
  response_id: string
  kind: AiFeedbackKind
  rating: AiFeedbackRating | null
  reason: string
  detail: Record<string, unknown>
  user_id: number
  answer: string
  created_at: string
  updated_at: string
}

type V11List = {
  items: AiFeedbackRow[]
  pagination: { page: number; per_page: number; total: number }
}

export async function fetchAiFeedbackList(params: {
  page?: number
  per_page?: number
  kind?: AiFeedbackKind
  rating?: AiFeedbackRating
  response_id?: string
}): Promise<{ items: AiFeedbackRow[]; total: number }> {
  const data = (await http.get<V11List>('/admin/ai-feedback', {
    params: {
      page: params.page ?? 1,
      per_page: params.per_page ?? 20,
      kind: params.kind,
      rating: params.rating,
      response_id: String(params.response_id || '').trim() || undefined,
    },
  })) as unknown as V11List
  return {
    items: data.items || [],
    total: Number(data.pagination?.total || 0),
  }
}
