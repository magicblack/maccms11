import type { UeditorInstance, UeditorNamespace } from './props'

/** 卸载前把正文写回 v-model；失败静默（DOM 可能已摘） */
export function readEditorHtml(editor: UeditorInstance | null): string | null {
  if (!editor) {
    return null
  }
  try {
    const html = editor.getContent()
    return typeof html === 'string' ? html : null
  } catch {
    return null
  }
}

export const LATE_INSTANT_CLEANUP_MS = 3000

/**
 * 销毁 UEditor 实例。
 * 须在宿主容器仍挂在文档时调用；任何异常吞掉，避免控制台 TypeError。
 */
export function disposeUeditorInstance(
  editorId: string,
  editor: UeditorInstance | null,
  ue: UeditorNamespace | undefined = typeof window !== 'undefined' ? window.UE : undefined,
): void {
  const uid = editor?.uid
  // 还没 ready 就离开时拿不到 instance（uid 未知），按 key 找出实例表里属于这个编辑器的条目；destroy 会清空实例属性，须先找
  const instants = ue?.instants
  const lateKeys = Object.keys(instants ?? {}).filter((k) => {
    const item = instants?.[k] as (UeditorInstance & { key?: string }) | undefined
    return item !== editor && item?.key === editorId
  })
  const lateItems = lateKeys.map((k) => instants?.[k])

  try {
    if (editor && typeof editor.destroy === 'function') {
      editor.destroy()
    } else if (ue && typeof ue.delEditor === 'function') {
      ue.delEditor(editorId)
    }
  } catch {
    // 容器已脱离文档时 UEditor 内部会访问 parentNode/offsetWidth，不得冒泡到控制台
  }

  try {
    if (typeof uid === 'number' && instants) {
      delete instants[`ueditorInstant${uid}`]
    }
  } catch {
    // ignore
  }

  // 未 ready 的实例：编辑区 iframe 可能还在加载，它的内联脚本会回头 `UE.instants[…]._setup()`，立即删掉会让它抛
  // `reading '_setup'`；等一会儿再摘（仍指向同一个对象才删，避免误删同 key 的新实例）
  if (lateKeys.length && instants) {
    setTimeout(() => {
      lateKeys.forEach((k, i) => {
        if (instants[k] === lateItems[i]) delete instants[k]
      })
    }, LATE_INSTANT_CLEANUP_MS)
  }
}
