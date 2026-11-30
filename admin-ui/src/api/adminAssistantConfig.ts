/**
 * 后台助手（`GET/PUT /admin/config/admin_assistant`，#87-D / ）。
 */
import {
  fetchFlatScopeForUi,
  saveFlatScope,
  type FlatScopeFieldSpec,
} from '@/api/flatUiConfigScope'

export const ADMIN_ASSISTANT_SCOPE_SPEC: FlatScopeFieldSpec = {
  scope: 'admin_assistant',
  nestKey: 'admin_assistant',
  title: 'api.config.adminAssistant',
  boolKeys: ['enabled', 'use_ai_search_credentials', 'include_env_snapshot'],
  intKeys: {
    timeout: 45,
    max_tokens: 1200,
    rate_per_minute: 20,
    retrieve_chunks: 8,
  },
  stringKeys: {
    access_scope: 'all',
    provider: 'openai',
    model: '',
    api_base: '',
  },
  secretKeys: ['api_key'],
}

export function fetchAdminAssistantConfigForUi() {
  return fetchFlatScopeForUi(ADMIN_ASSISTANT_SCOPE_SPEC)
}

export function saveAdminAssistant(payload: Record<string, unknown>) {
  return saveFlatScope(ADMIN_ASSISTANT_SCOPE_SPEC, payload)
}
