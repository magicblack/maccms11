<template>
  <div class="mac-pb-preview" data-testid="pb-preview-canvas">
    <div class="mac-pb-preview__chrome">
      <div class="mac-pb-preview__bar">
        <span class="mac-pb-preview__dot" />
        <span class="mac-pb-preview__dot" />
        <span class="mac-pb-preview__dot" />
      </div>
      <div class="mac-pb-preview__header">
        <span class="mac-pb-preview__logo">{{ siteTitle }}</span>
        <span v-for="link in navLinks" :key="link.url" class="mac-pb-preview__nav">{{ link.label }}</span>
      </div>
    </div>
    <div class="mac-pb-preview__body">
      <a-empty v-if="!enabledBlocks.length" :description="$t('views.theme_design.pageBuilder.previewCanvas.k909a73')" />
      <div
        v-for="block in enabledBlocks"
        :key="block.id"
        class="mac-pb-preview__block"
        :class="{ 'is-selected': block.id === selectedId }"
        @click="emit('select', block.id)"
      >
        <div class="mac-pb-preview__block-title">{{ block.label }}</div>
        <div class="mac-pb-preview__block-body">
          <template v-if="block.id.includes('banner') || block.id.includes('hero')">
            <div class="mac-pb-preview__hero" :style="{ background: primaryColor }">{{ $t('views.theme_design.pageBuilder.previewCanvas.k9e141d') }}</div>
          </template>
          <template v-else-if="block.id.includes('list')">
            <div class="mac-pb-preview__grid">
              <div v-for="n in previewCount(block)" :key="n" class="mac-pb-preview__card">
                <div class="mac-pb-preview__thumb" />
                <div class="mac-pb-preview__title">{{ $t('views.theme_design.pageBuilder.previewCanvas.k8fd578') }} {{ n }}</div>
              </div>
            </div>
          </template>
          <template v-else>
            <div class="mac-pb-preview__placeholder">{{ block.label }} {{ $t('views.theme_design.pageBuilder.previewCanvas.k2e3d4d') }}</div>
          </template>
        </div>
      </div>
    </div>
  </div>
</template>

<script lang="ts" setup>
  import { computed } from 'vue'
  import type { PbBlock } from './types'

  defineOptions({ name: 'PbPreviewCanvas' })

  const props = defineProps<{
    blocks: PbBlock[]
    selectedId: string | null
    siteTitle?: string
    navLinks?: { label: string; url: string }[]
    primaryColor?: string
  }>()

  const emit = defineEmits<{ select: [id: string] }>()

  const enabledBlocks = computed(() => props.blocks.filter((b) => b.enabled))

  function previewCount(block: PbBlock) {
    const num = Number(block.props?.num ?? 6)
    return Math.max(2, Math.min(8, num))
  }
</script>

<style lang="less" scoped>
  .mac-pb-preview {
    height: 100%;
    overflow: auto;
    background: #f4f6f9;
    border-radius: 8px;
    border: 1px solid #e8e8e8;
  }

  .mac-pb-preview__chrome {
    background: #fff;
    border-bottom: 1px solid #eee;
  }

  .mac-pb-preview__bar {
    display: flex;
    gap: 6px;
    padding: 8px 12px;
    border-bottom: 1px solid #f5f5f5;
  }

  .mac-pb-preview__dot {
    width: 10px;
    height: 10px;
    border-radius: 50%;
    background: #e0e0e0;
  }

  .mac-pb-preview__header {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 10px 16px;
    font-size: 13px;
  }

  .mac-pb-preview__logo {
    font-weight: 600;
    margin-right: 8px;
  }

  .mac-pb-preview__nav {
    color: #666;
  }

  .mac-pb-preview__body {
    padding: 12px;
  }

  .mac-pb-preview__block {
    margin-bottom: 12px;
    border: 1px dashed transparent;
    border-radius: 8px;
    background: #fff;
    overflow: hidden;
  }

  .mac-pb-preview__block.is-selected {
    border-color: #4f46e5;
    box-shadow: 0 0 0 1px rgba(79, 70, 229, 0.15);
  }

  .mac-pb-preview__block-title {
    padding: 8px 12px;
    font-size: 12px;
    color: #888;
    border-bottom: 1px solid #f0f0f0;
  }

  .mac-pb-preview__block-body {
    padding: 12px;
  }

  .mac-pb-preview__hero {
    height: 120px;
    border-radius: 8px;
    display: flex;
    align-items: center;
    justify-content: center;
    color: #fff;
    font-size: 14px;
  }

  .mac-pb-preview__grid {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 8px;
  }

  .mac-pb-preview__card {
    font-size: 12px;
  }

  .mac-pb-preview__thumb {
    height: 56px;
    border-radius: 6px;
    background: linear-gradient(135deg, #e8eaf6, #f3e8ff);
    margin-bottom: 4px;
  }

  .mac-pb-preview__title {
    color: #555;
  }

  .mac-pb-preview__placeholder {
    padding: 24px;
    text-align: center;
    color: #999;
    background: #fafafa;
    border-radius: 6px;
  }
</style>
