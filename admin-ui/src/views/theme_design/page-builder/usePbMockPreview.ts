import { ref, watch, type ComputedRef, type Ref } from 'vue'
import { useDebounceFn } from '@vueuse/core'

/** v10 兼容层已下线：类型就地保留（v11 端点就绪后替换为 generated 类型） */
type PbBlock = {
  id: string
  /** kit 组件 id，如 vod_list */
  component?: string
  label: string
  enabled: boolean
  props?: Record<string, unknown>
}

type PreviewHtmlResult = {
  rev: number
  html: string
  css: string[]
}

/** 与前台编译的 `data-pb-path` 对齐：content 顶层块为 "0"、"1"… */
export function pathForBlockId(blocks: PbBlock[], id: string | null): string | null {
  if (!id) return null
  const list = blocks.filter((b) => b.enabled)
  const idx = list.findIndex((b) => b.id === id)
  return idx >= 0 ? String(idx) : null
}

export function blockIdForPath(blocks: PbBlock[], path: string | null): string | null {
  if (!path) return null
  const top = path.split('/')[0] || path
  let m = /^blocks\.(\d+)$/.exec(top)
  if (!m) m = /^(\d+)$/.exec(top)
  if (!m) return null
  const list = blocks.filter((b) => b.enabled)
  return list[Number(m[1])]?.id ?? null
}

/**
 * Mock 预览数据层。
 * v11 端点（themedesign/previewHtml、themedesign/saveDraft）就绪后接回：
 * 当前 fetchPreview 为 no-op，preview 保持空。
 */
export function usePbMockPreview(
  blocks: Ref<PbBlock[]>,
  selectedId: Ref<string | null>,
  ctx: Ref<{
    theme?: string
    route?: string
    siteTitle?: string
    navLinks?: { label: string; url: string }[]
    primaryColor?: string
    bg?: string
    text?: string
  }>,
  options?: {
    enabled?: Ref<boolean> | ComputedRef<boolean>
    debounceMs?: number
    /** debounce 后先 save 再 preview（v11 端点就绪后恢复） */
    persistDraft?: boolean
  },
) {
  const enabled = options?.enabled ?? ref(true)
  const preview = ref<PreviewHtmlResult>({ rev: 0, html: '', css: [] })
  const loading = ref(false)

  // v11 端点就绪后接回（当前不发请求）
  const fetchPreview = useDebounceFn(async () => {
    if (!enabled.value) return
  }, options?.debounceMs ?? 200)

  watch(blocks, () => fetchPreview(), { deep: true, immediate: true })
  watch(selectedId, () => fetchPreview())
  watch(ctx, () => fetchPreview(), { deep: true })

  return {
    preview,
    loading,
    refreshPreview: fetchPreview,
  }
}
