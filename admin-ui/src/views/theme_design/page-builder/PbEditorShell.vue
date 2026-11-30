<template>
  <PageBuilder
    ref="builderRef"
    v-model="blocksProxy"
    v-model:regions="regionsProxy"
    studio
    :viewport="viewport"
    :kit="kit"
    :theme="theme"
    :route="route"
    :route-palette="routePalette"
    :page-type="pageType"
    :site-title="siteTitle"
    :nav-links="navLinks"
    :primary-color="primaryColor"
    :bg-color="bgColor"
    :text-color="textColor"
    :preview-url="previewUrl"
    :member-mock="memberMock"
  />
</template>

<script lang="ts" setup>
  import { computed, ref } from 'vue'
  import PageBuilder from './PageBuilder.vue'
  import type { PbBlock, PbKitItem } from './types'
  import type { PbPageRegions } from '../design/mapPbDraft'

  defineOptions({ name: 'PbEditorShell' })

  const props = defineProps<{
    modelValue: PbBlock[]
    regions?: PbPageRegions
    kit: PbKitItem[]
    theme?: string
    route?: string
    siteTitle?: string
    navLinks?: { label: string; url: string }[]
    primaryColor?: string
    bgColor?: string
    textColor?: string
    previewUrl?: string
    memberMock?: string
    viewport?: 'desktop' | 'mobile'
    routePalette?: Record<string, string[]>
    pageType?: string
  }>()

  const builderRef = ref<{ refreshPreview?: () => void } | null>(null)

  defineExpose({
    refreshPreview: () => builderRef.value?.refreshPreview?.(),
  })

  const emit = defineEmits<{
    'update:modelValue': [blocks: PbBlock[]]
    'update:regions': [regions: PbPageRegions]
  }>()

  const blocksProxy = computed({
    get: () => props.modelValue,
    set: (v) => emit('update:modelValue', v),
  })

  const regionsProxy = computed({
    get: () => props.regions || {},
    set: (v: PbPageRegions) => emit('update:regions', v),
  })
</script>
