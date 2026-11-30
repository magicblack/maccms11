<template>
  <a-space v-if="links.preview || links.designUrl" class="mac-theme-gen__links">
    <a-button v-if="links.preview" size="small" :href="links.preview" target="_blank" rel="noopener" :data-testid="`${testidPrefix}-preview`">
      {{ $t('views.theme_gen.index.previewLink') }}
    </a-button>
    <a-button v-if="links.designUrl" size="small" type="primary" :data-testid="`${testidPrefix}-designer`" @click="emit('open-designer', links.designUrl || '')">
      {{ $t('views.theme_gen.index.openDesigner') }}
    </a-button>
  </a-space>
</template>

<script lang="ts" setup>
  /** 主题 AI 生成 / 应用结果的「预览」与「去设计器」入口（v10 `preview`/`design_url`，）。 */
  import type { ThemeGenLinks } from './types'

  defineOptions({ name: 'ThemeGenResultLinks' })

  defineProps<{ links: ThemeGenLinks; testidPrefix: string }>()

  const emit = defineEmits<{ 'open-designer': [designUrl: string] }>()
</script>

<style lang="less" scoped>
  .mac-theme-gen__links {
    margin-top: 12px;
  }
</style>
