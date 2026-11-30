<template>
  <div class="mac-pb-props" data-testid="pb-property-panel">
    <div class="mac-pb-props__head td-pb-right-head">{{ $t('views.theme_design.pageBuilder.propertyPanel.k24d678') }}</div>
    <div v-if="!block" class="td-pb-traits-empty">
      <p>{{ $t('views.theme_design.pageBuilder.propertyPanel.ka8a725') }}</p>
      <span>{{ $t('views.theme_design.pageBuilder.propertyPanel.ked9e18') }}</span>
    </div>
    <a-form v-else id="pb-traits-panel" layout="vertical" class="mac-pb-props__form pb-traits-wrap">
      <a-form-item :label="$t('views.theme_design.pageBuilder.propertyPanel.k0c7c00')">
        <a-input :value="block.label" @update:value="(v: string) => patch('label', v)" />
      </a-form-item>
      <a-form-item :label="$t('views.common.enable')">
        <a-switch :checked="block.enabled" @update:checked="(v: boolean) => patch('enabled', v)" />
      </a-form-item>
      <template v-for="field in schemaFields" :key="field.key">
        <a-form-item v-if="field.visible" :label="field.label">
          <a-input-number
            v-if="field.type === 'number'"
            class="mac-pb-props__control"
            :value="nullableValue(numberFieldValue(field))"
            :min="field.min"
            :max="field.max"
            :step="field.step ?? 1"
            :placeholder="field.placeholder || undefined"
            @update:value="(v) => patchNumberProp(field, toNumberOrNull(v))"
          />
          <a-select
            v-else-if="field.type === 'select'"
            class="mac-pb-props__control"
            popup-class-name="pb-traits-select-dropdown"
            :value="String(getProp(field.key) ?? field.default ?? '')"
            :options="field.options || []"
            @update:value="(v: string) => patchProp(field.key, v)"
          />
          <a-switch
            v-else-if="field.type === 'switch'"
            :checked="Boolean(getProp(field.key) ?? field.default ?? false)"
            @update:checked="(v: boolean) => patchProp(field.key, v)"
          />
          <div v-else-if="field.type === 'ads_grid_items' || field.type === 'bottom_nav_items'" class="mac-pb-props__items">
            <div v-for="(row, idx) in itemsOf(field.key)" :key="idx" class="mac-pb-props__item-row">
              <a-input
                class="mac-pb-props__control"
                :value="String(row.label ?? '')"
                :placeholder="field.type === 'ads_grid_items' ? $t('views.theme_design.pageBuilder.propertyPanel.adTitle') : $t('views.theme_design.pageBuilder.propertyPanel.navTitle')"
                @update:value="(v: string) => patchItemField(field.key, idx, 'label', v)"
              />
              <a-input
                class="mac-pb-props__control"
                :value="String(row.href ?? '')"
                :placeholder="$t('views.theme_design.pageBuilder.propertyPanel.link')"
                @update:value="(v: string) => patchItemField(field.key, idx, 'href', v)"
              />
              <MacImageUpload
                v-if="field.type === 'ads_grid_items'"
                class="mac-pb-props__control mac-pb-props__image"
                :model-value="String(row.cover ?? '')"
                upload-type="image"
                :placeholder="$t('views.theme_design.pageBuilder.propertyPanel.cover')"
                @update:model-value="(v: string) => patchItemField(field.key, idx, 'cover', v)"
              />
              <a-input
                v-if="field.type === 'bottom_nav_items'"
                class="mac-pb-props__control"
                :value="String(row.icon ?? '')"
                :placeholder="$t('views.theme_design.pageBuilder.propertyPanel.icon')"
                @update:value="(v: string) => patchItemField(field.key, idx, 'icon', v)"
              />
              <a-button size="small" danger @click="removeItem(field.key, idx)">{{ $t('views.theme_design.pageBuilder.propertyPanel.remove') }}</a-button>
            </div>
            <a-button size="small" type="dashed" block @click="addItem(field.key, field.type)">{{ $t('views.theme_design.pageBuilder.propertyPanel.addItem') }}</a-button>
          </div>
          <MacImageUpload
            v-else-if="field.type === 'image'"
            class="mac-pb-props__control mac-pb-props__image"
            :model-value="String(getProp(field.key) ?? field.default ?? '')"
            upload-type="image"
            :placeholder="field.placeholder || field.label || $t('views.theme_design.pageBuilder.propertyPanel.imageUrl')"
            @update:model-value="(v: string) => patchProp(field.key, v)"
          />
          <a-input
            v-else
            class="mac-pb-props__control"
            :value="String(getProp(field.key) ?? field.default ?? '')"
            @update:value="(v: string) => patchProp(field.key, v)"
          />
        </a-form-item>
      </template>
    </a-form>
  </div>
</template>

<script lang="ts" setup>
  import { computed } from 'vue'
  import type { PbBlock, PbKitItem } from './types'
  import { useI18n } from '@/hooks/useI18n'
  import { pbTraitLabel } from './pbTraitLabel'
  import { authPanelOptionFilter, isPbPropVisible } from './pbPropVisibility'
  import MacImageUpload from '@/components/mac/MacImageUpload.vue'
  import { nullableValue, toNumberOrNull } from '@/utils/antdValue'

  defineOptions({ name: 'PbPropertyPanel' })

  const { t } = useI18n()

  const props = defineProps<{
    block: PbBlock | null
    kitItem: PbKitItem | null
    /** 当前搭建路由，用于 auth_page 等条件字段 */
    route?: string
  }>()

  const emit = defineEmits<{ patch: [patch: Partial<PbBlock>] }>()

  type SchemaField = {
    key: string
    label: string
    type: string
    default?: unknown
    options?: { label: string; value: string }[]
    min?: number
    max?: number
    step?: number
    placeholder?: string
    visible: boolean
  }

  const schemaFields = computed<SchemaField[]>(() => {
    const schema = props.kitItem?.props_schema || {}
    const componentId = props.kitItem?.id || props.block?.component
    const allProps = { ...(props.block?.props || {}) }
    return Object.entries(schema).map(([key, meta]) => {
      const label = pbTraitLabel(t, meta.label_key, meta.label || key)
      const rawType = meta.type
      const uiType =
        rawType === 'switch' ||
        rawType === 'number' ||
        rawType === 'select' ||
        rawType === 'image' ||
        rawType === 'ads_grid_items' ||
        rawType === 'bottom_nav_items'
          ? rawType
          : 'text'
      let options: SchemaField['options']
      if (uiType === 'select' && meta.options?.length) {
        options = meta.options.map((opt) => ({
          value: String(opt.value),
          label: pbTraitLabel(t, opt.label_key, opt.label || opt.value),
        }))
      }
      if (componentId === 'auth_page' && key === 'panel' && options) {
        options = options.filter((o) => authPanelOptionFilter(props.route || '', o.value))
      }

      return {
        key,
        label,
        type: uiType,
        default: meta.default,
        options,
        min: meta.min,
        max: meta.max,
        step: meta.step,
        placeholder: typeof meta.placeholder === 'string' ? meta.placeholder : undefined,
        visible: isPbPropVisible(componentId, key, allProps, props.route || ''),
      }
    })
  })

  function getProp(key: string) {
    return props.block?.props?.[key]
  }

  /** ratio_w/h：未设置或 0 显示空（对齐 v10，不展示 0/0）；其它 number 用 schema default */
  function numberFieldValue(field: SchemaField): number | null {
    const raw = getProp(field.key)
    if (raw === null || raw === undefined || raw === '') {
      if (field.key === 'ratio_w' || field.key === 'ratio_h') return null
      if (field.default === null || field.default === undefined || field.default === '') return null
      return Number(field.default)
    }
    const n = Number(raw)
    if ((field.key === 'ratio_w' || field.key === 'ratio_h') && (!Number.isFinite(n) || n <= 0)) {
      return null
    }
    return Number.isFinite(n) ? n : null
  }

  function patchNumberProp(field: SchemaField, v: number | null) {
    if (field.key === 'ratio_w' || field.key === 'ratio_h') {
      if (v === null || v === undefined || Number(v) <= 0) {
        const next = { ...(props.block?.props || {}) }
        delete next[field.key]
        emit('patch', { props: next })
        return
      }
      patchProp(field.key, Number(v))
      return
    }
    patchProp(field.key, v ?? field.default ?? 0)
  }

  function itemsOf(key: string): Record<string, unknown>[] {
    const raw = getProp(key)
    return Array.isArray(raw) ? (raw as Record<string, unknown>[]) : []
  }

  function patch(key: keyof PbBlock, value: unknown) {
    emit('patch', { [key]: value } as Partial<PbBlock>)
  }

  function patchProp(key: string, value: unknown) {
    emit('patch', { props: { ...(props.block?.props || {}), [key]: value } })
  }

  function patchItemField(key: string, index: number, field: string, value: string) {
    const next = itemsOf(key).map((row, i) => (i === index ? { ...row, [field]: value } : row))
    patchProp(key, next)
  }

  function removeItem(key: string, index: number) {
    const next = itemsOf(key).filter((_, i) => i !== index)
    patchProp(key, next)
  }

  function addItem(key: string, editor: string) {
    const next = [...itemsOf(key)]
    if (editor === 'ads_grid_items') {
      next.push({ id: `ad_${Date.now()}`, label: t('views.theme_design.pageBuilder.propertyPanel.newAd'), href: '', cover: '' })
    } else {
      next.push({ id: `nav_${Date.now()}`, label: t('views.theme_design.pageBuilder.propertyPanel.newNav'), href: '', icon: 'home' })
    }
    patchProp(key, next)
  }
</script>

<style lang="less" scoped>
  .mac-pb-props {
    display: flex;
    flex-direction: column;
    height: 100%;
    min-height: 0;
  }

  .td-pb-traits-empty {
    padding: 24px 16px;
    text-align: center;
    font-size: 13px;
    color: #9aa3af;
  }

  .td-pb-traits-empty p {
    margin: 0 0 6px;
    color: #9aa3af;
  }

  .td-pb-traits-empty span {
    font-size: 12px;
  }

  .mac-pb-props__form {
    padding: 12px 12px 24px;
    overflow: auto;
    flex: 1;
  }

  .mac-pb-props__control {
    width: 100%;
  }

  .mac-pb-props__items {
    display: flex;
    flex-direction: column;
    gap: 8px;
  }

  .mac-pb-props__item-row {
    display: flex;
    flex-direction: column;
    gap: 4px;
    padding: 8px;
    border: 1px solid #3a4049;
    border-radius: 6px;
    background: #151920;
  }

  .mac-pb-props__form :deep(.ant-form-item-label > label) {
    color: #e5e7eb !important;
    font-size: 12px;
    font-weight: 500;
  }

  .mac-pb-props__form :deep(.ant-input),
  .mac-pb-props__form :deep(.ant-input-number),
  .mac-pb-props__form :deep(.ant-input-number-input) {
    background: #1a1f27 !important;
    border-color: #3a4049 !important;
    color: #f9fafb !important;
  }

  .mac-pb-props__form :deep(.ant-select-selector) {
    background: #1a1f27 !important;
    border-color: #3a4049 !important;
    color: #f9fafb !important;
  }

  .mac-pb-props__form :deep(.ant-select-selection-item),
  .mac-pb-props__form :deep(.ant-select-selection-placeholder) {
    color: #f9fafb !important;
  }

  .mac-pb-props__form :deep(.ant-select-arrow) {
    color: #9aa3af;
  }

  .mac-pb-props__form :deep(.ant-input-number-handler-wrap) {
    background: #22262e;
    border-color: #3a4049;
  }

  .mac-pb-props__form :deep(.ant-switch) {
    background: #4b5563;
  }

  .mac-pb-props__form :deep(.ant-switch-checked) {
    background: #16a34a;
  }

  /* 暗色属性面板内 MacImageUpload：按钮/预览框/占位对比度 */
  .mac-pb-props__image,
  .mac-pb-props__item-row .mac-image-upload {
    width: 100%;
  }

  .mac-pb-props :deep(.mac-image-upload__row) {
    gap: 8px;
  }

  .mac-pb-props :deep(.mac-image-upload__thumb) {
    border-color: #3a4049 !important;
    background: #1a1f27 !important;
    color: #9aa3af;
  }

  .mac-pb-props :deep(.mac-image-upload__thumb.is-empty) {
    color: #6b7280 !important;
  }

  .mac-pb-props :deep(.mac-image-upload__thumb-icon) {
    color: #9aa3af;
  }

  .mac-pb-props :deep(.mac-image-upload__path.ant-input),
  .mac-pb-props :deep(.mac-image-upload__path.ant-input-affix-wrapper),
  .mac-pb-props :deep(.mac-image-upload__path.ant-input-affix-wrapper-focused),
  .mac-pb-props :deep(.mac-image-upload .ant-input),
  .mac-pb-props :deep(.mac-image-upload .ant-input-affix-wrapper),
  .mac-pb-props :deep(.mac-image-upload .ant-input-affix-wrapper > input.ant-input),
  .mac-pb-props :deep(.mac-image-upload input.ant-input) {
    background: #1a1f27 !important;
    background-color: #1a1f27 !important;
    border-color: #3a4049 !important;
    color: #f3f4f6 !important;
    box-shadow: none !important;
    --ant-color-bg-container: #1a1f27;
    --ant-input-active-bg: #1a1f27;
    --ant-input-hover-bg: #1a1f27;
  }

  .mac-pb-props :deep(.mac-image-upload__path.ant-input-affix-wrapper:hover),
  .mac-pb-props :deep(.mac-image-upload__path.ant-input-affix-wrapper-focused),
  .mac-pb-props :deep(.mac-image-upload .ant-input-affix-wrapper:hover),
  .mac-pb-props :deep(.mac-image-upload .ant-input-affix-wrapper-focused),
  .mac-pb-props :deep(.mac-image-upload .ant-input:hover),
  .mac-pb-props :deep(.mac-image-upload .ant-input:focus) {
    background: #1a1f27 !important;
    background-color: #1a1f27 !important;
    border-color: #40cc92 !important;
  }

  .mac-pb-props :deep(.mac-image-upload .ant-input::placeholder),
  .mac-pb-props :deep(.mac-image-upload input::placeholder) {
    color: #6b7280 !important;
  }

  .mac-pb-props :deep(.mac-image-upload__path .ant-input-clear-icon) {
    color: #9aa3af;
  }

  .mac-pb-props :deep(.mac-image-upload__btn.ant-btn),
  .mac-pb-props :deep(.mac-image-upload__btn) {
    color: #e5e7eb !important;
    background: #22262e !important;
    border-color: #4b5563 !important;
    box-shadow: none !important;
  }

  .mac-pb-props :deep(.mac-image-upload__btn.ant-btn:hover:not(:disabled)),
  .mac-pb-props :deep(.mac-image-upload__btn:hover:not(:disabled)) {
    color: #fff !important;
    background: #2a313c !important;
    border-color: #40cc92 !important;
  }

  .mac-pb-props :deep(.mac-image-upload__btn.ant-btn:disabled) {
    color: #6b7280 !important;
    background: #1a1f27 !important;
    border-color: #3a4049 !important;
    opacity: 0.7;
  }

  .mac-pb-props :deep(.mac-image-upload__card) {
    background: #1a1f27 !important;
    border-color: #4b5563 !important;
  }

  .mac-pb-props :deep(.mac-image-upload__card:hover:not(.is-loading)) {
    border-color: #40cc92 !important;
    background: rgba(64, 204, 146, 0.08) !important;
  }

  .mac-pb-props :deep(.mac-image-upload__card-empty),
  .mac-pb-props :deep(.mac-image-upload__card-hint),
  .mac-pb-props :deep(.mac-image-upload__card-icon),
  .mac-pb-props :deep(.mac-image-upload__card-plus) {
    color: #9aa3af !important;
  }

  .mac-pb-props :deep(.mac-image-upload__card-actions .ant-btn) {
    color: #e5e7eb !important;
    background: #22262e !important;
    border-color: #4b5563 !important;
  }
</style>
