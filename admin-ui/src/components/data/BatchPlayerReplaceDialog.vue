<template>
  <a-modal
    :open="open"
    :title="$t('components.panels.batchPlayer.title')"
    :footer="null"
    width="720px"
    destroy-on-close
    @cancel="close"
  >
    <div data-testid="batch-player-dialog">
      <a-form layout="vertical" :model="form" data-testid="batch-player-form">
        <a-row :gutter="16">
          <a-col :span="8">
            <a-form-item :label="$t('components.panels.batchPlayer.field')" required>
              <a-radio-group
                v-model:value="form.field"
                :options="fieldOptions"
                data-testid="batch-player-field"
              />
            </a-form-item>
          </a-col>
          <a-col :span="8">
            <a-form-item :label="$t('components.panels.batchPlayer.oldCode')" required>
              <a-input
                v-model:value="form.old"
                allow-clear
                :placeholder="$t('components.panels.batchPlayer.oldPlaceholder')"
                data-testid="batch-player-old"
              />
            </a-form-item>
          </a-col>
          <a-col :span="8">
            <a-form-item :label="$t('components.panels.batchPlayer.newCode')" required>
              <a-input
                v-model:value="form.new"
                allow-clear
                :placeholder="$t('components.panels.batchPlayer.newPlaceholder')"
                data-testid="batch-player-new"
              />
            </a-form-item>
          </a-col>
        </a-row>

        <div class="mac-flex-wrap mac-batch-player__actions">
          <a-button
            type="primary"
            :loading="previewing"
            data-testid="batch-player-preview-btn"
            @click="runPreview"
          >
            {{ $t('components.panels.batchPlayer.previewBtn') }}
          </a-button>
          <a-button
            danger
            :disabled="!canSubmit"
            :loading="submitting"
            data-testid="batch-player-submit-btn"
            @click="runSubmit"
          >
            {{ $t('components.panels.batchPlayer.submitBtn') }}
          </a-button>
          <a-button data-testid="batch-player-close-btn" @click="close">{{ $t('components.panels.common.close') }}</a-button>
        </div>
      </a-form>

      <div v-if="preview" class="mac-batch-player__block" data-testid="batch-player-preview">
        <div class="mac-batch-player__summary">
          {{ $t('components.panels.batchPlayer.hitPrefix') }} <b>{{ preview.matched_count }}</b>
          {{ $t('components.panels.batchPlayer.hitSuffix', { n: preview.sample.length }) }}
        </div>
        <a-table
          :columns="sampleColumns"
          :data-source="preview.sample"
          :pagination="false"
          row-key="id"
          size="small"
          data-testid="batch-player-sample"
        >
          <template #bodyCell="{ column, record }">
            <template v-if="column.key === 'value'">
              <span class="mac-batch-player__value">{{ record.value || $t('components.panels.common.emptyValue') }}</span>
            </template>
          </template>
        </a-table>
      </div>

      <div v-if="task" class="mac-batch-player__block" data-testid="batch-player-task">
        <a-descriptions :column="2" size="small" bordered>
          <a-descriptions-item :label="$t('components.panels.batchPlayer.taskNo')">{{ task.id }}</a-descriptions-item>
          <a-descriptions-item :label="$t('components.panels.common.status')">
            <a-tag
              :color="DATA_REPLACE_STATUS_COLOR[task.status]"
              data-testid="batch-player-task-status"
            >
              {{ statusLabel(task.status) }}
            </a-tag>
          </a-descriptions-item>
          <a-descriptions-item :label="$t('components.panels.batchPlayer.matched')">{{ task.matched_count }}</a-descriptions-item>
          <a-descriptions-item :label="$t('components.panels.batchPlayer.replacedCol')">
            {{ task.replaced_count === null ? '—' : task.replaced_count }}
          </a-descriptions-item>
        </a-descriptions>

        <a-alert
          v-if="task.status === 'failed'"
          type="error"
          show-icon
          class="mac-batch-player__alert"
          :message="task.error_message || $t('components.panels.batchPlayer.replaceFailed')"
          data-testid="batch-player-task-error"
        />
      </div>
    </div>
  </a-modal>
</template>

<script lang="ts" setup>
  import { computed, onUnmounted, reactive, ref, watch } from 'vue'
  import { message } from 'ant-design-vue'
  import { ApiError } from '@/adapters/http'
  import {
    BATCH_PLAYER_CODE_PATTERN,
    BATCH_PLAYER_FIELD_OPTIONS,
    previewBatchPlayer,
    submitBatchPlayer,
    type BatchPlayerField,
  } from '@/api/batchPlayer'
  import {
    DATA_REPLACE_STATUS_COLOR,
    DATA_REPLACE_STATUS_TEXT,
    fetchDataReplaceTask,
    isDataReplaceFinished,
    type DataReplacePreviewResult,
    type DataReplaceTask,
  } from '@/api/dataReplace'
  import { useI18n } from '@/hooks/useI18n'

  defineOptions({ name: 'BatchPlayerReplaceDialog' })

  const { t } = useI18n()

  const props = defineProps<{ open: boolean }>()
  const emit = defineEmits<{ 'update:open': [value: boolean] }>()

  const FIELD_LABEL_KEYS: Record<string, string> = {
    flag: 'components.panels.batchPlayer.fieldFlag',
    server: 'components.panels.batchPlayer.fieldServer',
  }
  const STATUS_LABEL_KEYS: Record<string, string> = {
    queued: 'components.panels.batchPlayer.statusQueued',
    running: 'components.panels.batchPlayer.statusRunning',
    done: 'components.panels.batchPlayer.statusDone',
    failed: 'components.panels.batchPlayer.statusFailed',
  }
  const statusLabel = (v: string) => (STATUS_LABEL_KEYS[v] ? t(STATUS_LABEL_KEYS[v]) : DATA_REPLACE_STATUS_TEXT[v as keyof typeof DATA_REPLACE_STATUS_TEXT] ?? String(v))

  const fieldOptions = computed(() =>
    BATCH_PLAYER_FIELD_OPTIONS.map((o) => ({ ...o, label: t(FIELD_LABEL_KEYS[String(o.value)] ?? '') || o.label })),
  )

  const previewing = ref(false)
  const submitting = ref(false)
  const preview = ref<DataReplacePreviewResult | null>(null)
  const previewedField = ref<BatchPlayerField>('flag')
  const task = ref<DataReplaceTask | null>(null)

  const form = reactive({
    field: 'flag' as BatchPlayerField,
    old: '',
    new: '',
  })

  const sampleColumns = computed(() => [
    { title: 'ID', dataIndex: 'id', key: 'id', width: 100 },
    { title: t('components.panels.batchPlayer.colCurrentCode'), key: 'value' },
  ])

  /** 预览时的条件与当前表单一致，才允许提交（指纹覆盖的是那批行） */
  const previewStale = computed(() => {
    if (!preview.value) return true
    return previewedField.value !== form.field || preview.value.search !== form.old.trim()
  })

  const canSubmit = computed(
    () => !!preview.value && !previewStale.value && preview.value.matched_count > 0 && !submitting.value,
  )

  /** 标识改动后旧指纹作废，避免带着过期条件执行 */
  watch(
    () => [form.field, form.old],
    () => {
      preview.value = null
    },
  )

  function close() {
    stopPolling()
    preview.value = null
    task.value = null
    form.old = ''
    form.new = ''
    emit('update:open', false)
  }

  function codeInvalidMessage(isOld: boolean) {
    return isOld
      ? t('components.panels.batchPlayer.oldCodeInvalid')
      : t('components.panels.batchPlayer.newCodeInvalid')
  }

  function checkForm(): boolean {
    if (!BATCH_PLAYER_CODE_PATTERN.test(form.old.trim())) {
      message.warning(codeInvalidMessage(true))
      return false
    }
    if (!BATCH_PLAYER_CODE_PATTERN.test(form.new.trim())) {
      message.warning(codeInvalidMessage(false))
      return false
    }
    return true
  }

  async function runPreview() {
    if (!BATCH_PLAYER_CODE_PATTERN.test(form.old.trim())) {
      message.warning(codeInvalidMessage(true))
      return
    }
    previewing.value = true
    try {
      previewedField.value = form.field
      preview.value = await previewBatchPlayer({ field: form.field, old: form.old.trim() })
      if (!preview.value.matched_count) message.info(t('components.panels.batchPlayer.noMatch'))
    } catch (e) {
      preview.value = null
      message.error(e instanceof Error ? e.message : t('components.panels.batchPlayer.previewFailed'))
    } finally {
      previewing.value = false
    }
  }

  async function runSubmit() {
    if (!preview.value || previewStale.value || !checkForm()) return
    submitting.value = true
    try {
      const created = await submitBatchPlayer({
        field: previewedField.value,
        old: preview.value.search,
        new: form.new.trim(),
        fingerprint: preview.value.fingerprint,
      })
      task.value = created
      message.success(t('components.panels.batchPlayer.submitted'))
      startPolling(created.id)
    } catch (e) {
      if (e instanceof ApiError && e.error === 'data_replace_fingerprint_stale') {
        preview.value = null
        message.error(t('components.panels.batchPlayer.fingerprintStale'))
      } else {
        message.error(e instanceof Error ? e.message : t('components.panels.common.submitFailed'))
      }
    } finally {
      submitting.value = false
    }
  }

  let pollTimer: ReturnType<typeof setInterval> | null = null

  function stopPolling() {
    if (pollTimer !== null) {
      clearInterval(pollTimer)
      pollTimer = null
    }
  }

  function startPolling(id: number) {
    stopPolling()
    pollTimer = setInterval(() => {
      void refreshTask(id)
    }, 2000)
  }

  async function refreshTask(id: number) {
    try {
      const latest = await fetchDataReplaceTask(id)
      task.value = latest
      if (isDataReplaceFinished(latest.status)) {
        stopPolling()
        if (latest.status === 'done') message.success(t('components.panels.batchPlayer.replaceDone'))
      }
    } catch (e) {
      stopPolling()
      message.error(e instanceof Error ? e.message : t('components.panels.batchPlayer.pollFailed'))
    }
  }

  watch(
    () => props.open,
    (value) => {
      if (!value) stopPolling()
    },
  )

  onUnmounted(stopPolling)
</script>

<style lang="less" scoped>
  .mac-batch-player__actions {
    align-items: center;
    margin-bottom: 0;
  }

  .mac-batch-player__block {
    margin-top: 16px;
  }

  .mac-batch-player__summary {
    margin-bottom: 12px;
  }

  .mac-batch-player__alert {
    margin-top: 12px;
  }

  .mac-batch-player__value {
    color: var(--mac-admin-muted, #64748b);
    font-size: 12px;
    word-break: break-all;
  }
</style>
