<template>
  <div class="cal-channels-editor" data-testid="cal-channels-editor">
    <p class="cal-channels-editor__hint">{{ t('components.panels.calChannelsEditor.hint') }}</p>

    <div class="cal-channels-editor__panel">
      <div class="cal-channels-editor__head">
        <span class="cal-channels-editor__badge">{{ rows.length }}/{{ maxRows }}</span>
      </div>

      <div ref="listRef" class="cal-channels-editor__list">
        <div
          v-for="(row, index) in rows"
          :key="`cal-chan-${index}`"
          class="cal-channels-editor__item"
          :class="{ 'is-missing-types': !hasTypes(row.typeIds) }"
          :data-testid="`cal-channels-row-${index}`"
        >
          <span class="cal-channels-editor__handle sortable-handle--rail" />

          <div class="cal-channels-editor__fields">
            <div class="cal-channels-editor__field">
              <label class="cal-channels-editor__label">{{
                t('components.panels.calChannelsEditor.name')
              }}</label>
              <a-input
                :value="row.name"
                :disabled="disabled"
                :maxlength="40"
                :placeholder="t('components.panels.calChannelsEditor.name')"
                :data-testid="`cal-channels-name-${index}`"
                @update:value="(v: string) => patchRow(index, 'name', v)"
              />
            </div>
            <div class="cal-channels-editor__field cal-channels-editor__field--types">
              <label class="cal-channels-editor__label">{{
                t('components.panels.calChannelsEditor.types')
              }}</label>
              <MacTypePicker
                block
                :multiple="true"
                :mid="1"
                :disabled="disabled"
                :model-value="row.typeIds"
                :input-test-id="`cal-channels-types-${index}`"
                @update:model-value="(v: string) => patchRow(index, 'typeIds', v)"
              />
            </div>
          </div>

          <a-button
            size="small"
            danger
            class="cal-channels-editor__remove"
            :disabled="disabled"
            :data-testid="`cal-channels-remove-${index}`"
            @click="removeRow(index)"
          >
            {{ t('components.panels.calChannelsEditor.remove') }}
          </a-button>
        </div>
      </div>

      <p v-if="!rows.length" class="cal-channels-editor__empty">
        {{ t('components.panels.calChannelsEditor.empty') }}
      </p>

      <div class="cal-channels-editor__foot">
        <a-button
          size="small"
          type="dashed"
          :disabled="disabled || rows.length >= maxRows"
          data-testid="cal-channels-add"
          @click="addRow"
        >
          <PlusOutlined />
          {{ t('components.panels.calChannelsEditor.add') }}
        </a-button>
        <span v-if="rows.length >= maxRows" class="cal-channels-editor__limit">
          {{ t('components.panels.calChannelsEditor.limit', { n: maxRows }) }}
        </span>
      </div>
    </div>
  </div>
</template>

<script lang="ts" setup>
  import { onMounted, ref, watch } from 'vue'
  import { PlusOutlined } from '@ant-design/icons-vue'
  import MacTypePicker from '@/components/mac/MacTypePicker.vue'
  import { useSortable } from '@/hooks/useSortable'
  import { useI18n } from '@/hooks/useI18n'

  defineOptions({ name: 'CalChannelsEditor' })

  type ChannelRow = { name: string; typeIds: string }

  const props = withDefaults(
    defineProps<{
      modelValue?: string[]
      disabled?: boolean
      maxRows?: number
    }>(),
    {
      modelValue: () => [],
      disabled: false,
      maxRows: 4,
    },
  )

  const emit = defineEmits<{
    'update:modelValue': [value: string[]]
  }>()

  const { t } = useI18n()
  const listRef = ref<HTMLElement | null>(null)
  const rows = ref<ChannelRow[]>([])

  function parseTypeIds(part: string): string {
    return part
      .split(',')
      .map((s) => s.trim())
      .filter((s) => /^\d+$/.test(s) && Number(s) > 0)
      .filter((id, i, arr) => arr.indexOf(id) === i)
      .join(',')
  }

  function hasTypes(typeIds: string): boolean {
    return parseTypeIds(typeIds) !== ''
  }

  function parseLine(raw: string): ChannelRow | null {
    const line = String(raw).trim()
    if (!line) return null
    const hash = line.indexOf('#')
    if (hash < 0) return { name: line, typeIds: '' }
    return {
      name: line.slice(0, hash).trim(),
      typeIds: parseTypeIds(line.slice(hash + 1)),
    }
  }

  function encode(name: string, typeIds: string): string {
    return `${name.trim()}#${parseTypeIds(typeIds)}`
  }

  function toWire(list: ChannelRow[]): string[] {
    return list
      .filter((row) => hasTypes(row.typeIds))
      .slice(0, props.maxRows)
      .map((row) => encode(row.name || '', row.typeIds))
  }

  function syncFromModel(val: string[] | undefined) {
    const list = (Array.isArray(val) ? val : []).map(String)
    if (JSON.stringify(toWire(rows.value)) === JSON.stringify(list)) {
      // Parent echo of our filtered emit — keep local draft rows (incl. empty type_ids).
      return
    }
    rows.value = list
      .map((raw) => parseLine(raw))
      .filter((x): x is ChannelRow => x !== null)
      .slice(0, props.maxRows)
  }

  watch(
    () => props.modelValue,
    (v) => syncFromModel(v),
    { immediate: true, deep: true },
  )

  function commit() {
    emit('update:modelValue', toWire(rows.value))
  }

  function patchRow(index: number, key: keyof ChannelRow, value: string) {
    if (props.disabled) return
    const next = rows.value.map((row) => ({ ...row }))
    const row = { ...(next[index] ?? { name: '', typeIds: '' }) }
    if (key === 'name') row.name = value
    else row.typeIds = parseTypeIds(value)
    next[index] = row
    rows.value = next
    commit()
  }

  function removeRow(index: number) {
    if (props.disabled) return
    rows.value = rows.value.filter((_, i) => i !== index)
    commit()
  }

  function addRow() {
    if (props.disabled || rows.value.length >= props.maxRows) return
    rows.value = [...rows.value.map((row) => ({ ...row })), { name: '', typeIds: '' }]
    commit()
  }

  onMounted(() => {
    if (!listRef.value) return
    const { initSortable } = useSortable(listRef, {
      handle: '.sortable-handle--rail',
      animation: 200,
      delay: 120,
      delayOnTouchOnly: true,
      onEnd(evt) {
        const oldIndex = evt.oldIndex
        const newIndex = evt.newIndex
        if (oldIndex == null || newIndex == null || oldIndex === newIndex) return
        const next = rows.value.map((row) => ({ ...row }))
        const [moved] = next.splice(oldIndex, 1)
        if (!moved) return
        next.splice(newIndex, 0, moved)
        rows.value = next
        commit()
      },
    })
    initSortable()
  })

</script>

<style scoped>
  .cal-channels-editor {
    display: flex;
    flex-direction: column;
    gap: 12px;
  }

  .cal-channels-editor__hint,
  .cal-channels-editor__empty,
  .cal-channels-editor__limit {
    margin: 0;
    color: rgba(0, 0, 0, 0.45);
    font-size: 12px;
    line-height: 1.5;
  }

  .cal-channels-editor__panel {
    padding: 12px;
    border: 1px solid #e8edf3;
    border-radius: 10px;
    background: #fafbfc;
  }

  .cal-channels-editor__head {
    display: flex;
    justify-content: flex-end;
    margin-bottom: 8px;
  }

  .cal-channels-editor__badge {
    display: inline-flex;
    align-items: center;
    padding: 2px 8px;
    border-radius: 999px;
    background: #f1f5f9;
    color: #64748b;
    font-size: 11px;
    font-weight: 600;
    font-variant-numeric: tabular-nums;
  }

  .cal-channels-editor__list {
    display: flex;
    flex-direction: column;
    gap: 10px;
  }

  .cal-channels-editor__item {
    position: relative;
    display: flex;
    flex-wrap: wrap;
    align-items: flex-start;
    gap: 10px;
    padding: 12px 12px 12px 40px;
    border: 1px solid #e2e8f0;
    border-radius: 10px;
    background: #fff;
  }

  .cal-channels-editor__item.is-missing-types {
    border-color: #fbbf24;
    background: #fffbeb;
  }

  .cal-channels-editor__handle {
    position: absolute;
    left: 0;
    top: 0;
    bottom: 0;
    width: 36px;
    display: flex;
    align-items: center;
    justify-content: center;
    cursor: grab;
    user-select: none;
    border-radius: 10px 0 0 10px;
    background: linear-gradient(90deg, #f1f5f9 0%, rgba(241, 245, 249, 0) 100%);
  }

  .cal-channels-editor__handle:active {
    cursor: grabbing;
  }

  .cal-channels-editor__handle::before {
    content: '';
    width: 4px;
    height: 18px;
    border-radius: 2px;
    background: repeating-linear-gradient(
      to bottom,
      #94a3b8 0,
      #94a3b8 2px,
      transparent 2px,
      transparent 5px
    );
    box-shadow: 6px 0 0 0 #cbd5e1;
  }

  .cal-channels-editor__fields {
    flex: 1 1 240px;
    display: flex;
    flex-direction: column;
    gap: 8px;
    min-width: 0;
  }

  .cal-channels-editor__field {
    display: flex;
    flex-direction: column;
    gap: 4px;
  }

  .cal-channels-editor__label {
    font-size: 12px;
    color: rgba(0, 0, 0, 0.65);
  }

  .cal-channels-editor__remove {
    align-self: flex-start;
    margin-top: 22px;
  }

  .cal-channels-editor__foot {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 12px;
    margin-top: 12px;
    padding-top: 10px;
    border-top: 1px dashed #dce3eb;
  }
</style>
