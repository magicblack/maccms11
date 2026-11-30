<template>
  <div class="cal-pins-editor" data-testid="cal-pins-editor">
    <p class="cal-pins-editor__hint">{{ t('components.panels.calPinsEditor.hint') }}</p>

    <div class="cal-pins-editor__form">
      <div class="cal-pins-editor__row">
        <label class="cal-pins-editor__label">{{ t('components.panels.calPinsEditor.date') }}</label>
        <a-date-picker
          :value="nullableValue(draftDate)"
          value-format="YYYY-MM-DD"
          :disabled="disabled"
          :placeholder="t('components.panels.calPinsEditor.datePh')"
          @update:value="(value) => (draftDate = toStringOrNull(value))"
          data-testid="cal-pins-date"
          style="width: 100%"
        />
      </div>
      <div class="cal-pins-editor__row">
        <label class="cal-pins-editor__label">{{ t('components.panels.calPinsEditor.vod') }}</label>
        <MacVodPicker
          v-model="draftVodId"
          block
          :disabled="disabled"
          input-test-id="cal-pins-vod"
          @pick="onPick"
        />
      </div>
      <div class="cal-pins-editor__row">
        <label class="cal-pins-editor__label">{{ t('components.panels.calPinsEditor.label') }}</label>
        <a-input
          v-model:value="draftLabel"
          :disabled="disabled"
          :maxlength="40"
          :placeholder="t('components.panels.calPinsEditor.labelPh')"
          data-testid="cal-pins-label"
        />
      </div>
      <a-button
        type="primary"
        :disabled="disabled || !canAdd"
        data-testid="cal-pins-add"
        @click="addPin"
      >
        {{ t('components.panels.calPinsEditor.add') }}
      </a-button>
    </div>

    <a-list
      v-if="parsed.length"
      size="small"
      bordered
      class="cal-pins-editor__list"
      :data-source="parsed"
      data-testid="cal-pins-list"
    >
      <template #renderItem="{ item, index }">
        <a-list-item>
          <div class="cal-pins-editor__item">
            <strong>{{ item.date }}</strong>
            <span>#{{ item.vodId }} {{ item.nameHint }}</span>
            <span v-if="item.label" class="cal-pins-editor__tag">{{ item.label }}</span>
            <code class="cal-pins-editor__raw">{{ item.raw }}</code>
          </div>
          <template #actions>
            <a-button
              type="link"
              size="small"
              danger
              :disabled="disabled"
              :data-testid="`cal-pins-remove-${index}`"
              @click="removeAt(index)"
            >
              {{ t('components.panels.calPinsEditor.remove') }}
            </a-button>
          </template>
        </a-list-item>
      </template>
    </a-list>
    <p v-else class="cal-pins-editor__empty">{{ t('components.panels.calPinsEditor.empty') }}</p>
  </div>
</template>

<script lang="ts" setup>
  import { computed, ref } from 'vue'
  import dayjs from 'dayjs'
  import MacVodPicker from '@/components/mac/MacVodPicker.vue'
  import { useI18n } from '@/hooks/useI18n'
  import { nullableValue, toStringOrNull } from '@/utils/antdValue'

  defineOptions({ name: 'CalPinsEditor' })

  const props = withDefaults(
    defineProps<{
      modelValue?: string[]
      disabled?: boolean
    }>(),
    {
      modelValue: () => [],
      disabled: false,
    },
  )

  const emit = defineEmits<{
    'update:modelValue': [value: string[]]
  }>()

  const { t } = useI18n()

  const draftDate = ref<string | null>(dayjs().format('YYYY-MM-DD'))
  const draftVodId = ref('')
  const draftVodName = ref('')
  const draftLabel = ref('')

  type PinRow = { raw: string; date: string; vodId: string; label: string; nameHint: string }

  function parseLine(raw: string): PinRow | null {
    const line = raw.trim()
    if (!line) return null
    const parts = line.split('#')
    if (parts.length < 2) {
      return { raw: line, date: '?', vodId: '?', label: '', nameHint: t('components.panels.calPinsEditor.invalid') }
    }
    const date = parts[0].trim()
    const vodId = parts[1].trim()
    const label = parts.length > 2 ? parts.slice(2).join('#').trim() : ''
    return { raw: line, date, vodId, label, nameHint: '' }
  }

  const parsed = computed(() => {
    const list = Array.isArray(props.modelValue) ? props.modelValue : []
    return list.map((raw) => parseLine(String(raw))).filter((x): x is PinRow => x !== null)
  })

  const canAdd = computed(() => {
    const date = String(draftDate.value ?? '').trim()
    const vod = draftVodId.value.trim()
    return /^\d{4}-\d{2}-\d{2}$/.test(date) && /^\d+$/.test(vod) && Number(vod) > 0
  })

  function onPick(payload: { id: number; name: string }) {
    draftVodId.value = String(payload.id)
    draftVodName.value = payload.name
  }

  function addPin() {
    if (!canAdd.value || props.disabled) return
    const date = String(draftDate.value).trim()
    const vod = draftVodId.value.trim()
    const label = draftLabel.value.trim()
    const line = label ? `${date}#${vod}#${label}` : `${date}#${vod}`
    const next = [...(Array.isArray(props.modelValue) ? props.modelValue : []).map(String)]
    // 同周同片：后写覆盖 — 这里按整行替换同 date+vod 的旧项
    const filtered = next.filter((row) => {
      const p = parseLine(row)
      return !(p && p.date === date && p.vodId === vod)
    })
    filtered.push(line)
    emit('update:modelValue', filtered)
    draftLabel.value = ''
  }

  function removeAt(index: number) {
    if (props.disabled) return
    const next = [...(Array.isArray(props.modelValue) ? props.modelValue : [])]
    next.splice(index, 1)
    emit('update:modelValue', next.map(String))
  }
</script>

<style scoped>
  .cal-pins-editor {
    display: flex;
    flex-direction: column;
    gap: 12px;
  }
  .cal-pins-editor__hint,
  .cal-pins-editor__empty {
    margin: 0;
    color: rgba(0, 0, 0, 0.45);
    font-size: 12px;
  }
  .cal-pins-editor__form {
    display: flex;
    flex-direction: column;
    gap: 10px;
    padding: 12px;
    border: 1px dashed #d9d9d9;
    border-radius: 8px;
    background: #fafafa;
  }
  .cal-pins-editor__row {
    display: flex;
    flex-direction: column;
    gap: 4px;
  }
  .cal-pins-editor__label {
    font-size: 12px;
    color: rgba(0, 0, 0, 0.65);
  }
  .cal-pins-editor__item {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    align-items: baseline;
  }
  .cal-pins-editor__tag {
    padding: 0 6px;
    border-radius: 4px;
    background: #e6f4ff;
    font-size: 12px;
  }
  .cal-pins-editor__raw {
    font-size: 11px;
    color: rgba(0, 0, 0, 0.35);
  }
  .cal-pins-editor__list {
    background: #fff;
  }
</style>
