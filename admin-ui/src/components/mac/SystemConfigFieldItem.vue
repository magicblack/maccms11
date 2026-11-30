<template>
  <a-form-item :label="labelText(field)">
    <a-select
      v-if="field.type === 'select' && field.multiple"
      :data-testid="fieldTestId"
      class="mac-sys-form__control"
      mode="multiple"
      :disabled="isDisabled"
      :allow-clear="field.allowClear === true"
      max-tag-count="responsive"
      :value="checkboxVal(get(config, field.key), resolvedOptions(field))"
      :options="resolvedOptions(field)"
      @update:value="(v: string[]) => emit('update', field.key, v ?? [])"
    />
    <a-select
      v-else-if="field.type === 'select'"
      :data-testid="fieldTestId"
      class="mac-sys-form__control"
      :disabled="isDisabled"
      :allow-clear="field.allowClear === true"
      :value="String(get(config, field.key) ?? '')"
      :options="resolvedOptions(field)"
      @update:value="(v: string) => emit('update', field.key, v ?? '')"
    />
    <a-auto-complete
      v-else-if="field.type === 'autocomplete'"
      :data-testid="fieldTestId"
      class="mac-sys-form__control"
      :disabled="isDisabled"
      :value="String(get(config, field.key) ?? '')"
      :options="resolvedOptions(field)"
      :placeholder="field.placeholder"
      @update:value="(v: string) => emit('update', field.key, v ?? '')"
    />
    <a-radio-group :data-testid="fieldTestId"
      v-else-if="field.type === 'radio'"
      :disabled="isDisabled"
      :value="String(get(config, field.key) ?? '0')"
      @update:value="(v: string) => emit('update', field.key, v)"
    >
      <a-radio v-for="opt in resolvedOptions(field)" :key="opt.value" :value="opt.value">{{ opt.label }}</a-radio>
    </a-radio-group>
    <a-switch
      v-else-if="field.type === 'switch'"
      :disabled="isDisabled"
      :checked="get(config, field.key) === '1' || get(config, field.key) === 1"
      @update:checked="(v: boolean) => emit('update', field.key, v ? '1' : '0')"
    />
    <a-checkbox-group
      v-else-if="field.type === 'checkbox-group'"
      :disabled="isDisabled"
      :data-testid="fieldTestId"
      :value="checkboxVal(get(config, field.key), resolvedOptions(field))"
      :options="resolvedOptions(field)"
      @update:value="(v: string[]) => emit('update', field.key, v)"
    />
    <div v-else-if="field.type === 'range'" class="mac-sys-form__range">
      <a-input :data-testid="fieldTestId"
        class="mac-sys-form__control mac-sys-form__control--short"
        :disabled="isDisabled"
        :value="String(get(config, field.rangeStart || `${field.key }_start`) ?? '')"
        @update:value="(v: string) => emit('update', field.rangeStart || `${field.key }_start`, v)"
      />
      <span class="mac-sys-form__range-sep">{{ $t('components.configFields.rangeTo') }}</span>
      <a-input :data-testid="fieldTestId"
        class="mac-sys-form__control mac-sys-form__control--short"
        :disabled="isDisabled"
        :value="String(get(config, field.rangeEnd || `${field.key }_end`) ?? '')"
        @update:value="(v: string) => emit('update', field.rangeEnd || `${field.key }_end`, v)"
      />
    </div>
    <a-input :data-testid="fieldTestId"
      v-else-if="field.type === 'upload' && isDisabled"
      class="mac-sys-form__control"
      disabled
      :value="String(get(config, field.key) ?? '')"
    />
    <MacImageUpload
      v-else-if="field.type === 'upload'"
      :data-testid="fieldTestId"
      :model-value="String(get(config, field.key) ?? '')"
      upload-type="image"
      :layout="field.uploadLayout || 'inline'"
      :card-preset="field.uploadCardPreset || 'logo'"
      :read-only-path="field.uploadReadOnlyPath === true"
      :path-hover-preview="field.uploadPathHoverPreview === true"
      :path-allow-clear="field.uploadPathAllowClear !== false"
      @update:model-value="(v: string) => emit('update', field.key, v)"
    />
    <a-textarea :data-testid="fieldTestId"
      v-else-if="field.type === 'textarea'"
      class="mac-sys-form__control"
      :disabled="isDisabled"
      :rows="field.rows || 3"
      :maxlength="textareaMax(field)"
      :value="String(get(config, field.key) ?? '')"
      @update:value="(v: string) => emit('update', field.key, v)"
    />
    <MacTypePicker
      v-else-if="field.type === 'type-ids'"
      block
      multiple
      :mid="field.typeMid ?? 1"
      :input-test-id="fieldTestId"
      :disabled="isDisabled"
      :model-value="typeIdsPickerValue"
      @update:model-value="(v: string) => emit('update', field.key, v)"
    />
    <a-input :data-testid="fieldTestId"
      v-else-if="field.secret"
      class="mac-sys-form__control"
      :disabled="isDisabled"
      type="password"
      autocomplete="new-password"
      :value="String(get(config, field.key) ?? '')"
      @update:value="(v: string) => emit('update', field.key, v)"
    />
    <a-input :data-testid="fieldTestId"
      v-else
      class="mac-sys-form__control"
      :disabled="isDisabled"
      :maxlength="textMax(field)"
      :placeholder="field.placeholder"
      :value="String(get(config, field.key) ?? '')"
      @update:value="(v: string) => emit('update', field.key, v)"
    />
    <div v-if="field.type === 'type-ids' && typeIdsSentinel" class="mac-sys-form__tip">
      {{ t('components.panels.macTypePicker.sentinelHint', { value: typeIdsSentinel }) }}
    </div>
    <div v-if="field.tip" class="mac-sys-form__tip">{{ tipText(field) }}</div>
  </a-form-item>
</template>

<script lang="ts" setup>
  import { computed } from 'vue'
  import { get } from 'lodash-es'
  import MacImageUpload from '@/components/mac/MacImageUpload.vue'
  import MacTypePicker from '@/components/mac/MacTypePicker.vue'
  import { checkboxVal, resolveFieldOptions, type ConfigField } from '@/composables/useConfigFieldHelpers'
  import { useI18n } from '@/hooks/useI18n'

  defineOptions({ name: 'SystemConfigFieldItem' })

  const props = defineProps<{
    field: ConfigField
    config: Record<string, unknown>
    meta?: Record<string, unknown>
  }>()

  const emit = defineEmits<{
    update: [key: string, value: unknown]
  }>()

  const { t } = useI18n()

  const isDisabled = computed(() => props.field.disabled === true)

  /**
   * 统一 testid：字段自己声明了就用它；没声明的按 key 派生
   * （`site.site_name` → `cfg-site-site-name`），保证任何配置页的控件都能被
   * 自动化定位，不用逐字段补。
   */
  const fieldTestId = computed(
    () => props.field.testid || `cfg-${String(props.field.key).replace(/[^A-Za-z0-9]+/g, '-').replace(/^-|-$/g, '')}`,
  )

  /** 字段定义里存的是 i18n key（components.configFields.*）；取词只发生在渲染边界，切语言即时生效 */
  function labelText(field: ConfigField) {
    return field.label ? t(field.label) : ''
  }

  /** type-ids 当前值若整串等于字段声明的保留字（如 rank 的 parent），按「未选」交给选择器，提示另行显示 */
  const typeIdsSentinel = computed(() => {
    const raw = String(get(props.config, props.field.key) ?? '').trim()
    return props.field.typeSentinels?.includes(raw) ? raw : ''
  })

  const typeIdsPickerValue = computed(() =>
    typeIdsSentinel.value ? '' : String(get(props.config, props.field.key) ?? ''),
  )

  function tipText(field: ConfigField) {
    return field.tip ? t(field.tip) : ''
  }

  function resolvedOptions(field: ConfigField) {
    return resolveFieldOptions(field, props.meta).map((opt) => {
      const raw = opt.label
      // 动态模板名（default、site-clean）不是 i18n key，勿走 t()
      const label = raw.includes('.') ? t(raw) : raw
      return { ...opt, label }
    })
  }

  function textMax(field: ConfigField) {
    if (field.key.includes('site_name')) return 60
    if (field.key.includes('site_url') || field.key.includes('site_wapurl')) return 120
    return undefined
  }

  function textareaMax(field: ConfigField) {
    if (field.key.includes('keywords')) return 200
    if (field.key.includes('description')) return 500
    return undefined
  }
</script>

<style lang="less" scoped>
  @import '@/styles/system-config-form.less';
</style>
