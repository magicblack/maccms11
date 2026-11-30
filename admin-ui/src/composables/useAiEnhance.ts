/**
 * 编辑页普通文本字段的 AI 润色按钮。
 *
 * v10 `Aicontent::viewFilter()` 在影片/文章/专题编辑页的每个文本框、文本域后注入「✨ AI」按钮（`Aicontent.php:240-461`），
 * 点击后把润色结果写回该字段（`assets/js/aicontent.js:73-157`）。v11 照做：
 * - `GET /admin/ai/content/enhance` 的 `available=false`（插件未启用或没配凭据）时不放按钮；
 * - 在根节点内给 `data-testid` 以 `<模块>-` 开头的 `a-input`/`a-textarea` 判定，合格的在其后插按钮；切换 tab 后才渲染的字段由
 *   `MutationObserver` 补上；
 * - 读写走页面的 `editModel`（键名 = testid 的 `-` 换成 `_`，与 v10 字段名一致；不一致的由 `keyMap` 给出），只填回不保存；提示里可撤销。
 */
import { h, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { message } from 'ant-design-vue'
import { adminAiContentEnhance, adminAiContentEnhanceStatus } from '@/api/generated/endpoints/admin-ai-suggestions'
import { useI18n } from '@/hooks/useI18n'

export type AiEnhanceContentType = 'video' | 'article' | 'topic'

/** v10 `Aicontent.php` 注入时的排除词（按字段名子串匹配） */
const V10_SKIP = ['pic', 'img', 'thumb', 'screenshot', 'poster', 'url', 'play', 'down', 'from', 'server', 'color', 'letter', 'en_', '_en', 'sub', 'rel_', 'class', 'note', 'remarks']

/**  另行排除的 id、时间、排序、审核备注与技术字段（子串）与数字类字段（去掉模块前缀后的词头） */
const EXTRA_SKIP = ['_id', 'date', 'time', 'sort', 'tpl', 'pwd', 'score', 'remark']
const NUMERIC_FIELDS = ['total', 'serial', 'duration', 'trysee', 'points', 'hits', 'score', 'up', 'down', 'level']

/** 字段键（如 `vod_blurb`）是否放润色按钮 */
export function aiEnhanceEligible(key: string, prefix: string): boolean {
  if (!key.startsWith(`${prefix}_`)) return false
  // 排除词只匹配模块前缀之后的部分：v10 拿整个字段名匹配，`topic_*` 全部含 `pic`，专题页一个按钮都没有（v10 bug，issue 要求专题页有按钮）。
  // 两侧补 `_`，让 `en_`/`_en` 这类排除词与 v10 对 `vod_en` 的匹配形状一致。
  const name = key.slice(prefix.length + 1)
  const probe = `_${name}_`
  if (V10_SKIP.some((p) => probe.includes(p))) return false
  if (EXTRA_SKIP.some((p) => probe.includes(p))) return false
  // 数字类按词头匹配（`hits_day`、`points_detail` 同样排除）
  return !NUMERIC_FIELDS.some((n) => name === n || name.startsWith(`${n}_`))
}

/** v10：字段名含 content → 正文润色，否则按简介润色 */
export function aiEnhanceField(key: string): 'blurb' | 'content' {
  return key.includes('content') ? 'content' : 'blurb'
}

export function useAiEnhance(opts: {
  root: () => HTMLElement | null | undefined
  model: Record<string, unknown>
  prefix: 'vod' | 'art' | 'topic'
  contentType: AiEnhanceContentType
  titleKey: string
  /** testid 与 `editModel` 键名不是简单的 `-`→`_` 对应时在这里给出（如专题 `topic-seo-title` → `topic_title`） */
  keyMap?: Record<string, string>
}) {
  const { t } = useI18n()
  let observer: MutationObserver | null = null
  let disposed = false

  function decorate(root: HTMLElement) {
    root.querySelectorAll<HTMLElement>(`[data-testid^="${opts.prefix}-"]`).forEach((el) => {
      const isInput = el.tagName === 'INPUT' && (el as HTMLInputElement).type === 'text'
      const isArea = el.tagName === 'TEXTAREA'
      if ((!isInput && !isArea) || el.dataset.aiEnhance) return
      const testid = el.dataset.testid || ''
      const key = opts.keyMap?.[testid] ?? testid.replace(/-/g, '_')
      if (!aiEnhanceEligible(key, opts.prefix) || (el as HTMLInputElement).readOnly || (el as HTMLInputElement).disabled) return
      el.dataset.aiEnhance = '1'
      const anchor = el.closest<HTMLElement>('.ant-input-affix-wrapper, .ant-input-textarea-show-count') ?? el
      const btn = document.createElement('button')
      btn.type = 'button'
      // 手工插入的节点拿不到 antd 的 CSS-in-JS 哈希类，样式写在行内
      btn.className = 'mac-ai-enhance-btn'
      btn.dataset.testid = `ai-enhance-${el.dataset.testid}`
      btn.title = t('views.common.aiEnhance.title')
      btn.textContent = '✨ AI'
      btn.style.cssText =
        'margin-top:4px;padding:0 8px;height:24px;font-size:12px;line-height:22px;cursor:pointer;' +
        'color:#1677ff;background:#fff;border:1px solid #91caff;border-radius:4px;'
      btn.addEventListener('click', () => void run(key, btn))
      anchor.insertAdjacentElement('afterend', btn)
    })
  }

  async function run(key: string, btn: HTMLButtonElement) {
    const before = String(opts.model[key] ?? '')
    if (!before.trim()) {
      message.warning(t('views.common.aiEnhance.writeFirst'))
      return
    }
    btn.disabled = true
    btn.textContent = '⌛'
    try {
      const res = (await adminAiContentEnhance({
        draft: before,
        field: aiEnhanceField(key),
        title: String(opts.model[opts.titleKey] ?? '').trim(),
        content_type: opts.contentType,
      })) as unknown as { text: string }
      opts.model[key] = res.text
      const msgKey = `ai-enhance-${key}`
      message.success({
        key: msgKey,
        duration: 8,
        content: () =>
          h('span', [
            t('views.common.aiEnhance.done'),
            h(
              'a',
              {
                style: 'margin-left:8px',
                'data-testid': 'ai-enhance-undo',
                onClick: () => {
                  opts.model[key] = before
                  message.destroy(msgKey)
                },
              },
              t('views.common.aiEnhance.undo'),
            ),
          ]),
      })
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.aiEnhance.failed'))
    } finally {
      btn.disabled = false
      btn.textContent = '✨ AI'
    }
  }

  // 根节点可能在加载完成后才渲染（或随加载态重建），按根节点变化重新挂观察器。
  const available = ref(false)
  watch(
    () => (available.value ? opts.root() : null),
    (root) => {
      observer?.disconnect()
      observer = null
      if (!root || disposed) return
      decorate(root)
      observer = new MutationObserver(() => decorate(root))
      observer.observe(root, { childList: true, subtree: true })
    },
    { flush: 'post' },
  )

  onMounted(async () => {
    try {
      const status = (await adminAiContentEnhanceStatus()) as unknown as { available: boolean }
      available.value = status.available && !disposed
    } catch {
      // 拿不到状态就不放按钮
    }
  })

  onBeforeUnmount(() => {
    disposed = true
    observer?.disconnect()
  })
}
