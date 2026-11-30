<template>
  <div
    ref="hostRef"
    class="mac-pb-shadow-host"
    data-testid="pb-preview-shadow"
    :class="{ 'is-drag-over': dragOver }"
    @dragover.prevent="onDragOver"
    @dragleave="onDragLeave"
    @drop.prevent="onDrop"
  >
    <div v-if="loading" class="mac-pb-shadow-host__loading">
      <a-spin size="small" /> {{ $t('views.theme_design.pageBuilder.previewShadowHost.k1a74b9') }}
    </div>
    <div
      ref="overlayRef"
      class="mac-pb-shadow-host__overlay"
      :style="highlightStyle"
    />
    <div v-if="dragOver" class="mac-pb-shadow-host__drop-line" />
  </div>
</template>

<script lang="ts" setup>
  import { computed, onMounted, ref, watch } from 'vue'

  defineOptions({ name: 'PbPreviewShadowHost' })

  const props = defineProps<{
    html: string
    css: string[]
    loading?: boolean
    selectedPath?: string | null
    dragOver?: boolean
  }>()

  const emit = defineEmits<{
    selectPath: [path: string]
    dropKit: [kitId: string]
    'update:dragOver': [value: boolean]
  }>()

  const hostRef = ref<HTMLElement | null>(null)
  const overlayRef = ref<HTMLElement | null>(null)
  const shadowRoot = ref<ShadowRoot | null>(null)
  const mountEl = ref<HTMLElement | null>(null)
  const lastRevHtml = ref('')
  const highlightRect = ref<{ top: number; left: number; width: number; height: number } | null>(null)

  const highlightStyle = computed(() => {
    const r = highlightRect.value
    if (!r) return { display: 'none' }
    return {
      display: 'block',
      top: `${r.top}px`,
      left: `${r.left}px`,
      width: `${r.width}px`,
      height: `${r.height}px`,
    }
  })

  function ensureShadow() {
    const host = hostRef.value
    if (!host || shadowRoot.value) return
    shadowRoot.value = host.attachShadow({ mode: 'open' })
    mountEl.value = document.createElement('div')
    mountEl.value.className = 'pb-shadow-mount'
    shadowRoot.value.appendChild(mountEl.value)
    host.addEventListener('click', onHostClick)
  }

  function applyStyles(root: ShadowRoot, cssList: string[]) {
    root.querySelectorAll('style[data-pb-mock-css], link[data-pb-mock-css]').forEach((n) => n.remove())
    for (const chunk of cssList) {
      const isUrl = /^https?:\/\//.test(chunk) || chunk.startsWith('/')
      if (isUrl) {
        const link = document.createElement('link')
        link.rel = 'stylesheet'
        link.href = chunk
        link.setAttribute('data-pb-mock-css', '1')
        root.insertBefore(link, root.firstChild)
      } else {
        const style = document.createElement('style')
        style.setAttribute('data-pb-mock-css', '1')
        style.textContent = chunk
        root.insertBefore(style, root.firstChild)
      }
    }
  }

  function patchHtml() {
    ensureShadow()
    const root = shadowRoot.value
    const mount = mountEl.value
    if (!root || !mount) return
    applyStyles(root, props.css || [])
    const nextHtml = props.html || ''
    if (nextHtml !== lastRevHtml.value) {
      mount.innerHTML = nextHtml
    }
    lastRevHtml.value = nextHtml
    queueMicrotask(updateHighlight)
  }

  function updateHighlight() {
    const host = hostRef.value
    const mount = mountEl.value
    if (!host || !mount || !props.selectedPath) {
      highlightRect.value = null
      return
    }
    const el = mount.querySelector(`[data-pb-path="${props.selectedPath}"]`) as HTMLElement | null
    if (!el) {
      highlightRect.value = null
      return
    }
    const hostBox = host.getBoundingClientRect()
    const box = el.getBoundingClientRect()
    highlightRect.value = {
      top: box.top - hostBox.top + host.scrollTop,
      left: box.left - hostBox.left + host.scrollLeft,
      width: box.width,
      height: box.height,
    }
  }

  function onHostClick(e: MouseEvent) {
    const path = composedPathPbPath(e)
    if (path) emit('selectPath', path)
  }

  function composedPathPbPath(e: MouseEvent): string | null {
    const host = hostRef.value
    if (!host || !mountEl.value) return null
    const path = e.composedPath() as EventTarget[]
    for (const node of path) {
      if (node instanceof HTMLElement && node.dataset.pbPath) {
        return node.dataset.pbPath
      }
    }
    return null
  }

  function onDragOver(e: DragEvent) {
    if (e.dataTransfer) e.dataTransfer.dropEffect = 'copy'
    emit('update:dragOver', true)
  }

  function onDragLeave() {
    emit('update:dragOver', false)
  }

  function onDrop(e: DragEvent) {
    emit('update:dragOver', false)
    const kitId =
      e.dataTransfer?.getData('application/x-mac-pb-kit') ||
      e.dataTransfer?.getData('text/plain') ||
      ''
    if (kitId) emit('dropKit', kitId)
  }

  watch(() => [props.html, props.css], patchHtml, { deep: true })
  watch(() => props.selectedPath, () => queueMicrotask(updateHighlight))

  onMounted(() => {
    patchHtml()
  })
</script>

<style lang="less" scoped>
  .mac-pb-shadow-host {
    position: relative;
    height: 100%;
    min-height: 360px;
    overflow: auto;
    border-radius: 8px;
    border: 1px solid #e8e8e8;
    background: #eef1f6;
  }

  .mac-pb-shadow-host.is-drag-over {
    border-color: #4f46e5;
    box-shadow: inset 0 0 0 2px rgba(79, 70, 229, 0.15);
  }

  .mac-pb-shadow-host__loading {
    position: absolute;
    top: 8px;
    right: 8px;
    z-index: 3;
    padding: 4px 10px;
    font-size: 12px;
    background: rgba(255, 255, 255, 0.92);
    border-radius: 6px;
    display: flex;
    align-items: center;
    gap: 6px;
    pointer-events: none;
  }

  .mac-pb-shadow-host__overlay {
    position: absolute;
    z-index: 2;
    pointer-events: none;
    border: 2px solid #4f46e5;
    border-radius: 8px;
    box-shadow: 0 0 0 1px rgba(79, 70, 229, 0.2);
    display: none;
  }

  .mac-pb-shadow-host__drop-line {
    position: absolute;
    left: 12px;
    right: 12px;
    bottom: 24px;
    height: 3px;
    background: #4f46e5;
    border-radius: 2px;
    z-index: 2;
    pointer-events: none;
  }
</style>
