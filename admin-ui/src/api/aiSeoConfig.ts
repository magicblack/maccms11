/**
 * AI SEO（`GET/PUT /admin/config/ai_seo`，#87-D / ）。
 * 页面嵌套根 `ai_seo`（网站参数页 config_aiseo tab 与同字段表）。
 */
import {
  fetchFlatScopeForUi,
  saveFlatScope,
  type FlatScopeFieldSpec,
} from '@/api/flatUiConfigScope'

export const AI_SEO_SCOPE_SPEC: FlatScopeFieldSpec = {
  scope: 'ai_seo',
  nestKey: 'ai_seo',
  title: 'api.config.aiSeo',
  boolKeys: ['enabled', 'auto_generate', 'template_inject'],
  intKeys: { timeout: 20 },
  stringKeys: {
    provider: 'openai',
    model: 'gpt-4o-mini',
    api_base: 'https://api.openai.com/v1',
  },
  secretKeys: ['api_key'],
}

export function fetchAiSeoConfigForUi() {
  return fetchFlatScopeForUi(AI_SEO_SCOPE_SPEC)
}

export function saveAiSeo(payload: Record<string, unknown>) {
  return saveFlatScope(AI_SEO_SCOPE_SPEC, payload)
}
