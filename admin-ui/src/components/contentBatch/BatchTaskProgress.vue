<template>
  <div v-if="task" class="mac-batch-task" data-testid="batch-task-progress">
    <a-progress :percent="percent" :status="progressStatus" />
    <div class="mac-batch-task__text" data-testid="batch-task-text">
      {{ $t(`components.contentBatch.status_${task.status}`) }} ·
      {{ $t('components.contentBatch.progress', { processed: task.processed, matched: task.matched, updated: task.updated }) }}
    </div>
    <div v-if="task.skipped > 0" class="mac-batch-task__skipped" data-testid="batch-task-skipped">
      {{ $t('components.contentBatch.skipped', { skipped: task.skipped }) }}
      <span v-if="skippedIdsText">{{ $t('components.contentBatch.skippedSample', { ids: skippedIdsText }) }}</span>
    </div>
  </div>
</template>

<script setup lang="ts">
  import { computed } from 'vue'
  import type { ContentBatchTask } from '@/api/contentBatch'

  /** 按筛选批量的任务进度。支持 optional 的 skipped_ids 样例展示。 */
  type ProgressTask = Omit<ContentBatchTask, 'status'> & { status: ContentBatchTask['status'] | 'partial'; skipped_ids?: number[] }
  const props = defineProps<{ task: ProgressTask | null }>()

  const percent = computed(() => {
    if (!props.task) return 0
    if (props.task.status === 'done' || props.task.status === 'partial') return 100
    return props.task.matched > 0 ? Math.min(99, Math.floor((props.task.processed / props.task.matched) * 100)) : 0
  })

  const progressStatus = computed(() => {
    if (!props.task) return undefined
    if (props.task.status === 'failed') return 'exception'
    if (props.task.status === 'partial') return 'normal'
    if (props.task.status === 'done') return 'success'
    return 'active'
  })

  const skippedIdsText = computed(() => {
    const ids = props.task?.skipped_ids
    if (!ids || !ids.length) return ''
    const sample = ids.slice(0, 100)
    return sample.join(', ')
  })
</script>

<style scoped>
  .mac-batch-task {
    margin-bottom: 16px;
  }

  .mac-batch-task__text {
    color: rgba(0, 0, 0, 0.55);
    font-size: 12px;
  }

  .mac-batch-task__skipped {
    color: #d48806;
    font-size: 12px;
    margin-top: 2px;
  }
</style>
