<template>
  <a-button :disabled="!ids.length" :loading="loading" :data-testid="`${res}-generate-tags-btn`" @click="run">
    {{ $t('components.contentBatch.generateTags') }}
  </a-button>
</template>

<script setup lang="ts">
  import { ref } from 'vue'
  import { Modal, message } from 'ant-design-vue'
  import { generateContentTags } from '@/api/contentBatch'
  import { useI18n } from '@/hooks/useI18n'

  /** 勾选行批量生成标签。 */
  const props = defineProps<{ res: 'vod' | 'art' | 'manga'; ids: number[] }>()
  const emit = defineEmits<{ (e: 'done'): void }>()
  const { t } = useI18n()
  const loading = ref(false)

  function run() {
    Modal.confirm({
      title: t('components.contentBatch.confirmGenerateTags', { n: props.ids.length }),
      onOk: async () => {
        loading.value = true
        try {
          const res = await generateContentTags(props.res, [...props.ids])
          message.success(t('components.contentBatch.generateTagsResult', { success: res.success, failed: res.failed }))
          emit('done')
        } catch (e) {
          message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
        } finally {
          loading.value = false
        }
      },
    })
  }
</script>
