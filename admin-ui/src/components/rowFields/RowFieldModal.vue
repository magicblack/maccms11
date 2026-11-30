<template>
  <a-modal
    :open="open"
    :title="title"
    :confirm-loading="saving"
    :ok-text="$t('views.common.save')"
    :cancel-text="$t('views.common.cancel')"
    data-testid="row-field-modal"
    @ok="submit"
    @cancel="emit('update:open', false)"
  >
    <a-form layout="vertical">
      <a-form-item v-if="kind === 'type'" :label="$t('components.rowFields.type')" required>
        <a-select
          v-model:value="form.value"
          show-search
          option-filter-prop="label"
          :options="typeOptions"
          data-testid="row-field-type"
        />
      </a-form-item>

      <template v-else-if="kind === 'hits'">
        <a-form-item :label="$t('components.rowFields.start')" required>
          <a-input-number v-model:value="form.start" :min="0" :precision="0" style="width: 100%" data-testid="row-field-start" />
        </a-form-item>
        <a-form-item :label="$t('components.rowFields.end')" :extra="$t('components.rowFields.hitsHint')">
          <a-input-number v-model:value="form.end" :min="0" :precision="0" style="width: 100%" data-testid="row-field-end" />
        </a-form-item>
      </template>

      <a-form-item v-else-if="kind === 'status'" :label="$t('components.rowFields.status')" required>
        <a-radio-group v-model:value="form.value" data-testid="row-field-status">
          <a-radio v-for="o in statusOptions" :key="o.value" :value="o.value">{{ o.label }}</a-radio>
        </a-radio-group>
      </a-form-item>

      <a-form-item v-else :label="title" required>
        <a-select v-model:value="form.value" :options="choiceOptions" data-testid="row-field-value" />
      </a-form-item>

      <a-form-item v-if="kind === 'status' && form.value === 2" :label="$t('components.rowFields.remark')" required>
        <a-textarea v-model:value="form.remark" :rows="3" :maxlength="255" data-testid="row-field-remark" />
      </a-form-item>
      <a-form-item v-if="kind === 'status' && form.value === 4" :label="$t('components.rowFields.publishedAt')" required>
        <div data-testid="row-field-published-at">
          <a-date-picker
            v-model:value="form.publishedAt"
            show-time
            value-format="YYYY-MM-DD HH:mm:ss"
            format="YYYY-MM-DD HH:mm"
            style="width: 100%"
          />
        </div>
      </a-form-item>
    </a-form>
  </a-modal>
</template>

<script setup lang="ts">
  import { computed, reactive, ref, watch } from 'vue'
  import { message } from 'ant-design-vue'
  import dayjs from 'dayjs'
  import { useI18n } from '@/hooks/useI18n'

  /**
   * 列表勾选行快捷修改弹窗。
   * - hits：起始必填；结束留空 = 9999（v10 `if(empty($end)){$end = 9999;}`），起始 = 结束即固定值。
   * - status=2 必填驳回理由，status=4 必填晚于当前的发布时间（发布时间按本地时间 `YYYY-MM-DD HH:mm:ss` 提交）。
   */
  export type RowFieldKind = 'type' | 'hits' | 'lock' | 'copyright' | 'level' | 'status'
  export interface RowFieldPayload {
    value: number
    range?: { start: number; end?: number }
    remark?: string
    publishedAt?: string
  }
  type Option = { label: string; value: number }

  const props = defineProps<{
    open: boolean
    kind: RowFieldKind
    title: string
    typeOptions?: Option[]
    statusOptions?: Option[]
    onSubmit: (payload: RowFieldPayload) => Promise<void>
  }>()
  const emit = defineEmits<{ (e: 'update:open', v: boolean): void }>()
  const { t } = useI18n()

  const saving = ref(false)
  const form = reactive({
    value: undefined as number | undefined,
    start: undefined as number | undefined,
    end: undefined as number | undefined,
    remark: '',
    publishedAt: undefined as string | undefined,
  })

  watch(
    () => props.open,
    (v) => {
      if (!v) return
      Object.assign(form, { value: undefined, start: undefined, end: undefined, remark: '', publishedAt: undefined })
      if (props.kind === 'status') form.value = props.statusOptions?.[0]?.value
    },
  )

  const choiceOptions = computed<Option[]>(() => {
    if (props.kind === 'lock') {
      return [
        { label: t('components.rowFields.unlocked'), value: 0 },
        { label: t('components.rowFields.locked'), value: 1 },
      ]
    }
    if (props.kind === 'copyright') {
      return [
        { label: t('components.rowFields.copyrightOff'), value: 0 },
        { label: t('components.rowFields.copyrightOn'), value: 1 },
      ]
    }
    return Array.from({ length: 10 }, (_, i) => ({ label: i === 0 ? t('components.rowFields.levelNone') : String(i), value: i }))
  })

  function validate(): RowFieldPayload | string {
    if (props.kind === 'hits') {
      if (form.start === undefined || form.start === null) return t('components.rowFields.startRequired')
      const end = form.end === undefined || form.end === null ? undefined : form.end
      if (form.start > (end ?? 9999)) return t('components.rowFields.startGtEnd')
      return { value: form.start, range: { start: form.start, end } }
    }
    if (form.value === undefined || form.value === null) return t('components.rowFields.valueRequired')
    if (props.kind === 'status' && form.value === 2) {
      const remark = form.remark.trim()
      if (remark === '') return t('components.rowFields.remarkRequired')
      return { value: 2, remark }
    }
    if (props.kind === 'status' && form.value === 4) {
      if (!form.publishedAt) return t('components.rowFields.publishedAtRequired')
      if (!dayjs(form.publishedAt).isAfter(dayjs())) return t('components.rowFields.publishedAtFuture')
      return { value: 4, publishedAt: form.publishedAt }
    }
    return { value: form.value }
  }

  async function submit() {
    const payload = validate()
    if (typeof payload === 'string') {
      message.error(payload)
      return
    }
    saving.value = true
    try {
      await props.onSubmit(payload)
      message.success(t('components.rowFields.success'))
      emit('update:open', false)
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
    } finally {
      saving.value = false
    }
  }
</script>
