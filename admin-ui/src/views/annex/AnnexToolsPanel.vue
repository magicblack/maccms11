<template>
  <a-modal
    :open="open"
    :title="modalTitle"
    :width="920"
    :mask-closable="false"
    :confirm-loading="confirmLoading"
    destroy-on-close
    data-testid="annex-tools-modal"
    @cancel="closeModal"
  >
    <a-spin :spinning="busy">
      <p v-if="toolDesc" class="mac-annex-tools__desc">{{ toolDesc }}</p>

      <template v-if="phase === 'previewing'">
        <a-alert type="info" show-icon :message="t('views.annex.toolPreviewRunning')" />
      </template>

      <template v-else-if="phase === 'preview' && preview">
        <a-alert
          v-if="preview.status === 'failed'"
          type="error"
          show-icon
          :message="preview.error_message || t('views.annex.toolPreviewFailed')"
          class="mac-annex-tools__alert"
        />
        <template v-else>
          <div class="mac-annex-tools__summary">
            <span>{{ t('views.annex.toolCandidateCount', { n: preview.candidate_count ?? 0 }) }}</span>
            <a-tag v-if="preview.truncated" color="warning">{{ t('views.annex.toolTruncated') }}</a-tag>
          </div>
          <a-table
            size="small"
            :pagination="{ pageSize: 10, showSizeChanger: true }"
            :columns="previewColumns"
            :data-source="preview.rows"
            row-key="id"
            :scroll="{ y: 320 }"
          />
        </template>
      </template>

      <template v-else-if="phase === 'executing'">
        <a-alert type="info" show-icon :message="t('views.annex.toolExecutionRunning')" />
      </template>

      <template v-else-if="phase === 'result' && execution">
        <a-alert
          v-if="execution.status === 'failed'"
          type="error"
          show-icon
          :message="execution.error_message || t('views.annex.toolExecutionFailed')"
        />
        <a-result
          v-else
          status="success"
          :title="t('views.annex.toolExecutionDone')"
          :sub-title="
            t('views.annex.toolExecutionStats', {
              processed: execution.processed_count ?? 0,
              skipped: execution.skipped_count ?? 0,
            })
          "
        />
      </template>
    </a-spin>

    <template #footer>
      <a-button @click="closeModal">{{ t('views.common.cancel') }}</a-button>
      <a-button
        v-if="phase === 'preview' && preview?.status === 'done'"
        type="primary"
        :loading="confirmLoading"
        data-testid="annex-tool-confirm"
        @click="confirmExecute"
      >
        {{ confirmLabel }}
      </a-button>
    </template>
  </a-modal>
</template>

<script lang="ts" setup>
  import { computed, onUnmounted, ref, watch } from 'vue'
  import { message } from 'ant-design-vue'
  import type { AnnexToolExecutionTask } from '@/api/generated/models/annexToolExecutionTask'
  import type { AnnexToolPreviewTask } from '@/api/generated/models/annexToolPreviewTask'
  import {
    type AnnexToolKind,
    executeAnnexTool,
    isAnnexToolFingerprintStale,
    pollAnnexToolExecution,
    pollAnnexToolPreview,
    startAnnexToolPreview,
  } from '@/api/annexTools'
  import { useI18n } from '@/hooks/useI18n'

  defineOptions({ name: 'AnnexToolsPanel' })

  const props = defineProps<{
    open: boolean
    kind: AnnexToolKind | null
  }>()

  const emit = defineEmits<{
    'update:open': [value: boolean]
    finished: []
  }>()

  const { t } = useI18n()

  type Phase = 'idle' | 'previewing' | 'preview' | 'executing' | 'result'

  const phase = ref<Phase>('idle')
  const preview = ref<AnnexToolPreviewTask | null>(null)
  const execution = ref<AnnexToolExecutionTask | null>(null)
  const confirmLoading = ref(false)
  let stopPoll: (() => void) | null = null

  const busy = computed(() => phase.value === 'previewing' || phase.value === 'executing')

  const modalTitle = computed(() => {
    if (props.kind === 'verify') return t('views.annex.k4a5e40')
    if (props.kind === 'init') return t('views.annex.k9e02ae')
    if (props.kind === 'scan') return t('views.annex.toolScanStorage')
    return t('views.annex.attachmentManage')
  })

  const toolDesc = computed(() => {
    if (props.kind === 'verify') return t('views.annex.toolVerifyDesc')
    if (props.kind === 'init') return t('views.annex.kf49bdc')
    if (props.kind === 'scan') return t('views.annex.toolScanDesc')
    return ''
  })

  const confirmLabel = computed(() => {
    if (props.kind === 'verify') return t('views.annex.toolConfirmVerify')
    return t('views.annex.toolConfirmExecute')
  })

  const previewColumns = computed(() => [
    { title: 'ID', dataIndex: 'id', width: 72 },
    { title: t('views.annex.toolColAnnexId'), dataIndex: 'annex_id', width: 96 },
    { title: t('views.annex.toolColDisk'), dataIndex: 'disk', width: 100 },
    { title: t('views.annex.k20ab32'), dataIndex: 'path', ellipsis: true },
  ])

  function clearPoll() {
    stopPoll?.()
    stopPoll = null
  }

  function resetState() {
    clearPoll()
    phase.value = 'idle'
    preview.value = null
    execution.value = null
    confirmLoading.value = false
  }

  function closeModal() {
    resetState()
    emit('update:open', false)
  }

  async function beginPreview(kind: AnnexToolKind) {
    resetState()
    phase.value = 'previewing'
    try {
      const created = await startAnnexToolPreview(kind)
      preview.value = created
      const { stop } = pollAnnexToolPreview(kind, created.id, (task) => {
        preview.value = task
        if (task.status === 'done' || task.status === 'failed') {
          phase.value = 'preview'
          clearPoll()
        }
      })
      stopPoll = stop
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.annex.toolPreviewFailed'))
      closeModal()
    }
  }

  async function confirmExecute() {
    if (!props.kind || !preview.value || preview.value.status !== 'done') return
    const fingerprint = preview.value.confirm_fingerprint
    if (!fingerprint) {
      message.error(t('views.annex.toolPreviewFailed'))
      return
    }
    confirmLoading.value = true
    phase.value = 'executing'
    try {
      const created = await executeAnnexTool(props.kind, preview.value.id, fingerprint)
      execution.value = created
      const { stop } = pollAnnexToolExecution(props.kind, created.id, (task) => {
        execution.value = task
        if (task.status === 'done' || task.status === 'failed') {
          phase.value = 'result'
          clearPoll()
          if (task.status === 'done') {
            message.success(t('views.annex.toolExecutionDone'))
            emit('finished')
          }
        }
      })
      stopPoll = stop
    } catch (e) {
      if (isAnnexToolFingerprintStale(e)) {
        message.error(t('views.annex.toolFingerprintStale'))
        if (props.kind) await beginPreview(props.kind)
      } else {
        message.error(e instanceof Error ? e.message : t('views.annex.toolExecutionFailed'))
        phase.value = 'preview'
      }
    } finally {
      confirmLoading.value = false
    }
  }

  watch(
    () => [props.open, props.kind] as const,
    ([open, kind]) => {
      if (open && kind) void beginPreview(kind)
      if (!open) resetState()
    },
  )

  onUnmounted(clearPoll)
</script>

<style lang="less" scoped>
  .mac-annex-tools__desc {
    margin: 0 0 12px;
    color: rgba(0, 0, 0, 0.65);
    font-size: 13px;
    line-height: 1.6;
  }

  .mac-annex-tools__alert {
    margin-bottom: 12px;
  }

  .mac-annex-tools__summary {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
    margin-bottom: 12px;
    font-size: 13px;
  }
</style>
