<template>
  <div class="mac-sys-form__surface" data-testid="tpl-companion-fields">
    <fieldset
      v-for="block in blocks"
      :key="block.id"
      class="mac-layui-field mac-companion-fieldset"
      :data-testid="`companion-fieldset-${block.id}`"
    >
      <legend class="mac-layui-field__legend">{{ t(block.legendKey) }}</legend>
      <div class="mac-layui-field__box">
        <template v-if="block.sections?.length">
          <fieldset
            v-for="section in block.sections"
            :key="section.id"
            class="mac-layui-field mac-companion-fieldset__section"
            :data-testid="`companion-fieldset-section-${section.id}`"
          >
            <legend class="mac-layui-field__legend">{{ t(section.legendKey) }}</legend>
            <div class="mac-layui-field__box">
              <template v-for="inner in section.blocks" :key="inner.id">
                <div
                  v-if="inner.kind === 'pair'"
                  class="mac-companion-pair"
                  :data-testid="`companion-pair-${inner.pair}`"
                >
                  <a-form-item
                    v-for="field in inner.fields"
                    :key="field.key"
                    :label="field.label"
                    :extra="fieldExtra(field)"
                  >
                    <a-input
                      v-model:value="text[field.key]"
                      :disabled="!canUpdate"
                      :data-testid="`companion-field-${field.key}`"
                    />
                  </a-form-item>
                </div>
                <CompanionFieldControl
                  v-else
                  :block="inner"
                  :can-update="canUpdate"
                  :text="text"
                  :type-text="typeText"
                  :lists="lists"
                  :rows="rows"
                  :flags="flags"
                  @upload="onUpload"
                  @add-row="addRow"
                  @remove-row="removeRow"
                  @move="move"
                  @split-vods="(key, v) => (lists[key] = splitVodIds(v))"
                  @set-text="(key, v) => (text[key] = v)"
                  @set-type-text="(key, v) => (typeText[key] = v)"
                  @set-list="(key, v) => (lists[key] = v)"
                  @set-flag="(key, v) => (flags[key] = v)"
                />
              </template>
            </div>
          </fieldset>
        </template>
        <template v-else>
          <template v-for="inner in block.blocks" :key="inner.id">
            <div
              v-if="inner.kind === 'pair'"
              class="mac-companion-pair"
              :data-testid="`companion-pair-${inner.pair}`"
            >
              <a-form-item
                v-for="field in inner.fields"
                :key="field.key"
                :label="field.label"
                :extra="fieldExtra(field)"
              >
                <a-input
                  v-model:value="text[field.key]"
                  :disabled="!canUpdate"
                  :data-testid="`companion-field-${field.key}`"
                />
              </a-form-item>
            </div>
            <CompanionFieldControl
              v-else
              :block="inner"
              :can-update="canUpdate"
              :text="text"
              :type-text="typeText"
              :lists="lists"
              :rows="rows"
              :flags="flags"
              @upload="onUpload"
              @add-row="addRow"
              @remove-row="removeRow"
              @move="move"
              @split-vods="(key, v) => (lists[key] = splitVodIds(v))"
              @set-text="(key, v) => (text[key] = v)"
              @set-type-text="(key, v) => (typeText[key] = v)"
              @set-list="(key, v) => (lists[key] = v)"
              @set-flag="(key, v) => (flags[key] = v)"
            />
          </template>
        </template>
      </div>
    </fieldset>
  </div>
</template>

<script lang="ts" setup>
  import { computed, reactive, watch } from 'vue'
  import { useI18n } from 'vue-i18n'
  import { uploadFile } from '@/api/upload'
  import { buildCompanionPayload, companionIntDisplay, companionTypeIdText } from './companionPayload'
  import { companionBlocks, type CompanionField } from './companionTabs'
  import CompanionFieldControl from './CompanionFieldControl.vue'

  const { t } = useI18n()

  const props = defineProps<{
    fields: CompanionField[]
    values: Record<string, unknown>
    canUpdate: boolean
  }>()

  const text = reactive<Record<string, string>>({})
  const typeText = reactive<Record<string, string>>({})
  const lists = reactive<Record<string, string[]>>({})
  const rows = reactive<Record<string, { image: string; link: string }[]>>({})
  const flags = reactive<Record<string, boolean>>({})

  function fieldExtra(field: CompanionField): string | undefined {
    const help = typeof field.help === 'string' ? field.help.trim() : ''
    return help || undefined
  }

  function splitVodIds(raw: string): string[] {
    if (!raw || !raw.trim()) return []
    return raw
      .split(/[,，\s]+/)
      .map((s) => s.trim())
      .filter((s) => /^\d+$/.test(s) && Number(s) > 0)
  }

  function syncFromValues() {
    for (const field of props.fields) {
      const raw = props.values[field.key]
      if (field.type === 'type_id') {
        typeText[field.key] = companionTypeIdText(raw, field.multiple === true)
      } else if (field.type === 'media_rows') {
        rows[field.key] = Array.isArray(raw)
          ? raw.map((row) => ({
              image: String((row as { image?: string }).image ?? ''),
              link: String((row as { link?: string }).link ?? ''),
              text: String((row as { text?: string }).text ?? ''),
              note: String((row as { note?: string }).note ?? ''),
            }))
          : []
      } else if (field.type === 'string_list') {
        lists[field.key] = Array.isArray(raw) ? raw.map((item) => String(item)) : []
      } else if (field.type === 'bool') {
        flags[field.key] = raw === true || raw === 1 || raw === '1'
      } else if (field.type === 'int') {
        text[field.key] = companionIntDisplay(raw)
      } else text[field.key] = raw == null ? '' : String(raw)
    }
  }

  watch(() => props.values, syncFromValues, { immediate: true })

  const blocks = computed(() => companionBlocks(props.fields))

  async function onUpload(
    key: string,
    index: number,
    opt: { file: string | boolean | Blob | File; onSuccess?: (body: unknown) => void; onError?: (err: Error) => void },
  ) {
    try {
      if (!(opt.file instanceof Blob))
        throw new TypeError('upload source must be a file')
      const file = opt.file instanceof File ? opt.file : new File([opt.file], 'image')
      const annex = await uploadFile(file, { type: 'image' })
      const list = [...(rows[key] ?? [])]
      const prev = list[index] ?? { image: '', link: '', text: '', note: '' }
      list[index] = {
        image: annex.url || annex.file || '',
        link: prev.link ?? '',
        text: prev.text ?? '',
        note: prev.note ?? '',
      }
      rows[key] = list
      opt.onSuccess?.({})
    } catch (err) {
      opt.onError?.(err instanceof Error ? err : new Error('upload failed'))
    }
  }

  function addRow(key: string) {
    rows[key] = [...(rows[key] ?? []), { image: '', link: '', text: '', note: '' }]
  }

  function removeRow(key: string, index: number) {
    rows[key] = rows[key].filter((_, i) => i !== index)
  }

  function move(key: string, index: number, delta: number) {
    const next = [...rows[key]]
    const target = index + delta
    if (target < 0 || target >= next.length) return
    const [item] = next.splice(index, 1)
    next.splice(target, 0, item)
    rows[key] = next
  }

  function payload(): Record<string, unknown> {
    return buildCompanionPayload(props.fields, { text, typeText, lists, rows, flags })
  }

  defineExpose({ payload })
</script>

<style lang="less" scoped>
  @import '@/styles/system-config-form.less';

  .mac-companion-pair {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 12px;
  }

  .mac-companion-fieldset {
    margin-bottom: 20px;
  }

  .mac-companion-fieldset__section {
    margin: 0 0 16px;

    &:last-child {
      margin-bottom: 0;
    }
  }
</style>
