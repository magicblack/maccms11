<script lang="ts" setup>
  import UeditorPlusEditor from '@/components/basic/ueditor-plus/index.vue'

  defineOptions({ name: 'TopicContentEditor' })

  /** 对外只暴露 HTML 字符串，内部实现可整体替换 */
  const html = defineModel<string>({ default: '' })

  withDefaults(
    defineProps<{
      height?: number | string
    }>(),
    { height: 320 },
  )
</script>

<template>
  <div class="topic-content-editor" data-testid="topic-content-editor">
    <UeditorPlusEditor v-model="html" :height="height" />
  </div>
</template>

<style scoped>
  .topic-content-editor {
    width: 100%;
  }
</style>
