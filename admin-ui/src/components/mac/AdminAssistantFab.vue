<template>
  <Teleport to="body">
    <button
      ref="fabEl"
      type="button"
      class="mac-asst-fab"
      :class="{ 'mac-asst-fab--open': open, 'mac-asst-fab--dragging': dragging }"
      data-testid="admin-assistant-fab"
      :style="fabStyle"
      :title="open ? t('components.adminAssistant.close') : t('components.adminAssistant.open')"
      :aria-label="open ? t('components.adminAssistant.close') : t('components.adminAssistant.open')"
      :aria-expanded="open"
      @pointerdown="onFabPointerDown"
      @click="onFabClick"
      @dragstart.prevent
    >
      <span class="mac-asst-fab__icon mac-asst-fab__icon--q" aria-hidden="true">
        <img class="mac-asst-fab__img" :src="askAiIcon" alt="" width="48" height="48" draggable="false" />
      </span>
      <span class="mac-asst-fab__icon mac-asst-fab__icon--x" aria-hidden="true">×</span>
    </button>

    <Transition name="mac-asst-panel">
      <div
        v-if="open"
        class="mac-asst-panel"
        data-testid="admin-assistant-panel"
        role="dialog"
        aria-modal="true"
        :style="panelStyle"
        :aria-label="t('components.adminAssistant.title')"
      >
        <div class="mac-asst-panel__head">
          <div class="mac-asst-panel__brand">
            <img
              class="mac-asst-panel__badge"
              :src="askAiIcon"
              alt=""
              width="32"
              height="32"
              aria-hidden="true"
            />
            <div class="mac-asst-panel__titles">
              <span class="mac-asst-panel__title">{{ t('components.adminAssistant.title') }}</span>
              <span class="mac-asst-panel__sub">{{ t('components.adminAssistant.subtitle') }}</span>
            </div>
          </div>
          <button
            type="button"
            class="mac-asst-panel__close"
            :aria-label="t('components.adminAssistant.close')"
            @click="close"
          >
            ×
          </button>
        </div>

        <div ref="msgsEl" class="mac-asst-panel__msgs">
          <div v-if="disabledNote" class="mac-asst-disabled" data-testid="admin-assistant-disabled">
            <span class="mac-asst-disabled__dot" aria-hidden="true" />
            <span>{{ disabledNote }}</span>
          </div>

          <div v-if="!messages.length && !thinking" class="mac-asst-empty">
            <div class="mac-asst-empty__glyph" aria-hidden="true">?</div>
            <p class="mac-asst-empty__text">{{ t('components.adminAssistant.emptyHint') }}</p>
          </div>

          <div
            v-for="(m, i) in messages"
            :key="i"
            class="mac-asst-msg"
            :class="m.role === 'user' ? 'mac-asst-msg--user' : 'mac-asst-msg--bot'"
          >
            <div class="mac-asst-msg__role">
              {{
                m.role === 'user'
                  ? t('components.adminAssistant.roleUser')
                  : t('components.adminAssistant.roleAssistant')
              }}
            </div>
            <div
              v-if="m.role === 'assistant'"
              class="mac-asst-msg__body mac-asst-msg__body--md"
              v-html="renderAssistantMarkdown(m.content)"
            />
            <div v-else class="mac-asst-msg__body">{{ m.content }}</div>
            <div v-if="m.citations?.length" class="mac-asst-msg__cites">
              <span v-for="(c, j) in m.citations" :key="j" class="mac-asst-cite">{{ c.title }}</span>
            </div>
          </div>

          <div v-if="thinking" class="mac-asst-thinking">
            <span class="mac-asst-thinking__dots" aria-hidden="true">
              <i /><i /><i />
            </span>
            {{ t('components.adminAssistant.thinking') }}
          </div>
        </div>

        <div class="mac-asst-panel__foot">
          <input
            ref="inputEl"
            v-model="draft"
            class="mac-asst-input"
            type="text"
            data-testid="admin-assistant-input"
            :placeholder="t('components.adminAssistant.placeholder')"
            :disabled="thinking"
            @keydown.enter.prevent="send"
          />
          <button
            type="button"
            class="mac-asst-send"
            data-testid="admin-assistant-send"
            :disabled="thinking || !draft.trim()"
            @click="send"
          >
            {{ t('components.adminAssistant.send') }}
          </button>
        </div>
      </div>
    </Transition>
  </Teleport>
</template>

<script setup lang="ts">
  import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
  import { useLocalStorage, useWindowSize } from '@vueuse/core'
  import { useI18n } from 'vue-i18n'
  import {
    chatAssistant,
    fetchAssistantStatus,
    type AdminAssistantCitation,
    type AdminAssistantHistoryItem,
  } from '@/api/adminAssistantChat'
  import { ApiError } from '@/adapters/http/types'
  import { renderAssistantMarkdown } from '@/utils/assistantMarkdown'
  import { buildAssistantMenuLabels } from '@/utils/assistantMenuLabels'
  import { useLocaleStore } from '@/store/modules/locale'
  import { withDeployPrefix } from '@/utils/deployPath'

  defineOptions({ name: 'AdminAssistantFab' })

  /** 与前台 AI 聊天同款动图；产物路径 /admin/static/... */
  const askAiIcon = withDeployPrefix(`${import.meta.env.BASE_URL}static/images/ai-chat/ask-ai-icon.gif`)

  const FAB_SIZE = 48
  const FAB_MARGIN = 16
  const FAB_DEFAULT_RIGHT = 20
  const FAB_DEFAULT_BOTTOM = 88
  const PANEL_GAP = 12
  const DRAG_CLICK_PX = 4

  type UiMsg = {
    role: 'user' | 'assistant'
    content: string
    citations?: AdminAssistantCitation[]
  }

  const { t } = useI18n()
  const localeStore = useLocaleStore()
  const { width: winW, height: winH } = useWindowSize()
  const open = ref(false)
  const draft = ref('')
  const thinking = ref(false)
  const messages = ref<UiMsg[]>([])
  const history = ref<AdminAssistantHistoryItem[]>([])
  const disabledNote = ref('')
  const pinged = ref(false)
  const msgsEl = ref<HTMLElement | null>(null)
  const inputEl = ref<HTMLInputElement | null>(null)
  const fabEl = ref<HTMLElement | null>(null)
  const dragging = ref(false)
  const suppressClick = ref(false)
  const fabX = ref(0)
  const fabY = ref(0)

  let activePointerId: number | null = null
  let dragOrigin = { x: 0, y: 0 }
  let pointerOrigin = { x: 0, y: 0 }

  function defaultFabPos() {
    return {
      x: Math.max(FAB_MARGIN, winW.value - FAB_DEFAULT_RIGHT - FAB_SIZE),
      y: Math.max(FAB_MARGIN, winH.value - FAB_DEFAULT_BOTTOM - FAB_SIZE),
    }
  }

  const savedPos = useLocalStorage('mac-admin-assistant-fab-pos', defaultFabPos())

  function clampPos(x: number, y: number) {
    const maxX = Math.max(FAB_MARGIN, winW.value - FAB_SIZE - FAB_MARGIN)
    const maxY = Math.max(FAB_MARGIN, winH.value - FAB_SIZE - FAB_MARGIN)
    return {
      x: Math.min(maxX, Math.max(FAB_MARGIN, x)),
      y: Math.min(maxY, Math.max(FAB_MARGIN, y)),
    }
  }

  function applyPos(x: number, y: number, persist = false) {
    const c = clampPos(x, y)
    fabX.value = c.x
    fabY.value = c.y
    if (persist) savedPos.value = c
  }

  function onFabPointerDown(e: PointerEvent) {
    if (e.button !== 0 && e.pointerType === 'mouse') return
    const el = fabEl.value
    if (!el) return
    e.preventDefault()
    activePointerId = e.pointerId
    dragging.value = true
    suppressClick.value = false
    dragOrigin = { x: fabX.value, y: fabY.value }
    pointerOrigin = { x: e.clientX, y: e.clientY }
    try {
      el.setPointerCapture(e.pointerId)
    } catch {
      /* ignore */
    }
    window.addEventListener('pointermove', onFabPointerMove)
    window.addEventListener('pointerup', onFabPointerUp)
    window.addEventListener('pointercancel', onFabPointerUp)
  }

  function onFabPointerMove(e: PointerEvent) {
    if (activePointerId !== e.pointerId) return
    const nextX = dragOrigin.x + (e.clientX - pointerOrigin.x)
    const nextY = dragOrigin.y + (e.clientY - pointerOrigin.y)
    applyPos(nextX, nextY)
  }

  function onFabPointerUp(e: PointerEvent) {
    if (activePointerId !== e.pointerId) return
    window.removeEventListener('pointermove', onFabPointerMove)
    window.removeEventListener('pointerup', onFabPointerUp)
    window.removeEventListener('pointercancel', onFabPointerUp)
    const el = fabEl.value
    if (el) {
      try {
        el.releasePointerCapture(e.pointerId)
      } catch {
        /* ignore */
      }
    }
    const moved = Math.hypot(fabX.value - dragOrigin.x, fabY.value - dragOrigin.y) > DRAG_CLICK_PX
    applyPos(fabX.value, fabY.value, true)
    dragging.value = false
    activePointerId = null
    if (moved) suppressClick.value = true
  }

  const fabStyle = computed(() => ({
    left: `${fabX.value}px`,
    top: `${fabY.value}px`,
    right: 'auto',
    bottom: 'auto',
  }))

  const panelStyle = computed(() => {
    const panelW = Math.min(400, winW.value - 32)
    const panelH = Math.min(520, winH.value - 180)
    let left = fabX.value + FAB_SIZE - panelW
    left = Math.min(winW.value - panelW - FAB_MARGIN, Math.max(FAB_MARGIN, left))
    let top = fabY.value - PANEL_GAP - panelH
    if (top < FAB_MARGIN) {
      top = fabY.value + FAB_SIZE + PANEL_GAP
    }
    top = Math.min(winH.value - panelH - FAB_MARGIN, Math.max(FAB_MARGIN, top))
    return {
      left: `${left}px`,
      top: `${top}px`,
      right: 'auto',
      bottom: 'auto',
      width: `${panelW}px`,
      height: `${panelH}px`,
    }
  })

  watch([winW, winH], () => {
    applyPos(fabX.value, fabY.value, true)
  })

  onMounted(() => {
    const fallback = defaultFabPos()
    applyPos(Number(savedPos.value.x) || fallback.x, Number(savedPos.value.y) || fallback.y, true)
  })

  onBeforeUnmount(() => {
    window.removeEventListener('pointermove', onFabPointerMove)
    window.removeEventListener('pointerup', onFabPointerUp)
    window.removeEventListener('pointercancel', onFabPointerUp)
  })

  async function scrollBottom() {
    await nextTick()
    if (msgsEl.value) msgsEl.value.scrollTop = msgsEl.value.scrollHeight
  }

  async function ensureStatus() {
    if (pinged.value) return
    pinged.value = true
    try {
      const st = await fetchAssistantStatus()
      if (!st?.enabled) {
        disabledNote.value = t('components.adminAssistant.disabled')
      }
    } catch (err) {
      if (err instanceof ApiError) {
        disabledNote.value = err.message || t('components.adminAssistant.disabled')
      } else {
        disabledNote.value = t('components.adminAssistant.disabled')
      }
    }
  }

  async function openPanel() {
    open.value = true
    await ensureStatus()
    await nextTick()
    inputEl.value?.focus()
  }

  function close() {
    open.value = false
  }

  function toggle() {
    if (open.value) close()
    else void openPanel()
  }

  function onFabClick(e: MouseEvent) {
    if (suppressClick.value) {
      e.preventDefault()
      e.stopPropagation()
      suppressClick.value = false
      return
    }
    toggle()
  }

  async function send() {
    const text = draft.value.trim()
    if (!text || thinking.value) return
    draft.value = ''
    messages.value.push({ role: 'user', content: text })
    history.value.push({ role: 'user', content: text })
    thinking.value = true
    await scrollBottom()
    try {
      const prior = history.value.slice(0, -1)
      const res = await chatAssistant(
        text,
        prior,
        localeStore.getLocale,
        buildAssistantMenuLabels((key) => t(key)),
      )
      const reply = res?.reply || ''
      messages.value.push({
        role: 'assistant',
        content: reply,
        citations: res?.citations || [],
      })
      history.value.push({ role: 'assistant', content: reply })
      if (history.value.length > 20) {
        history.value = history.value.slice(-20)
      }
    } catch (err) {
      const msg =
        err instanceof ApiError
          ? err.message
          : err instanceof Error
            ? err.message
            : t('components.adminAssistant.networkError')
      messages.value.push({ role: 'assistant', content: msg })
    } finally {
      thinking.value = false
      await scrollBottom()
    }
  }
</script>

<style scoped>
  /* 对齐 admin 主题主色 #40CC92 */
  .mac-asst-fab {
    --asst-accent: #40cc92;
    --asst-accent-deep: #2fb87e;
    position: fixed;
    z-index: 1100;
    width: 48px;
    height: 48px;
    border-radius: 50%;
    border: none;
    cursor: grab;
    padding: 0;
    overflow: hidden;
    background: transparent;
    color: #fff;
    touch-action: none;
    user-select: none;
    -webkit-user-drag: none;
    box-shadow: 0 4px 14px rgba(64, 204, 146, 0.45);
    transition: box-shadow 0.22s ease;
  }

  .mac-asst-fab--open {
    background: linear-gradient(145deg, #56d9a4 0%, var(--asst-accent) 45%, var(--asst-accent-deep) 100%);
    box-shadow:
      0 4px 14px rgba(64, 204, 146, 0.45),
      0 1px 0 rgba(255, 255, 255, 0.25) inset;
  }

  .mac-asst-fab--dragging {
    cursor: grabbing;
    box-shadow: 0 10px 28px rgba(64, 204, 146, 0.55);
    transition: none;
  }

  .mac-asst-fab__img {
    display: block;
    width: 48px;
    height: 48px;
    object-fit: cover;
    border-radius: 50%;
    pointer-events: none;
    -webkit-user-drag: none;
  }

  .mac-asst-fab:hover:not(.mac-asst-fab--dragging) {
    box-shadow:
      0 8px 22px rgba(64, 204, 146, 0.5),
      0 1px 0 rgba(255, 255, 255, 0.3) inset;
  }

  .mac-asst-fab__icon {
    position: absolute;
    inset: 0;
    display: flex;
    align-items: center;
    justify-content: center;
    font-weight: 700;
    line-height: 1;
    pointer-events: none;
    transition:
      opacity 0.2s ease,
      transform 0.28s cubic-bezier(0.22, 1, 0.36, 1);
  }

  .mac-asst-fab__icon--q {
    font-size: 22px;
  }

  .mac-asst-fab--open .mac-asst-fab__img {
    opacity: 0;
  }

  .mac-asst-fab__icon--x {
    font-size: 28px;
    font-weight: 400;
    opacity: 0;
    transform: rotate(-90deg) scale(0.6);
  }

  .mac-asst-fab--open .mac-asst-fab__icon--q {
    opacity: 0;
    transform: rotate(90deg) scale(0.6);
  }

  .mac-asst-fab--open .mac-asst-fab__icon--x {
    opacity: 1;
    transform: rotate(0) scale(1);
  }

  .mac-asst-panel {
    --asst-accent: #40cc92;
    --asst-accent-deep: #2fb87e;
    position: fixed;
    z-index: 1101;
    display: flex;
    flex-direction: column;
    overflow: hidden;
    border-radius: 16px;
    background: #fff;
    border: 1px solid rgba(15, 23, 42, 0.08);
    box-shadow:
      0 24px 48px rgba(15, 23, 42, 0.16),
      0 2px 6px rgba(15, 23, 42, 0.06);
    transform-origin: bottom right;
  }

  /* 开合：自 FAB 方向上浮 + 轻微缩放 */
  .mac-asst-panel-enter-active,
  .mac-asst-panel-leave-active {
    transition:
      opacity 0.22s ease,
      transform 0.28s cubic-bezier(0.22, 1, 0.36, 1);
  }

  .mac-asst-panel-enter-from,
  .mac-asst-panel-leave-to {
    opacity: 0;
    transform: translateY(16px) scale(0.92);
  }

  .mac-asst-panel-enter-to,
  .mac-asst-panel-leave-from {
    opacity: 1;
    transform: translateY(0) scale(1);
  }

  .mac-asst-panel__head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    padding: 14px 14px 12px;
    background:
      radial-gradient(120% 140% at 0% 0%, rgba(64, 204, 146, 0.28) 0%, transparent 55%),
      linear-gradient(135deg, #1a2332 0%, #121820 100%);
    color: #f8fafc;
  }

  .mac-asst-panel__brand {
    display: flex;
    align-items: center;
    gap: 10px;
    min-width: 0;
  }

  .mac-asst-panel__badge {
    flex-shrink: 0;
    width: 32px;
    height: 32px;
    border-radius: 50%;
    display: block;
    object-fit: cover;
    box-shadow: 0 2px 8px rgba(64, 204, 146, 0.35);
  }

  .mac-asst-panel__titles {
    display: flex;
    flex-direction: column;
    gap: 2px;
    min-width: 0;
  }

  .mac-asst-panel__title {
    font-size: 14px;
    font-weight: 600;
    line-height: 1.2;
  }

  .mac-asst-panel__sub {
    font-size: 11px;
    color: rgba(248, 250, 252, 0.62);
    line-height: 1.2;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
  }

  .mac-asst-panel__close {
    flex-shrink: 0;
    width: 28px;
    height: 28px;
    border: none;
    border-radius: 8px;
    background: rgba(255, 255, 255, 0.08);
    color: rgba(248, 250, 252, 0.85);
    cursor: pointer;
    font-size: 18px;
    line-height: 1;
    transition: background 0.15s ease, color 0.15s ease;
  }

  .mac-asst-panel__close:hover {
    background: rgba(255, 255, 255, 0.16);
    color: #fff;
  }

  .mac-asst-panel__msgs {
    flex: 1;
    overflow: auto;
    padding: 14px;
    background:
      linear-gradient(180deg, #f4f7f5 0%, #f8faf9 40%, #fafafa 100%);
  }

  .mac-asst-disabled {
    display: flex;
    align-items: flex-start;
    gap: 8px;
    font-size: 12px;
    line-height: 1.5;
    color: #9a6700;
    background: #fff8e6;
    border: 1px solid rgba(212, 167, 44, 0.28);
    padding: 10px 12px;
    border-radius: 10px;
    margin-bottom: 12px;
  }

  .mac-asst-disabled__dot {
    flex-shrink: 0;
    width: 7px;
    height: 7px;
    margin-top: 5px;
    border-radius: 50%;
    background: #d4a72c;
    box-shadow: 0 0 0 3px rgba(212, 167, 44, 0.2);
  }

  .mac-asst-empty {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    text-align: center;
    min-height: 180px;
    padding: 24px 16px;
    color: #64748b;
  }

  .mac-asst-empty__glyph {
    width: 48px;
    height: 48px;
    border-radius: 14px;
    display: flex;
    align-items: center;
    justify-content: center;
    margin-bottom: 12px;
    font-size: 22px;
    font-weight: 700;
    color: var(--asst-accent-deep);
    background: rgba(64, 204, 146, 0.12);
    border: 1px solid rgba(64, 204, 146, 0.22);
  }

  .mac-asst-empty__text {
    margin: 0;
    font-size: 13px;
    line-height: 1.55;
    max-width: 260px;
  }

  .mac-asst-msg {
    margin-bottom: 12px;
    line-height: 1.5;
    animation: mac-asst-msg-in 0.24s cubic-bezier(0.22, 1, 0.36, 1);
  }

  .mac-asst-msg--user {
    padding-left: 28px;
  }

  .mac-asst-msg--bot {
    padding-right: 28px;
  }

  .mac-asst-msg__role {
    font-size: 11px;
    color: #94a3b8;
    margin-bottom: 4px;
    font-weight: 500;
  }

  .mac-asst-msg--user .mac-asst-msg__role {
    text-align: right;
  }

  .mac-asst-msg__body {
    padding: 10px 12px;
    border-radius: 12px;
    white-space: pre-wrap;
    word-break: break-word;
    font-size: 13px;
    color: #1e293b;
  }

  .mac-asst-msg__body--md {
    white-space: normal;
  }

  .mac-asst-msg__body--md :deep(p) {
    margin: 0 0 0.55em;
  }

  .mac-asst-msg__body--md :deep(p:last-child) {
    margin-bottom: 0;
  }

  .mac-asst-msg__body--md :deep(h1),
  .mac-asst-msg__body--md :deep(h2),
  .mac-asst-msg__body--md :deep(h3),
  .mac-asst-msg__body--md :deep(h4) {
    margin: 0.7em 0 0.35em;
    font-weight: 650;
    line-height: 1.3;
    color: #0f172a;
  }

  .mac-asst-msg__body--md :deep(h1) {
    font-size: 16px;
  }

  .mac-asst-msg__body--md :deep(h2) {
    font-size: 15px;
  }

  .mac-asst-msg__body--md :deep(h3),
  .mac-asst-msg__body--md :deep(h4) {
    font-size: 13.5px;
  }

  .mac-asst-msg__body--md :deep(ul),
  .mac-asst-msg__body--md :deep(ol) {
    margin: 0.35em 0 0.55em;
    padding-left: 1.35em;
  }

  .mac-asst-msg__body--md :deep(li) {
    margin: 0.15em 0;
  }

  .mac-asst-msg__body--md :deep(li > p) {
    margin: 0;
  }

  .mac-asst-msg__body--md :deep(blockquote) {
    margin: 0.45em 0;
    padding: 0.25em 0 0.25em 0.75em;
    border-left: 3px solid rgba(64, 204, 146, 0.55);
    color: #475569;
  }

  .mac-asst-msg__body--md :deep(hr) {
    margin: 0.7em 0;
    border: none;
    border-top: 1px solid rgba(15, 23, 42, 0.1);
  }

  .mac-asst-msg__body--md :deep(a) {
    color: var(--asst-accent-deep);
    text-decoration: underline;
    text-underline-offset: 2px;
  }

  .mac-asst-msg__body--md :deep(code) {
    font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
    font-size: 12px;
    background: rgba(15, 23, 42, 0.06);
    border-radius: 4px;
    padding: 0.1em 0.35em;
  }

  .mac-asst-msg__body--md :deep(pre) {
    margin: 0.45em 0;
    padding: 8px 10px;
    overflow: auto;
    border-radius: 8px;
    background: #0f172a;
    color: #e2e8f0;
  }

  .mac-asst-msg__body--md :deep(pre code) {
    background: transparent;
    padding: 0;
    color: inherit;
    font-size: 12px;
  }

  .mac-asst-msg__body--md :deep(table) {
    width: 100%;
    margin: 0.45em 0;
    border-collapse: collapse;
    font-size: 12px;
  }

  .mac-asst-msg__body--md :deep(th),
  .mac-asst-msg__body--md :deep(td) {
    border: 1px solid rgba(15, 23, 42, 0.1);
    padding: 4px 6px;
    text-align: left;
  }

  .mac-asst-msg__body--md :deep(th) {
    background: rgba(15, 23, 42, 0.04);
    font-weight: 600;
  }

  .mac-asst-msg--user .mac-asst-msg__body {
    background: linear-gradient(135deg, rgba(64, 204, 146, 0.18), rgba(64, 204, 146, 0.1));
    border: 1px solid rgba(64, 204, 146, 0.28);
    border-bottom-right-radius: 4px;
  }

  .mac-asst-msg--bot .mac-asst-msg__body {
    background: #fff;
    border: 1px solid rgba(15, 23, 42, 0.06);
    box-shadow: 0 1px 2px rgba(15, 23, 42, 0.04);
    border-bottom-left-radius: 4px;
  }

  .mac-asst-msg__cites {
    margin-top: 6px;
    display: flex;
    flex-wrap: wrap;
    gap: 4px;
  }

  .mac-asst-cite {
    font-size: 11px;
    color: #475569;
    background: rgba(15, 23, 42, 0.06);
    border-radius: 999px;
    padding: 2px 8px;
  }

  .mac-asst-thinking {
    display: flex;
    align-items: center;
    gap: 8px;
    color: #64748b;
    font-size: 12px;
    padding: 4px 0 8px;
  }

  .mac-asst-thinking__dots {
    display: inline-flex;
    gap: 3px;
  }

  .mac-asst-thinking__dots i {
    width: 5px;
    height: 5px;
    border-radius: 50%;
    background: var(--asst-accent);
    opacity: 0.35;
    animation: mac-asst-dot 1s ease-in-out infinite;
  }

  .mac-asst-thinking__dots i:nth-child(2) {
    animation-delay: 0.15s;
  }

  .mac-asst-thinking__dots i:nth-child(3) {
    animation-delay: 0.3s;
  }

  .mac-asst-panel__foot {
    padding: 10px 12px 12px;
    border-top: 1px solid rgba(15, 23, 42, 0.06);
    display: flex;
    gap: 8px;
    background: #fff;
  }

  .mac-asst-input {
    flex: 1;
    min-width: 0;
    border: 1px solid #e2e8f0;
    border-radius: 10px;
    padding: 9px 12px;
    font-size: 13px;
    outline: none;
    background: #f8fafc;
    transition:
      border-color 0.15s ease,
      box-shadow 0.15s ease,
      background 0.15s ease;
  }

  .mac-asst-input:hover {
    border-color: #cbd5e1;
  }

  .mac-asst-input:focus {
    background: #fff;
    border-color: var(--asst-accent);
    box-shadow: 0 0 0 3px rgba(64, 204, 146, 0.18);
  }

  .mac-asst-input:disabled {
    opacity: 0.65;
  }

  .mac-asst-send {
    flex-shrink: 0;
    background: linear-gradient(145deg, #56d9a4, var(--asst-accent-deep));
    color: #fff;
    border: none;
    border-radius: 10px;
    padding: 0 16px;
    font-size: 13px;
    font-weight: 600;
    cursor: pointer;
    transition:
      opacity 0.15s ease,
      transform 0.15s ease,
      box-shadow 0.15s ease;
    box-shadow: 0 2px 8px rgba(64, 204, 146, 0.3);
  }

  .mac-asst-send:hover:not(:disabled) {
    transform: translateY(-1px);
    box-shadow: 0 4px 12px rgba(64, 204, 146, 0.4);
  }

  .mac-asst-send:disabled {
    opacity: 0.45;
    cursor: not-allowed;
    box-shadow: none;
  }

  @keyframes mac-asst-msg-in {
    from {
      opacity: 0;
      transform: translateY(6px);
    }
    to {
      opacity: 1;
      transform: translateY(0);
    }
  }

  @keyframes mac-asst-dot {
    0%,
    80%,
    100% {
      opacity: 0.3;
      transform: translateY(0);
    }
    40% {
      opacity: 1;
      transform: translateY(-3px);
    }
  }

  @media (prefers-reduced-motion: reduce) {
    .mac-asst-fab,
    .mac-asst-fab__icon,
    .mac-asst-panel-enter-active,
    .mac-asst-panel-leave-active,
    .mac-asst-msg,
    .mac-asst-thinking__dots i,
    .mac-asst-send {
      transition: none !important;
      animation: none !important;
    }

    .mac-asst-panel-enter-from,
    .mac-asst-panel-leave-to {
      transform: none;
      opacity: 0;
    }
  }
</style>
