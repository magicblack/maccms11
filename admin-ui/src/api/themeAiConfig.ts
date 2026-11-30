/**
 * 主题 AI（`GET/PUT /admin/config/theme_ai`，#87-D / ）。
 */
import {
  fetchFlatScopeForUi,
  saveFlatScope,
  type FlatScopeFieldSpec,
} from '@/api/flatUiConfigScope'

export const THEME_AI_SCOPE_SPEC: FlatScopeFieldSpec = {
  scope: 'theme_ai',
  nestKey: 'theme_ai',
  title: 'api.config.themeAi',
  boolKeys: ['enabled'],
  intKeys: {
    timeout: 60,
    max_tokens: 4000,
  },
  stringKeys: {
    provider: 'openai',
    model: 'claude-haiku-4-5-20251001',
    api_base: '',
    image_api_base: '',
    image_model: 'gpt-image-1',
  },
  secretKeys: ['api_key', 'image_api_key'],
}

export function fetchThemeAiConfigForUi() {
  return fetchFlatScopeForUi(THEME_AI_SCOPE_SPEC)
}

export function saveThemeAi(payload: Record<string, unknown>) {
  return saveFlatScope(THEME_AI_SCOPE_SPEC, payload)
}
