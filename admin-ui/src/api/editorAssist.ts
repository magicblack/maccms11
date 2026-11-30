/**
 * 编辑器 AI 代理：`POST /admin/ai/editor-assist`。
 * 非流式；UEditor 对话框通过 driverRequest 桥接本端点。
 */
import { http } from '@/adapters/http'
import { ApiError } from '@/adapters/http/types'

export type EditorAssistResult = {
  text: string
}

/** UEditor dialogs/ai 期望的回调形状（非流式时只调 onFinish） */
export type UeditorAiDriverParam = {
  systemPromptText?: string
  promptText?: string
  onStream?: (res: { code: number; msg: string; data?: { text: string } }) => void
  onFinish: (res: { code: number; msg: string; data?: { text: string } }) => void
}

export function postEditorAssist(systemPrompt: string, userPrompt: string) {
  return http.post<EditorAssistResult>('/admin/ai/editor-assist', {
    system_prompt: systemPrompt || '',
    user_prompt: userPrompt || '',
  })
}

export function ueditorAiDriverRequest(param: UeditorAiDriverParam) {
  postEditorAssist(param.systemPromptText || '', param.promptText || '')
    .then((data) => {
      param.onFinish({ code: 0, msg: 'ok', data: { text: data?.text || '' } })
    })
    .catch((err: unknown) => {
      const msg =
        err instanceof ApiError
          ? err.message
          : err instanceof Error
            ? err.message
            : 'request failed'
      param.onFinish({ code: -1, msg })
    })
}

/** 挂到 window / UE，供 UEditor AI 对话框跨 iframe 发现（对齐 v10 桥接） */
export function installUeditorAiBridge() {
  const w = window as Window & {
    __MACCMS_UE_AI_DRIVER_REQUEST__?: typeof ueditorAiDriverRequest
    UE?: { __MACCMS_UE_AI_DRIVER_REQUEST__?: typeof ueditorAiDriverRequest }
    UEDITOR_CONFIG?: {
      ai?: { driverRequest?: typeof ueditorAiDriverRequest; driver?: string }
      aiProxyUrl?: string
    }
  }
  w.__MACCMS_UE_AI_DRIVER_REQUEST__ = ueditorAiDriverRequest
  w.UEDITOR_CONFIG = w.UEDITOR_CONFIG || {}
  w.UEDITOR_CONFIG.ai = w.UEDITOR_CONFIG.ai || {}
  w.UEDITOR_CONFIG.ai.driver = 'ProxyOnly'
  w.UEDITOR_CONFIG.ai.driverRequest = ueditorAiDriverRequest
  w.UEDITOR_CONFIG.aiProxyUrl = '/admin/ai/editor-assist'
  if (w.UE) {
    w.UE.__MACCMS_UE_AI_DRIVER_REQUEST__ = ueditorAiDriverRequest
  }
}
