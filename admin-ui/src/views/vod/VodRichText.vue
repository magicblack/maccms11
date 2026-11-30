<template>
  <div class="mac-vod-rich-text">
    <UeditorPlusEditor v-model="content" :height="height" :placeholder="placeholder" />
  </div>
</template>

<script lang="ts" setup>
  import { computed } from 'vue'
  import UeditorPlusEditor from '@/components/basic/ueditor-plus'

  defineOptions({ name: 'VodRichText' })

  const props = withDefaults(
    defineProps<{
      modelValue: string
      height?: number | string
      placeholder?: string
    }>(),
    {
      height: 320,
      placeholder: '',
    },
  )

  const emit = defineEmits<{
    'update:modelValue': [string]
  }>()

  const content = computed({
    get: () => props.modelValue || '',
    set: (val: string) => emit('update:modelValue', val),
  })
</script>

<style lang="less" scoped>
  .mac-vod-rich-text {
    width: 100%;
  }
</style>
