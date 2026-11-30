<template>
  <div class="mac-rc-status" :data-testid="testId">
    <a-tag :color="color">{{ label }}</a-tag>
    <span
      v-if="reasonText"
      class="mac-rc-status__reason"
      :title="reasonFull"
    >{{ reasonText }}</span>
    <div v-if="timeText" class="mac-rc-status__time">{{ timeText }}</div>
    <a class="mac-rc-status__logs" data-testid="rc-row-logs" @click="$emit('open-logs')">{{
      $t('views.resource_check.link_logs')
    }}</a>
  </div>
</template>

<script setup lang="ts">
  import { computed } from 'vue'
  import { useI18n } from 'vue-i18n'

  const props = withDefaults(
    defineProps<{
      checkState?: number | string | null
      checkReason?: string | null
      checkTime?: number | string | null
      testId?: string
    }>(),
    {
      checkState: 0,
      checkReason: '',
      checkTime: 0,
      testId: 'rc-status-cell',
    },
  )

  defineEmits<{ (e: 'open-logs'): void }>()

  const { t } = useI18n()

  const state = computed(() => Number(props.checkState ?? 0))
  const label = computed(() => t(`views.resource_check.st_${state.value}`))
  const color = computed(() => {
    const s = state.value
    if (s === 1) return 'green'
    if (s === 2) return 'orange'
    if (s === 3 || s === 4) return 'red'
    return 'default'
  })
  const reasonFull = computed(() => String(props.checkReason || '').trim())
  const reasonText = computed(() => {
    const s = reasonFull.value
    if (!s) return ''
    return s.length > 40 ? `${s.slice(0, 40)}…` : s
  })
  const timeText = computed(() => {
    const ts = Number(props.checkTime ?? 0)
    if (!ts) return ''
    const d = new Date(ts * 1000)
    const pad = (n: number) => String(n).padStart(2, '0')
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}`
  })
</script>

<style scoped>
  .mac-rc-status {
    display: flex;
    flex-direction: column;
    gap: 2px;
    line-height: 1.35;
    max-width: 100%;
    min-width: 0;
  }
  .mac-rc-status :deep(.ant-tag) {
    align-self: flex-start;
    max-width: 100%;
    margin-inline-end: 0;
    white-space: normal;
  }
  .mac-rc-status__reason {
    color: rgba(0, 0, 0, 0.65);
    font-size: 12px;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }
  .mac-rc-status__time {
    color: rgba(0, 0, 0, 0.45);
    font-size: 12px;
  }
  .mac-rc-status__logs {
    font-size: 12px;
  }
</style>
