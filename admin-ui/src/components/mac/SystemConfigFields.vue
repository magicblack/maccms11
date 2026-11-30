<template>
  <div class="mac-sys-form__surface">
    <header v-if="sectionTitle" class="mac-sys-form__surface-head">
      <h3 class="mac-sys-form__surface-title">{{ sectionTitle }}</h3>
      <p v-if="sectionIntro" class="mac-sys-form__intro">{{ sectionIntro }}</p>
    </header>

    <a-form
      layout="vertical"
      class="mac-sys-form mac-sys-form--settings"
      :class="{ 'mac-sys-form--layui-fieldsets': isLayuiField }"
      :colon="false"
      label-align="left"
    >
      <template v-for="(group, gi) in fieldGroups" :key="group.id">
        <fieldset v-if="isLayuiField" class="mac-layui-field">
          <legend v-if="resolveGroupLabel(group)" class="mac-layui-field__legend">
            {{ t(resolveGroupLabel(group)) }}
          </legend>
          <div class="mac-layui-field__box">
            <SystemConfigFieldGrid
              :fields="group.fields"
              :config="config"
              :meta="meta"
              :disabled="disabled"
              @update="(k, v) => emit('update', k, v)"
              @reload="emit('reload')"
            />
          </div>
        </fieldset>

        <section
          v-else
          class="mac-sys-form__group"
          :class="{ 'mac-sys-form__group--lead': gi === 0 && !sectionTitle }"
          :aria-labelledby="group.label ? `mac-sys-form-group-${group.id}` : undefined"
        >
          <header v-if="group.label" class="mac-sys-form__group-head">
            <h3 :id="`mac-sys-form-group-${group.id}`" class="mac-sys-form__group-title">{{ t(group.label) }}</h3>
          </header>

          <SystemConfigFieldGrid
            :fields="group.fields"
            :config="config"
            :meta="meta"
            :disabled="disabled"
            @update="(k, v) => emit('update', k, v)"
            @reload="emit('reload')"
          />
        </section>
      </template>
    </a-form>
  </div>
</template>

<script lang="ts" setup>
  import SystemConfigFieldGrid from '@/components/mac/SystemConfigFieldGrid.vue'
  import type { ConfigField, ConfigSectionDef } from '@/composables/useConfigFieldHelpers'
  import { computed } from 'vue'
  import { useI18n } from '@/hooks/useI18n'

  defineOptions({ name: 'SystemConfigFields' })

  type FieldGroup = { id: string; label: string; fields: ConfigField[] }

  const props = defineProps<{
    fields: ConfigField[]
    config: Record<string, unknown>
    meta?: Record<string, unknown>
    sectionTitle?: string
    sectionIntro?: string
    sections?: ConfigSectionDef[]
    disabled?: boolean
    /** v10 tplconfig：每组包在 layui-elem-field 边框 + legend 内 */
    groupLayout?: 'default' | 'layui-field'
    /** groupLayout=layui-field 且未传 sections 时，单组 fieldset 的 legend 文案 key */
    defaultGroupLabel?: string
  }>()

  const isLayuiField = computed(() => props.groupLayout === 'layui-field')

  const resolvedFields = computed<ConfigField[]>(() =>
    props.disabled ? props.fields.map((f) => ({ ...f, disabled: true })) : props.fields,
  )

  const fieldGroups = computed((): FieldGroup[] => {
    const fields = resolvedFields.value
    if (!props.sections?.length) {
      return [{ id: '_all', label: props.defaultGroupLabel || '', fields }]
    }
    const groups = props.sections
      .map((section) => ({
        id: section.id,
        label: section.label,
        fields: section.keys
          .map((key) => fields.find((f) => f.key === key))
          .filter((f): f is ConfigField => Boolean(f)),
      }))
      .filter((g) => g.fields.length > 0)
    const used = new Set(groups.flatMap((g) => g.fields.map((f) => f.key)))
    const rest = fields.filter((f) => !used.has(f.key))
    if (rest.length) {
      groups.push({ id: '_rest', label: props.defaultGroupLabel || '', fields: rest })
    }
    return groups
  })

  const emit = defineEmits<{
    update: [key: string, value: unknown]
    reload: []
  }>()

  const { t } = useI18n()

  function resolveGroupLabel(group: FieldGroup): string {
    if (group.label) return group.label
    if (group.id === '_all' || group.id === '_rest') return props.defaultGroupLabel || ''
    return ''
  }
</script>

<style lang="less" scoped>
  @import '@/styles/system-config-form.less';
</style>
