/**
 * 先把 UEditor 的两个脚本加载完再挂 `VueUeditorWrap`。
 *
 * wrap 自己加载依赖：脚本没回来之前组件就被卸载（还没加载完就离开页面）时，它在 nextTick 里照样
 * `container.value.id = …`，抛 `Cannot set properties of null (setting 'id')`。由这里预加载，并给 wrap 传
 * `editorDependenciesChecker`，wrap 就不再自己异步加载，挂上即初始化。
 */
let pending: Promise<void> | null = null

export function ueditorScriptsReady(): boolean {
  const w = window as Window & { UEDITOR_CONFIG?: Record<string, unknown> }
  return !!(w.UE && typeof (w.UE as { getEditor?: unknown }).getEditor === 'function' && w.UEDITOR_CONFIG && Object.keys(w.UEDITOR_CONFIG).length)
}

function loadScript(src: string): Promise<void> {
  return new Promise((resolve, reject) => {
    const el = document.createElement('script')
    el.src = src
    el.onload = () => resolve()
    el.onerror = () => reject(new Error(`load fail ${src}`))
    document.head.appendChild(el)
  })
}

/** 同一页面只加载一次；失败后清掉缓存，下次挂载再试 */
export function ensureUeditorScripts(homeUrl: string): Promise<void> {
  if (ueditorScriptsReady()) return Promise.resolve()
  if (!pending) {
    // 有先后：ueditor.all.js 读 ueditor.config.js 写进的 UEDITOR_CONFIG
    pending = loadScript(`${homeUrl}ueditor.config.js`)
      .then(() => loadScript(`${homeUrl}ueditor.all.js`))
      .catch((error) => {
        pending = null
        throw error
      })
  }
  return pending
}
