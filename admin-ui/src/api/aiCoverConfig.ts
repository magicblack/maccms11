/**
 * AI 封面（`GET/PUT /admin/config/ai_cover`，#87-D / ）。
 * 契约无 provider（固定 openai）；UI 不渲染该键。
 */
import {
  fetchFlatScopeForUi,
  saveFlatScope,
  type FlatScopeFieldSpec,
} from '@/api/flatUiConfigScope'

export const AI_COVER_SCOPE_SPEC: FlatScopeFieldSpec = {
  scope: 'ai_cover',
  nestKey: 'ai_cover',
  title: 'api.config.aiCover',
  boolKeys: ['enabled'],
  intKeys: { timeout: 120 },
  stringKeys: {
    model: 'gpt-image-1',
    api_base: 'https://api.openai.com/v1',
    size: '1024x1536',
    quality: 'medium',
    prompt_suffix: '',
  },
  secretKeys: ['api_key'],
}

export function fetchAiCoverConfigForUi() {
  return fetchFlatScopeForUi(AI_COVER_SCOPE_SPEC)
}

export function saveAiCover(payload: Record<string, unknown>) {
  return saveFlatScope(AI_COVER_SCOPE_SPEC, payload)
}
