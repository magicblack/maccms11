import type { PropType } from 'vue'

/** 编辑器实例接口：只声明包装组件用到的方法，避免引入第三方类型；ready 事件回调即实例本身 */
export interface UeditorInstance {
  uid: number
  body: HTMLElement
  document: Document
  addListener: (name: string, handler: () => void) => void
  getContent: () => string
  setContent: (html: string) => void
  destroy?: () => void
  fireEvent?: (name: string) => void
  /** 编辑器内部的「服务端配置已加载」标记（`isServerConfigLoaded()` 读它） */
  _serverConfigLoaded?: boolean
}

/** 编辑器命名空间挂在 window.UE 上，卸载时用它回收实例 */
export interface UeditorNamespace {
  delEditor: (id: string) => void
  /** 编辑器实例表，按 `ueditorInstant{uid}` 存放，供编辑区 iframe 反向取用 */
  instants?: Record<string, UeditorInstance>
  /** 已加载的界面语言包，按语言代码存放（见 `lang.ts`） */
  I18N?: Record<string, unknown>
}

declare global {
  interface Window {
    UE?: UeditorNamespace
  }
}

/**
 * 编辑器 AI：默认开启，走 `POST /admin/ai/editor-assist`（Bearer，非流式）。
 * `enabled: false` 可关掉工具栏入口。
 */
export interface UeditorAiOptions {
  enabled?: boolean
  /** 兼容旧字段；实际请求由 `installUeditorAiBridge` 固定走 `/admin/ai/editor-assist` */
  proxyUrl?: string
  tokenUrl?: string
}

export const ueditorPlusProps = {
  modelValue: {
    type: String as PropType<string>,
    default: '',
  },
  height: {
    type: [Number, String] as PropType<number | string>,
    default: 320,
  },
  /** 正文为空时的占位文案 */
  placeholder: {
    type: String,
    default: '',
  },
  /** AI 助手挂载点，不传即关闭 */
  ai: {
    type: Object as PropType<UeditorAiOptions>,
    default: undefined,
  },
}
