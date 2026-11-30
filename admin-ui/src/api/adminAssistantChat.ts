/**
 * 后台助手：status + chat。
 * 路径来自 `docs/contracts/admin-assistant.md`。
 */
import { http } from '@/adapters/http'

export type AdminAssistantCitation = {
  file: string
  title: string
}

export type AdminAssistantHistoryItem = {
  role: 'user' | 'assistant'
  content: string
}

export type AdminAssistantStatus = {
  enabled: boolean
}

export type AdminAssistantChatResult = {
  reply: string
  citations: AdminAssistantCitation[]
}

export function fetchAssistantStatus() {
  return http.get<AdminAssistantStatus>('/admin/ai/assistant/status')
}

/**
 * `locale`/`menuLabels`：后台界面语言（契约 LangCode）与该语言下的侧栏菜单名，
 * 后端据此要求按界面语言回答、菜单路径只用这些名称（v10 `ADMIN_MENU_LABELS`）。
 */
export function chatAssistant(
  message: string,
  history: AdminAssistantHistoryItem[] = [],
  locale?: string,
  menuLabels: string[] = [],
) {
  return http.post<AdminAssistantChatResult>('/admin/ai/assistant/chat', {
    message,
    history,
    ...(locale ? { locale } : {}),
    ...(menuLabels.length ? { menu_labels: menuLabels } : {}),
  })
}
