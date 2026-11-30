<template>
  <div
    class="td-pb-preview-wrap"
    data-testid="pb-preview-iframe"
    :class="{
      'is-preview-drop': !!paletteDragKit,
      'is-drop-valid': !!paletteDragKit && dropValid,
      'is-drop-invalid': !!paletteDragKit && !dropValid,
      'is-empty-canvas': emptyCanvas,
    }"
    @dragenter.prevent="onDragEnter"
    @dragover.prevent="onDragOver"
    @dragleave="onDragLeave"
    @drop.prevent="onDrop"
  >
    <div v-if="loading" class="mac-pb-iframe-loading">
      <a-spin size="small" /> {{ $t('views.theme_design.pageBuilder.previewIframeHost.k59919a') }}
    </div>
    <div v-if="emptyCanvas && !loading" class="td-pb-empty-canvas" aria-hidden="true">
      <div class="td-pb-empty-canvas__card">
        <span class="td-pb-empty-canvas__plus">+</span>
        <span>{{ emptyHint }}</span>
      </div>
    </div>
    <div ref="scalerRef" class="td-pb-preview-scaler">
      <div
        ref="frameRef"
        class="td-pb-preview-frame"
        :class="{ 'is-viewport-mobile': viewport === 'mobile' }"
      >
        <iframe
          ref="iframeRef"
          class="td-pb-preview"
          :class="{ 'td-pb-preview--idle': !src }"
          :title="$t('views.theme_design.pageBuilder.previewIframeHost.k459405')"
          :src="src || 'about:blank'"
          @load="onIframeLoad"
        />
        <div
          ref="overlayRef"
          class="td-pb-preview-drag-overlay"
          aria-hidden="true"
          @dragenter.prevent="onDragEnter"
          @dragover.prevent="onDragOver"
          @dragleave="onDragLeave"
          @drop.prevent="onDrop"
        />
        <div
          class="pb-drop-insert-line-v"
          :class="{
            'is-visible': !!paletteDragKit && dropValid && dropLineTop != null,
            'is-valid': dropValid,
            'is-invalid': !dropValid,
          }"
          :style="dropLineStyle"
        />
        <div
          v-if="paletteDragKit && dropValid && dropLineTop != null"
          class="pb-drop-ghost pb-drop-ghost--chip is-valid"
          :style="dropGhostStyle"
        >
          <span class="pb-drop-ghost-plus">+</span>
          <span class="pb-drop-ghost-label">{{ paletteDragKit }}</span>
        </div>
      </div>
    </div>

    <div
      v-if="ctxMenu"
      class="pb-context-menu-backdrop"
      @mousedown.prevent="closeCtxMenu"
      @contextmenu.prevent="closeCtxMenu"
    />
    <div
      v-if="ctxMenu"
      class="pb-context-menu"
      role="menu"
      :style="{ left: `${ctxMenu.x}px`, top: `${ctxMenu.y}px` }"
    >
      <button
        type="button"
        class="pb-context-menu__item"
        role="menuitem"
        :disabled="!ctxMenu.canDelete"
        @click="onCtxDelete"
      >
        {{ deleteLabel }}
      </button>
    </div>
  </div>
</template>

<script lang="ts" setup>
  import { computed, onBeforeUnmount, onMounted, ref, toRef, watch } from 'vue'
  import { v11SiteOrigin } from '../design/v11SiteOrigin'
  import { usePbPreviewFitScale } from './usePbPreviewFitScale'
  import {
    pointerOverIframe,
    resolveContentDropTarget,
  } from './pbIframeDrag'
  import { useI18n } from '@/hooks/useI18n'
  import { isChromePreviewPath } from './pbPreviewPath'

  defineOptions({ name: 'PbPreviewIframeHost' })

  const KIT_MIME = 'application/x-mac-pb-kit'
  const { t } = useI18n()

  const props = defineProps<{
    src: string
    loading?: boolean
    paletteDragKit?: string | null
    viewport?: 'desktop' | 'mobile'
    selectedPath?: string | null
    selectedComponent?: string | null
    emptyCanvas?: boolean
    /** 当前选中是否可删除 */
    canDeleteSelected?: boolean
  }>()

  const emit = defineEmits<{
    selectPath: [payload: { path: string; component?: string }]
    dropKit: [payload: { kitId: string; index: number }]
    deleteSelected: [payload?: { path: string; component?: string }]
  }>()

  const iframeRef = ref<HTMLIFrameElement | null>(null)
  const scalerRef = ref<HTMLElement | null>(null)
  const frameRef = ref<HTMLElement | null>(null)
  const overlayRef = ref<HTMLElement | null>(null)
  const dropValid = ref(false)
  const dropLineTop = ref<number | null>(null)
  const dropIndex = ref(0)
  const dragDepth = ref(0)
  const ctxMenu = ref<{
    x: number
    y: number
    canDelete: boolean
    path: string
    component?: string
  } | null>(null)

  const { scheduleFitPreviewScale } = usePbPreviewFitScale(
    scalerRef,
    frameRef,
    iframeRef,
    toRef(props, 'viewport'),
  )

  const emptyHint = computed(() => t('views.theme_design.pageBuilder.pageBuilder.emptyPageHint'))
  const deleteLabel = computed(() => t('views.theme_design.pageBuilder.pageBuilder.deleteBlock'))

  const dropLineStyle = computed(() => {
    if (dropLineTop.value == null) return { display: 'none' }
    return { top: `${dropLineTop.value}px` }
  })

  const dropGhostStyle = computed(() => {
    if (dropLineTop.value == null) return {}
    return { top: `${Math.max(8, dropLineTop.value - 20)}px`, left: '36px' }
  })

  function onIframeLoad() {
    scheduleFitPreviewScale()
    postHighlight(props.selectedPath ?? null, props.selectedComponent ?? null)
  }

  function iframePointToPage(clientX: number, clientY: number) {
    const iframe = iframeRef.value
    if (!iframe) return { x: clientX, y: clientY }
    const rect = iframe.getBoundingClientRect()
    return { x: rect.left + clientX, y: rect.top + clientY }
  }

  function onPreviewMessage(ev: MessageEvent) {
    const data = ev.data as {
      source?: string
      type?: string
      path?: string
      component?: string
      clientX?: number
      clientY?: number
    } | null
    if (!data || data.source !== 'mac-pb-preview') return
    const allowed = new Set([v11SiteOrigin(), window.location.origin])
    if (!allowed.has(ev.origin) && ev.origin !== 'null') {
      // some preview origins; still accept same-site
      try {
        if (new URL(ev.origin).hostname !== new URL(v11SiteOrigin()).hostname) return
      } catch {
        /* keep going for opaque */
      }
    }
    if (data.type === 'select' && data.path) {
      emit('selectPath', { path: data.path, component: data.component })
      return
    }
    if (data.type === 'contextmenu' && data.path) {
      emit('selectPath', { path: data.path, component: data.component })
      const page = iframePointToPage(Number(data.clientX) || 0, Number(data.clientY) || 0)
      const chrome = isChromePreviewPath(data.path)
      ctxMenu.value = {
        x: page.x,
        y: page.y,
        // 站点壳不可删除；内容块可删（以 path 即时判断，避免 props 尚未刷新）
        canDelete: !chrome,
        path: data.path,
        component: data.component,
      }
    }
  }

  function postHighlight(path: string | null, component?: string | null) {
    const win = iframeRef.value?.contentWindow
    if (!win) return
    try {
      win.postMessage(
        { source: 'mac-pb-parent', type: path ? 'highlight' : 'clear-highlight', path, component },
        v11SiteOrigin(),
      )
    } catch {
      /* cross-origin until bridge loads */
    }
  }

  function refreshDrop(clientX: number, clientY: number) {
    const iframe = iframeRef.value
    if (!iframe || !props.paletteDragKit) return
    const over = pointerOverIframe(iframe, clientX, clientY)
    if (!over) {
      dropValid.value = false
      dropLineTop.value = null
      return
    }
    const target = resolveContentDropTarget(iframe, clientX, clientY)
    dropValid.value = target.valid
    dropIndex.value = target.index
    dropLineTop.value = target.lineTop
  }

  function readKitId(dt: DataTransfer | null): string | null {
    if (!dt) return props.paletteDragKit || null
    const fromMime = dt.getData(KIT_MIME) || dt.getData('text/plain')
    if (fromMime) return fromMime
    return props.paletteDragKit || null
  }

  function onDragEnter(e: DragEvent) {
    if (!props.paletteDragKit && !readKitId(e.dataTransfer)) return
    dragDepth.value += 1
    if (e.dataTransfer) e.dataTransfer.dropEffect = 'copy'
    refreshDrop(e.clientX, e.clientY)
  }

  function onDragOver(e: DragEvent) {
    if (!props.paletteDragKit && !readKitId(e.dataTransfer)) return
    if (e.dataTransfer) e.dataTransfer.dropEffect = 'copy'
    refreshDrop(e.clientX, e.clientY)
  }

  function onDragLeave() {
    dragDepth.value = Math.max(0, dragDepth.value - 1)
    if (dragDepth.value === 0) {
      dropValid.value = false
      dropLineTop.value = null
    }
  }

  function onDrop(e: DragEvent) {
    const kitId = readKitId(e.dataTransfer)
    refreshDrop(e.clientX, e.clientY)
    dragDepth.value = 0
    const iframe = iframeRef.value
    const index = dropIndex.value
    const valid = dropValid.value
    resetDropUi()
    if (!kitId || !iframe) return
    if (valid && pointerOverIframe(iframe, e.clientX, e.clientY)) {
      emit('dropKit', { kitId, index })
    }
  }

  function resetDropUi() {
    dropValid.value = false
    dropLineTop.value = null
    dragDepth.value = 0
  }

  function closeCtxMenu() {
    ctxMenu.value = null
  }

  function onCtxDelete() {
    const target = ctxMenu.value
    if (!target?.canDelete) return
    closeCtxMenu()
    emit('deleteSelected', { path: target.path, component: target.component })
  }

  function onKeyDown(e: KeyboardEvent) {
    if (e.key !== 'Delete' && e.key !== 'Backspace') return
    const t = e.target as HTMLElement | null
    if (t?.closest?.('input, textarea, select, [contenteditable="true"]')) return
    if (!props.canDeleteSelected) return
    e.preventDefault()
    closeCtxMenu()
    emit('deleteSelected')
  }

  watch(
    () => props.paletteDragKit,
    (kit) => {
      if (!kit) resetDropUi()
      closeCtxMenu()
    },
  )

  watch(
    () => props.src,
    () => {
      resetDropUi()
      closeCtxMenu()
      scheduleFitPreviewScale()
    },
  )

  watch(
    () => [props.selectedPath, props.selectedComponent] as const,
    ([path, comp]) => {
      postHighlight(path ?? null, comp ?? null)
    },
  )

  watch(
    () => props.canDeleteSelected,
    (v) => {
      if (ctxMenu.value) ctxMenu.value = { ...ctxMenu.value, canDelete: !!v }
    },
  )

  onMounted(() => {
    window.addEventListener('message', onPreviewMessage)
    window.addEventListener('keydown', onKeyDown, true)
  })

  onBeforeUnmount(() => {
    resetDropUi()
    window.removeEventListener('message', onPreviewMessage)
    window.removeEventListener('keydown', onKeyDown, true)
  })
</script>
