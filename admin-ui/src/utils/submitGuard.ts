/**
 * 后台全局防连点（ 方案 B1）。
 *
 * 在 `window` 的**捕获阶段**监听 `click`：命中「提交类按钮」时，同一个按钮元素在 {@link SUBMIT_GUARD_WINDOW_MS}
 * 内的第二次点击被 `preventDefault()` + `stopImmediatePropagation()` 拦下。捕获阶段先于按钮自身（Vue / antd）的监听器执行，
 * 所以被拦的点击到不了任何业务处理函数；`preventDefault()` 同时拦住 `type="submit"` 的原生表单提交，
 * 在输入框里按回车触发的那次合成点击也经过这里。
 *
 * 为什么不放在按钮组件里：`<a-button>` 由 unplugin-vue-components 在编译期直接引入 antd `Button`，
 * `plugins/antd.ts` 注册的全局 `AButton` 包装在模板里并不生效；antd 弹窗页脚、`Modal.confirm`、气泡确认框的按钮也是 antd 内部渲染的。
 * 捕获阶段的一个监听器能一次覆盖全部这些路径，不用逐页改。
 *
 * 只拦「双击」这一类：请求超过时间窗仍在途时的再次点击由请求层兜底（`adapters/http/inflight.ts`）。
 * 某个提交类按钮确实需要快速连点时，在它或它的祖先元素上加 `data-submit-guard="off"`；
 * 不在默认名单里的按钮需要防连点时加 `data-submit-guard`。
 *
 * 本文件不依赖任何模块，便于 `node --experimental-strip-types` 直接测试（tests/js/admin-ui-submit-guard.test.mjs）。
 */

/** 同一按钮两次被接受的点击之间的最小间隔（毫秒）。 */
export const SUBMIT_GUARD_WINDOW_MS = 300

/** 提交类按钮：原生提交按钮、antd 主按钮 / 危险按钮、弹窗页脚、确认框与气泡确认框的按钮、显式声明的按钮。 */
export const SUBMIT_GUARD_SELECTOR = [
  'button[type="submit"]',
  '.ant-btn-primary',
  '.ant-btn-dangerous',
  '.ant-modal-footer .ant-btn',
  '.ant-modal-confirm-btns .ant-btn',
  '.ant-popconfirm-buttons .ant-btn',
  '[data-submit-guard]',
].join(', ')

/** 退出防连点（按钮自身或任一祖先）。 */
export const SUBMIT_GUARD_OPT_OUT_SELECTOR = '[data-submit-guard="off"]'

interface GuardElement {
  closest: (selector: string) => GuardElement | null
  disabled?: boolean
}

export interface SubmitGuardOptions {
  windowMs?: number
  now?: () => number
}

export interface SubmitGuard {
  /** 这次点击是否应被拦下；返回 `false` 时把它记为「被接受的点击」。 */
  shouldBlock: (target: unknown) => boolean
}

function isGuardElement(target: unknown): target is GuardElement {
  return typeof target === 'object' && target !== null && typeof (target as GuardElement).closest === 'function'
}

export function createSubmitGuard(options: SubmitGuardOptions = {}): SubmitGuard {
  const windowMs = options.windowMs ?? SUBMIT_GUARD_WINDOW_MS
  const now = options.now ?? (() => Date.now())
  // 按按钮元素记录上次被接受的时刻；元素被卸载后随之回收。
  const lastAccepted = new WeakMap<object, number>()

  return {
    shouldBlock(target) {
      if (!isGuardElement(target)) return false
      const button = target.closest(SUBMIT_GUARD_SELECTOR)
      if (!button) return false
      if (button.closest(SUBMIT_GUARD_OPT_OUT_SELECTOR)) return false
      if (button.disabled === true) return false
      const t = now()
      const last = lastAccepted.get(button)
      if (last !== undefined && t - last < windowMs) return true
      lastAccepted.set(button, t)
      return false
    },
  }
}

/**
 * 安装到 `target`（默认 `window`）的捕获阶段。返回卸载函数。
 */
export function installSubmitGuard(target?: EventTarget, options: SubmitGuardOptions = {}): () => void {
  const host = target ?? window
  const guard = createSubmitGuard(options)
  const onClick = (event: Event): void => {
    if (guard.shouldBlock(event.target)) {
      event.preventDefault()
      event.stopImmediatePropagation()
    }
  }
  // 用对象形式 `{ capture: true }`：Node 22 的 EventTarget 对布尔第三参数的移除不生效（浏览器两种写法等价）。
  host.addEventListener('click', onClick, { capture: true })
  return () => host.removeEventListener('click', onClick, { capture: true })
}
