<template>
  <a-form-item
    v-if="block.kind === 'type_id'"
    :label="block.field.label"
    :extra="fieldExtra(block.field)"
  >
    <div :data-testid="`companion-field-${block.field.key}`">
      <MacTypePicker
        block
        :multiple="block.field.multiple === true"
        :mid="block.field.mid ?? 1"
        :disabled="!canUpdate"
        :model-value="typeText[block.field.key] ?? ''"
        @update:model-value="(value: string) => emit('set-type-text', block.field.key, value)"
      />
    </div>
  </a-form-item>
  <a-form-item
    v-else-if="block.kind === 'media_rows'"
    :label="block.field.label"
    :extra="fieldExtra(block.field)"
  >
    <div :data-testid="`companion-field-${block.field.key}`">
      <div
        v-for="(row, index) in rows[block.field.key]"
        :key="index"
        class="mac-companion-ad"
        :class="{ 'mac-companion-ad--case': isAiCases(block.field.key) }"
      >
        <template v-if="isAiCases(block.field.key)">
          <a-input v-model:value="row.image" :disabled="!canUpdate" placeholder="图片" />
          <a-upload
            :show-upload-list="false"
            :disabled="!canUpdate"
            accept="image/*"
            :custom-request="(opt) => emit('upload', block.field.key, index, opt)"
          >
            <a-button :disabled="!canUpdate">上传</a-button>
          </a-upload>
          <a-input v-model:value="row.text" :disabled="!canUpdate" placeholder="标题" />
          <a-textarea v-model:value="row.note" :disabled="!canUpdate" :rows="3" placeholder="提示词" />
        </template>
        <template v-else>
          <a-input v-model:value="row.image" :disabled="!canUpdate" placeholder="image" />
          <a-upload
            :show-upload-list="false"
            :disabled="!canUpdate"
            accept="image/*"
            :custom-request="(opt) => emit('upload', block.field.key, index, opt)"
          >
            <a-button :disabled="!canUpdate">upload</a-button>
          </a-upload>
          <a-input v-model:value="row.link" :disabled="!canUpdate" placeholder="link" />
        </template>
        <a-button :disabled="!canUpdate || index === 0" @click="emit('move', block.field.key, index, -1)">↑</a-button>
        <a-button :disabled="!canUpdate" @click="emit('remove-row', block.field.key, index)">×</a-button>
      </div>
      <a-button :disabled="!canUpdate" @click="emit('add-row', block.field.key)">+</a-button>
    </div>
  </a-form-item>
  <a-form-item
    v-else-if="block.kind === 'cal_pins'"
    :label="block.field.label"
    :extra="fieldExtra(block.field)"
  >
    <div :data-testid="`companion-field-${block.field.key}`">
      <CalPinsEditor
        :model-value="lists[block.field.key] ?? []"
        :disabled="!canUpdate"
        @update:model-value="(v: string[]) => emit('set-list', block.field.key, v)"
      />
    </div>
  </a-form-item>
  <a-form-item
    v-else-if="block.kind === 'cal_channels'"
    :label="block.field.label"
    :extra="fieldExtra(block.field)"
  >
    <div :data-testid="`companion-field-${block.field.key}`">
      <CalChannelsEditor
        :model-value="lists[block.field.key] ?? []"
        :disabled="!canUpdate"
        @update:model-value="(v: string[]) => emit('set-list', block.field.key, v)"
      />
    </div>
  </a-form-item>
  <a-form-item
    v-else-if="block.kind === 'cal_exclude_vods'"
    :label="block.field.label"
    :extra="fieldExtra(block.field)"
  >
    <div :data-testid="`companion-field-${block.field.key}`">
      <MacVodPicker
        block
        multiple
        :disabled="!canUpdate"
        :model-value="(lists[block.field.key] ?? []).join(',')"
        input-test-id="companion-cal-exclude-vods"
        @update:model-value="(v) => emit('split-vods', block.field.key, v)"
      />
    </div>
  </a-form-item>
  <a-form-item
    v-else-if="block.kind === 'bool'"
    :label="block.field.label"
    :extra="fieldExtra(block.field)"
  >
    <a-switch
      :checked="flags[block.field.key] === true"
      :disabled="!canUpdate"
      :data-testid="`companion-field-${block.field.key}`"
      @update:checked="(v: boolean) => emit('set-flag', block.field.key, v)"
    />
  </a-form-item>
  <a-form-item
    v-else-if="block.kind === 'int'"
    :label="block.field.label"
    :extra="fieldExtra(block.field)"
  >
    <a-input-number
      class="mac-companion-int"
      :value="nullableValue(text[block.field.key] === '' ? null : Number(text[block.field.key]))"
      :min="block.field.min ?? undefined"
      :max="block.field.max ?? undefined"
      :precision="0"
      :disabled="!canUpdate"
      :data-testid="`companion-field-${block.field.key}`"
      @update:value="(v) => emit('set-text', block.field.key, formatIntegerInput(v))"
    />
  </a-form-item>
  <a-form-item
    v-else-if="block.kind === 'text' && block.field.type === 'enum'"
    :label="block.field.label"
    :extra="fieldExtra(block.field)"
  >
    <a-select
      :value="text[block.field.key]"
      :options="enumOptions(block.field)"
      :disabled="!canUpdate"
      :data-testid="`companion-field-${block.field.key}`"
      @update:value="(v: string) => emit('set-text', block.field.key, v)"
    />
  </a-form-item>
  <a-form-item
    v-else-if="block.kind === 'text' && block.field.type === 'string_list'"
    :label="block.field.label"
    :extra="fieldExtra(block.field)"
  >
    <a-select
      :value="lists[block.field.key]"
      mode="tags"
      :open="false"
      :disabled="!canUpdate"
      :data-testid="`companion-field-${block.field.key}`"
      @update:value="(v: string[]) => emit('set-list', block.field.key, v)"
    />
  </a-form-item>
  <a-form-item
    v-else-if="block.kind === 'text'"
    :label="block.field.label"
    :extra="fieldExtra(block.field)"
  >
    <a-input
      :value="text[block.field.key]"
      @update:value="(v: string) => emit('set-text', block.field.key, v)"
      :disabled="!canUpdate"
      :data-testid="`companion-field-${block.field.key}`"
    />
  </a-form-item>
</template>

<script lang="ts" setup>
  import MacTypePicker from '@/components/mac/MacTypePicker.vue'
  import MacVodPicker from '@/components/mac/MacVodPicker.vue'
  import CalPinsEditor from '@/components/mac/CalPinsEditor.vue'
  import CalChannelsEditor from '@/components/mac/CalChannelsEditor.vue'
  import type { CompanionField, CompanionInnerBlock } from './companionTabs'
  import { nullableValue, toNumberOrNull } from '@/utils/antdValue'

  type CompanionControlBlock = Exclude<CompanionInnerBlock, { kind: 'pair' }>
  type UploadRequest = {
    file: string | boolean | Blob | File
    onSuccess?: (body: unknown) => void
    onError?: (err: Error) => void
  }

  defineProps<{
    block: CompanionControlBlock
    canUpdate: boolean
    text: Record<string, string>
    typeText: Record<string, string>
    lists: Record<string, string[]>
    rows: Record<string, { image: string; link: string; text?: string; note?: string }[]>
    flags: Record<string, boolean>
  }>()

  const emit = defineEmits<{
    upload: [
      key: string,
      index: number,
      opt: UploadRequest,
    ]
    'add-row': [key: string]
    'remove-row': [key: string, index: number]
    move: [key: string, index: number, delta: number]
    'split-vods': [key: string, value: string]
    // 子组件不直接改父级 reactive（vue/no-mutating-props），写入一律回传给 CompanionFields
    'set-text': [key: string, value: string]
    'set-type-text': [key: string, value: string]
    'set-list': [key: string, value: string[]]
    'set-flag': [key: string, value: boolean]
  }>()

  function isAiCases(key: string): boolean {
    return key === 'ai_cases'
  }

  function fieldExtra(field: CompanionField): string | undefined {
    const help = typeof field.help === 'string' ? field.help.trim() : ''
    return help || undefined
  }

  /** enum 字段：schema 的 options 已在服务端按语言取好 label，这里只做兜底。 */
  function enumOptions(field: CompanionField): { value: string; label: string }[] {
    return (field.options ?? []).map((opt) => ({
      value: String(opt.value),
      label: String(opt.label || opt.value),
    }))
  }

  function formatIntegerInput(value: unknown): string {
    const num = toNumberOrNull(value)
    return num == null ? '' : String(num)
  }
</script>

<style scoped>
  .mac-companion-ad {
    display: flex;
    gap: 8px;
    margin-bottom: 8px;
  }

  .mac-companion-ad--case {
    flex-wrap: wrap;
    align-items: flex-start;
  }

  .mac-companion-ad--case :deep(.ant-input),
  .mac-companion-ad--case :deep(textarea.ant-input) {
    min-width: 160px;
    flex: 1 1 160px;
  }
</style>
