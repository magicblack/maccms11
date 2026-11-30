<template>
  <div class="mac-pb mac-pb-studio-root td-pb-shell" :class="{ 'mac-pb--studio': studio }" data-testid="theme-design-canvas">
    <div class="mac-pb__layout td-pb-shell-inner">
      <aside class="mac-pb__aside td-pb-left">
        <div v-if="studio" class="mac-pb-side-tabs">
          <button
            type="button"
            class="mac-pb-side-tab"
            :class="{ 'is-active': leftTab === 'blocks' }"
            @click="leftTab = 'blocks'"
          >
            {{ $t('views.theme_design.pageBuilder.pageBuilder.kff885d') }}
          </button>
          <button
            type="button"
            class="mac-pb-side-tab"
            :class="{ 'is-active': leftTab === 'layers' }"
            @click="leftTab = 'layers'"
          >
            {{ $t('views.theme_design.pageBuilder.pageBuilder.k8a95a6') }}
          </button>
        </div>
        <div
          v-if="studio"
          class="mac-pb-side-panel td-pb-side-panel"
          :class="{ active: leftTab === 'blocks' }"
        >
          <ComponentPalette
            :kit="kit"
            :allowed-ids="paletteAllowedIds"
            :select-only-ids="paletteSelectOnlyIds"
            @drag-kit="dragKitId = $event"
            @select-chrome="onSelectChromeKit"
          />
        </div>
        <div
          v-if="studio"
          class="mac-pb-side-panel td-pb-side-panel"
          :class="{ active: leftTab === 'layers' }"
        >
          <BlockNavigator
            :blocks="blocks"
            :selected-id="selectedId"
            @select="onSelectBlock"
            @toggle="toggleBlock"
            @remove="removeBlock"
            @move="moveBlock"
          />
        </div>
        <BlockList
          v-if="!studio"
          :blocks="blocks"
          :kit="kit"
          :selected-id="selectedId"
          @select="onSelectBlock"
          @toggle="toggleBlock"
          @remove="removeBlock"
          @add="addBlock"
        />
      </aside>
      <main class="mac-pb__main">
        <div v-if="studio" class="mac-pb-center-bar">
          <span id="pb-center-hint">{{ centerHint }}</span>
          <a-tag v-if="blocks.length === 0" color="warning">
            {{ $t('views.theme_design.pageBuilder.pageBuilder.emptyPageHint') }}
          </a-tag>
          <a-tag v-if="previewError" color="error">{{ previewError }}</a-tag>
          <router-link
            class="td-pb-chrome-link"
            :to="`/mac/${moduleKey}/theme_design/design`"
            target="_blank"
          >
            {{ $t('views.theme_design.pageBuilder.pageBuilder.editSiteAppearance') }} →
          </router-link>
        </div>
        <PreviewIframeHost
          v-if="studio && useIframe"
          :src="iframeSrc"
          :loading="previewLoading"
          :viewport="props.viewport || 'desktop'"
          :palette-drag-kit="dragKitId"
          :selected-path="selectedPreviewPath"
          :selected-component="selectedPreviewComponent"
          :empty-canvas="blocks.length === 0 && !chromeSelection"
          :can-delete-selected="canDeleteSelected"
          @select-path="onSelectPath"
          @drop-kit="onDropKitAt"
          @delete-selected="deleteSelected"
        />
        <PreviewShadowHost
          v-else-if="studio && !useIframe"
          :html="preview.html"
          :css="preview.css"
          :loading="previewLoading"
          :selected-path="selectedPreviewPath"
          :drag-over="previewDragOver"
          @select-path="onSelectPath"
          @drop-kit="onDropKit"
          @update:drag-over="previewDragOver = $event"
        />
        <PreviewCanvas
          v-else
          :blocks="blocks"
          :selected-id="selectedId"
          :site-title="siteTitle"
          :nav-links="navLinks"
          :primary-color="primaryColor"
          @select="onSelectBlock"
        />
      </main>
      <aside class="mac-pb__aside mac-pb__aside--right td-pb-right">
        <PropertyPanel :block="selectedBlock" :kit-item="selectedKit" :route="route" @patch="patchBlock" />
      </aside>
    </div>
  </div>
</template>

<script lang="ts" setup>
  import { computed, ref, watch } from 'vue'
  import { useRoute } from 'vue-router'
  import BlockList from './BlockList.vue'
  import BlockNavigator from './BlockNavigator.vue'
  import ComponentPalette from './ComponentPalette.vue'
  import PropertyPanel from './PropertyPanel.vue'
  import PreviewCanvas from './PreviewCanvas.vue'
  import PreviewShadowHost from './PreviewShadowHost.vue'
  import PreviewIframeHost from './PreviewIframeHost.vue'
  import { usePbPreview } from './usePbPreview'
  import {
    contentPathForBlockId,
    deletionTargetId,
    findBlockById,
    mapBlockById,
    removeBlockById,
    resolvePreviewSelection,
    type PbChromeSelection,
  } from './pbPreviewPath'
  import { useI18n } from '@/hooks/useI18n'
  import type { PbBlock, PbKitItem } from './types'
  import {
    findChromeBlockInRegions,
    upsertChromeBlockInRegions,
    type PbPageRegions,
  } from '../design/mapPbDraft'
  import './styles/pb-studio.less'

  function clonePbBlocks(list: PbBlock[]): PbBlock[] {
    return JSON.parse(JSON.stringify(list)) as PbBlock[]
  }

  function pbBlocksEqual(a: PbBlock[], b: PbBlock[]): boolean {
    return JSON.stringify(a) === JSON.stringify(b)
  }

  const { t } = useI18n()

  defineOptions({ name: 'ThemePageBuilder' })

  const props = withDefaults(
    defineProps<{
      modelValue: PbBlock[]
      kit: PbKitItem[]
      siteTitle?: string
      navLinks?: { label: string; url: string }[]
      primaryColor?: string
      bgColor?: string
      textColor?: string
      theme?: string
      route?: string
      previewUrl?: string
      memberMock?: string
      viewport?: 'desktop' | 'mobile'
      /** 全屏搭建：组件库 + 预览（默认 iframe 真站） */
      studio?: boolean
      /** 路由 => 允许的组件 id（来自 catalog.route_palette） */
      routePalette?: Record<string, string[]>
      /** 当前页 page_type（用于 select-only 规则） */
      pageType?: string
      /** 壳区域（与 content 并列写入草稿，供 logo/hero 等 chrome 属性持久化） */
      regions?: PbPageRegions
    }>(),
    { studio: false, theme: 'spike', route: 'index/index', pageType: 'home', regions: () => ({}) },
  )

  const emit = defineEmits<{
    'update:modelValue': [blocks: PbBlock[]]
    'update:regions': [regions: PbPageRegions]
  }>()

  const blocks = ref<PbBlock[]>([])
  const selectedId = ref<string | null>(null)
  const dragKitId = ref<string | null>(null)

  const paletteAllowedIds = computed(() => {
    const map = props.routePalette
    if (!map) return null
    const ids = map[props.route || 'index/index']
    return ids && ids.length ? ids : null
  })

  const paletteSelectOnlyIds = computed(() =>
    (props.pageType || 'home') === 'home' ? ['channel_strip'] : [],
  )

  /** 站点壳选中（顶栏/频道条等），path 形如 sh/0、ch/0 */
  const chromeSelection = ref<PbChromeSelection | null>(null)

  const pageRegions = ref<PbPageRegions>({})
  watch(
    () => props.regions,
    (val) => {
      const next = (val && typeof val === 'object' ? val : {}) as PbPageRegions
      if (JSON.stringify(pageRegions.value) !== JSON.stringify(next)) {
        pageRegions.value = JSON.parse(JSON.stringify(next)) as PbPageRegions
      }
    },
    { immediate: true, deep: true },
  )
  watch(
    pageRegions,
    (val) => {
      const out = JSON.parse(JSON.stringify(val)) as PbPageRegions
      if (JSON.stringify(props.regions || {}) !== JSON.stringify(out)) {
        emit('update:regions', out)
      }
    },
    { deep: true },
  )

  const previewDragOver = ref(false)
  const leftTab = ref<'blocks' | 'layers'>('blocks')
  const routeMeta = useRoute()
  const moduleKey = computed(() => String(routeMeta.params.moduleKey || '7'))

  const previewUrlSeed = computed(() => props.previewUrl)

  const previewCtx = computed(() => ({
    theme: props.theme,
    route: props.route,
    previewPath: props.previewUrl,
    memberMock: props.memberMock,
    siteTitle: props.siteTitle,
    navLinks: props.navLinks,
    primaryColor: props.primaryColor,
    bg: props.bgColor,
    text: props.textColor,
  }))

  const studioEnabled = computed(() => props.studio)

  const {
    useIframe,
    preview,
    iframeSrc,
    loading: previewLoading,
    previewError,
    refreshPreview,
  } = usePbPreview(blocks, selectedId, previewCtx, previewUrlSeed, {
    enabled: studioEnabled,
    // ：画布改了才写草稿（预览按草稿渲染）；打开 / 换页读出的内容不写回，见 draftPersistGate.ts
    persistDraft: props.studio,
    debounceMs: 720,
    regions: pageRegions,
  })

  const centerHint = computed(() =>
    dragKitId.value
      ? t('views.theme_design.pageBuilder.pageBuilder.dragHint')
      : t('views.theme_design.pageBuilder.pageBuilder.selectHint'),
  )

  const selectedPreviewPath = computed(() => {
    if (chromeSelection.value) return chromeSelection.value.path
    return contentPathForBlockId(blocks.value, selectedId.value)
  })

  const selectedPreviewComponent = computed(() => chromeSelection.value?.component ?? null)

  const canDeleteSelected = computed(() => !!selectedId.value && !chromeSelection.value)

  watch(
    () => props.modelValue,
    (val) => {
      const next = clonePbBlocks(val)
      if (!pbBlocksEqual(blocks.value, next)) blocks.value = next
    },
    { immediate: true, deep: true },
  )

  watch(blocks, (val) => {
    const out = clonePbBlocks(val)
    if (!pbBlocksEqual(props.modelValue, out)) emit('update:modelValue', out)
  }, { deep: true })

  const selectedBlock = computed((): PbBlock | null => {
    if (chromeSelection.value) {
      const c = chromeSelection.value
      const kit = props.kit.find((k) => k.id === c.component)
      const defaults: Record<string, unknown> = {}
      for (const [key, meta] of Object.entries(kit?.props_schema || {})) {
        if (meta.default !== undefined && c.props[key] === undefined) defaults[key] = meta.default
      }
      return {
        id: `chrome:${c.component}`,
        component: c.component,
        label: kit?.name || c.component,
        enabled: true,
        props: { ...defaults, ...c.props },
      }
    }
    return findBlockById(blocks.value, selectedId.value)
  })

  const selectedKit = computed(() => {
    const block = selectedBlock.value
    if (!block) return null
    if (block.component) {
      return props.kit.find((k) => k.id === block.component) || null
    }
    const baseId = block.id.includes('_') ? block.id.split('_').slice(0, -1).join('_') : block.id
    return props.kit.find((k) => k.id === baseId || block.id.startsWith(`${k.id}_`)) || null
  })

  function onSelectBlock(id: string) {
    chromeSelection.value = null
    selectedId.value = id
  }

  function onSelectPath(payload: string | { path: string; component?: string }) {
    const path = typeof payload === 'string' ? payload : payload.path
    const component = typeof payload === 'string' ? undefined : payload.component
    const resolved = resolvePreviewSelection(blocks.value, path, component, chromeSelection.value)
    if (!resolved) {
      // 预览有 host 但草稿 blocks 尚未对齐时：仍按 kit 露出属性，避免右侧空白
      if (component && props.kit.some((k) => k.id === component)) {
        selectedId.value = null
        const saved = findChromeBlockInRegions(pageRegions.value, component)
        chromeSelection.value = {
          path,
          component,
          props: { ...(saved?.props || {}) },
        }
      }
      return
    }
    if (resolved.kind === 'content') {
      chromeSelection.value = null
      selectedId.value = resolved.blockId
      return
    }
    selectedId.value = null
    const chrome = resolved.chrome
    const saved = findChromeBlockInRegions(pageRegions.value, chrome.component)
    chromeSelection.value = {
      ...chrome,
      props: { ...(saved?.props || {}), ...(chrome.props || {}) },
    }
  }

  function toggleBlock(id: string, enabled: boolean) {
    blocks.value = mapBlockById(blocks.value, id, (b) => ({ ...b, enabled }))
  }

  function removeBlock(id: string) {
    blocks.value = removeBlockById(blocks.value, id)
    if (selectedId.value === id) selectedId.value = null
  }


  function onSelectChromeKit(kitId: string) {
    const pathByComp: Record<string, string> = {
      site_nav: 'sh/0',
      channel_strip: 'ch/0',
      header_decor: 'hero/0',
      site_footer: 'ft/0',
      bottom_nav: 'bn/0',
    }
    const path = pathByComp[kitId]
    if (!path) return
    onSelectPath({ path, component: kitId })
  }

  function deleteSelected(payload?: { path: string; component?: string }) {
    if (payload) {
      const resolved = resolvePreviewSelection(
        blocks.value,
        payload.path,
        payload.component,
        chromeSelection.value,
      )
      if (!resolved || resolved.kind !== 'content') return
      chromeSelection.value = null
      selectedId.value = resolved.blockId
    }
    if (chromeSelection.value) {
      // 站点壳不在 content 列表，右键删除仅取消选中（与 v10 对受控壳的克制对齐）
      chromeSelection.value = null
      return
    }
    if (!selectedId.value) return
    const targetId = deletionTargetId(blocks.value, selectedId.value)
    removeBlock(targetId)
    selectedId.value = null
  }

  function moveBlock(id: string, delta: number) {
    const idx = blocks.value.findIndex((b) => b.id === id)
    if (idx < 0) return
    const next = idx + delta
    if (next < 0 || next >= blocks.value.length) return
    const copy = [...blocks.value]
    const [row] = copy.splice(idx, 1)
    copy.splice(next, 0, row)
    blocks.value = copy
  }

  function addBlock(kitId: string) {
    insertBlock(kitId)
  }

  function insertBlock(kitId: string, index?: number) {
    const item = props.kit.find((k) => k.id === kitId)
    if (!item) return
    const uid = `${kitId}_${Date.now()}`
    const defaults: Record<string, unknown> = {}
    for (const [key, meta] of Object.entries(item.props_schema || {})) {
      if (meta.default !== undefined) defaults[key] = meta.default
    }
    const row: PbBlock = {
      id: uid,
      component: kitId,
      label: item.name,
      enabled: true,
      props: defaults,
    }
    const next = [...blocks.value]
    const at = index == null ? next.length : Math.max(0, Math.min(index, next.length))
    next.splice(at, 0, row)
    blocks.value = next
    selectedId.value = uid
  }

  function onDropKit(kitId: string) {
    previewDragOver.value = false
    insertBlock(kitId)
    dragKitId.value = null
  }

  function onDropKitAt(payload: { kitId: string; index: number }) {
    chromeSelection.value = null
    insertBlock(payload.kitId, payload.index)
    dragKitId.value = null
  }

  function patchBlock(patch: Partial<PbBlock>) {
    if (chromeSelection.value) {
      const nextProps = { ...chromeSelection.value.props, ...(patch.props || {}) }
      chromeSelection.value = {
        ...chromeSelection.value,
        props: nextProps,
      }
      pageRegions.value = upsertChromeBlockInRegions(
        pageRegions.value,
        chromeSelection.value.component,
        nextProps,
      )
      return
    }
    if (!selectedId.value) return
    const sid = selectedId.value
    blocks.value = mapBlockById(blocks.value, sid, (b) => ({
      ...b,
      ...patch,
      id: b.id,
      props: { ...(b.props || {}), ...(patch.props || {}) },
      slots: patch.slots !== undefined ? patch.slots : b.slots,
    }))
  }

  defineExpose({ refreshPreview })
</script>

<style lang="less" scoped>
  .mac-pb {
    min-height: 480px;
    border: 1px solid #e8e8e8;
    border-radius: 8px;
    overflow: hidden;
  }

  .mac-pb--studio {
    border: none;
    border-radius: 0;
  }

  .mac-pb__layout {
    display: grid;
    grid-template-columns: 260px 1fr 300px;
    min-height: 0;
    height: 100%;
  }

  .mac-pb__aside {
    min-height: 0;
    overflow: hidden;
    display: flex;
    flex-direction: column;
  }
</style>
