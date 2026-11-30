<template>
  <a-button :data-testid="`${testidPrefix}-image-localize-btn`" @click="open">
    {{ $t('components.imageLocalize.entry') }}
  </a-button>

  <a-modal
    v-model:open="visible"
    :title="$t('components.imageLocalize.title')"
    :confirm-loading="submitting"
    :ok-button-props="{ disabled: !canSubmit }"
    :cancel-text="$t('views.common.close')"
    :ok-text="$t('components.imageLocalize.start')"
    :width="560"
    destroy-on-close
    @ok="submit"
  >
    <!-- antd Modal 不会把 data-testid 透传到根节点，标记放在内容上 -->
    <a-form layout="vertical" :data-testid="`${testidPrefix}-image-localize-modal`">
      <a-form-item :label="$t('components.imageLocalize.field')">
        <a-radio-group v-model:value="field" :data-testid="`${testidPrefix}-image-localize-field`">
          <a-radio value="pic">{{ $t('components.imageLocalize.fieldPic') }}</a-radio>
          <a-radio value="content">{{ $t('components.imageLocalize.fieldContent') }}</a-radio>
        </a-radio-group>
      </a-form-item>

      <a-form-item :label="$t('components.imageLocalize.scope')">
        <a-radio-group v-model:value="scope" :data-testid="`${testidPrefix}-image-localize-scope`">
          <a-radio value="all">{{ $t('components.imageLocalize.scopeAll') }}</a-radio>
          <a-radio value="date">{{ $t('components.imageLocalize.scopeDate') }}</a-radio>
        </a-radio-group>
      </a-form-item>

      <a-form-item v-if="scope === 'date'" :label="$t('components.imageLocalize.date')">
        <a-input
          v-model:value="date"
          :placeholder="$t('components.imageLocalize.datePlaceholder')"
          style="max-width: 200px"
          :data-testid="`${testidPrefix}-image-localize-date`"
        />
      </a-form-item>

      <a-form-item :label="$t('components.imageLocalize.mode')">
        <a-radio-group v-model:value="mode" :data-testid="`${testidPrefix}-image-localize-mode`">
          <a-radio value="skip_failed">{{ $t('components.imageLocalize.modeSkipFailed') }}</a-radio>
          <a-radio value="skip_today_failed">{{ $t('components.imageLocalize.modeSkipTodayFailed') }}</a-radio>
          <a-radio value="retry_failed">{{ $t('components.imageLocalize.modeRetryFailed') }}</a-radio>
          <a-radio value="all">{{ $t('components.imageLocalize.modeAll') }}</a-radio>
        </a-radio-group>
      </a-form-item>
    </a-form>

    <a-alert
      v-if="field === 'content'"
      type="info"
      show-icon
      class="mac-img-localize__note"
      :message="$t('components.imageLocalize.contentLimitNote', { max: IMAGE_LOCALIZE_MAX_CONTENT_IMAGES })"
    />

    <a-card v-if="task" size="small" class="mac-img-localize__task" :data-testid="`${testidPrefix}-image-localize-task`">
      <a-descriptions :column="{ xs: 1, sm: 2 }" size="small">
        <a-descriptions-item :label="$t('components.imageLocalize.status')">
          <a-tag :color="statusColor">{{ statusText }}</a-tag>
        </a-descriptions-item>
        <a-descriptions-item :label="$t('components.imageLocalize.total')">{{ dash(task.total) }}</a-descriptions-item>
        <a-descriptions-item :label="$t('components.imageLocalize.processed')">{{ dash(task.processed) }}</a-descriptions-item>
        <a-descriptions-item :label="$t('components.imageLocalize.succeeded')">{{ dash(task.succeeded) }}</a-descriptions-item>
        <a-descriptions-item :label="$t('components.imageLocalize.failed')">{{ dash(task.failed) }}</a-descriptions-item>
        <a-descriptions-item v-if="(task.skipped_images ?? 0) > 0" :label="$t('components.imageLocalize.skipped')">
          {{ dash(task.skipped_images) }}
        </a-descriptions-item>
      </a-descriptions>
      <p v-if="task.status === 'failed' && task.error_message" class="mac-img-localize__hint">{{ task.error_message }}</p>
      <p v-if="isImageLocalizeBusy(task.status)" class="mac-img-localize__hint">{{ $t('components.imageLocalize.pollingHint') }}</p>
    </a-card>
  </a-modal>
</template>

<script lang="ts" setup>
  import { computed, onBeforeUnmount, ref } from 'vue'
  import { message } from 'ant-design-vue'
  import {
    IMAGE_LOCALIZE_FIELDS,
    IMAGE_LOCALIZE_MAX_CONTENT_IMAGES,
    IMAGE_LOCALIZE_MODES,
    IMAGE_LOCALIZE_SCOPES,
    fetchImageLocalizeTask,
    isImageLocalizeBusy,
    startImageLocalize,
    type ImageLocalizeTask,
  } from '@/api/imageLocalize'
  import { useI18n } from '@/hooks/useI18n'

  /**
   * 各内容列表页共用的「图片本地化」入口：一个工具栏按钮 + 参数弹窗 + 进度。
   * `mid` 由页面传入（vod=1/art=2/topic=3/actor=8/role=9/website=11；**manga 不支持**）。
   */
  const props = defineProps<{ mid: number; testidPrefix: string }>()

  const { t } = useI18n()

  const visible = ref(false)
  const submitting = ref(false)
  const field = ref<(typeof IMAGE_LOCALIZE_FIELDS)[number]>('pic')
  const scope = ref<(typeof IMAGE_LOCALIZE_SCOPES)[number]>('all')
  const mode = ref<(typeof IMAGE_LOCALIZE_MODES)[number]>('skip_failed')
  const date = ref('')
  const task = ref<ImageLocalizeTask | null>(null)
  let timer: ReturnType<typeof setInterval> | null = null

  const dateOk = computed(() => scope.value !== 'date' || /^\d{4}-\d{2}-\d{2}$/.test(date.value.trim()))
  const canSubmit = computed(() => !submitting.value && dateOk.value && !isImageLocalizeBusy(task.value?.status))

  const statusColor = computed(() => {
    const s = task.value?.status
    return s === 'done' ? 'green' : s === 'failed' ? 'red' : 'blue'
  })

  const statusText = computed(() => t(`components.imageLocalize.statuses.${task.value?.status || 'queued'}`))

  function dash(v: unknown) {
    return v === null || v === undefined ? '—' : String(v)
  }

  function open() {
    task.value = null
    visible.value = true
  }

  async function submit() {
    if (!dateOk.value) {
      message.warning(t('components.imageLocalize.dateInvalid'))
      return
    }
    submitting.value = true
    try {
      task.value = await startImageLocalize({
        mid: props.mid,
        field: field.value,
        scope: scope.value,
        ...(scope.value === 'date' ? { date: date.value.trim() } : {}),
        mode: mode.value,
      })
      message.success(t('components.imageLocalize.started'))
      syncPolling()
    } catch (e) {
      // 已有任务在跑是 422：按可读文案提示，不当失败弹
      message.warning(e instanceof Error ? e.message : t('components.imageLocalize.startFailed'))
    } finally {
      submitting.value = false
    }
  }

  /** 异步任务：只在 queued/running 时轮询，关窗或卸载即停 */
  function syncPolling() {
    const busy = isImageLocalizeBusy(task.value?.status)
    if (busy && !timer) {
      timer = setInterval(async () => {
        try {
          if (task.value) task.value = await fetchImageLocalizeTask(task.value.id)
        } catch {
          /* 轮询失败不打扰页面 */
        }
        if (!isImageLocalizeBusy(task.value?.status)) stopPolling()
      }, 3000)
    } else if (!busy) {
      stopPolling()
    }
  }

  function stopPolling() {
    if (timer) {
      clearInterval(timer)
      timer = null
    }
  }

  onBeforeUnmount(stopPolling)
</script>

<style scoped>
  .mac-img-localize__note {
    margin-bottom: 12px;
  }

  .mac-img-localize__task {
    margin-top: 4px;
  }

  .mac-img-localize__hint {
    margin: 8px 0 0;
    color: rgba(0, 0, 0, 0.45);
    font-size: 12px;
  }
</style>
