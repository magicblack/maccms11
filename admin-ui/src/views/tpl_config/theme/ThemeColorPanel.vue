<template>
  <div class="mac-sys-form__surface">
    <fieldset class="mac-layui-field mac-tpl-theme-color">
      <legend class="mac-layui-field__legend">{{ t('views.tpl_config.theme.sections.personality') }}</legend>
      <div class="mac-layui-field__box">
        <a-form
          class="mac-sys-form mac-tpl-theme-color__form"
          layout="horizontal"
          :colon="false"
          :label-col="{ flex: '0 0 148px' }"
          :wrapper-col="{ flex: '1 1 auto' }"
          label-align="left"
        >
          <a-form-item :label="t('views.tpl_config.theme.fields.colorSelect')">
            <div class="mac-tpl-theme-color__row">
              <a-select
                data-testid="cfg-color-select"
                class="mac-sys-form__control mac-tpl-theme-color__select"
                :value="selectValue"
                :options="paletteOptions"
                @update:value="(v: string) => emit('update', 'color.select', v)"
              />
              <a-radio-group
                data-testid="cfg-color-sbtn"
                class="mac-tpl-theme-color__toggle"
                :value="sbtnValue"
                @update:value="(v: string) => emit('update', 'color.sbtn', v)"
              >
                <a-radio v-for="opt in yesNoOptions" :key="opt.value" :value="opt.value">{{ opt.label }}</a-radio>
              </a-radio-group>
              <p class="mac-tpl-theme-color__aux">{{ t('views.tpl_config.theme.tips.colorRowSelectAux') }}</p>
            </div>
          </a-form-item>

          <a-form-item :label="t('views.tpl_config.theme.fields.colorMs')">
            <div class="mac-tpl-theme-color__row">
              <a-select
                data-testid="cfg-color-ms"
                class="mac-sys-form__control mac-tpl-theme-color__select"
                :value="msValue"
                :options="modeOptions"
                @update:value="(v: string) => emit('update', 'color.ms', v)"
              />
              <a-radio-group
                data-testid="cfg-color-mbtn"
                class="mac-tpl-theme-color__toggle"
                :value="mbtnValue"
                @update:value="(v: string) => emit('update', 'color.mbtn', v)"
              >
                <a-radio v-for="opt in yesNoOptions" :key="opt.value" :value="opt.value">{{ opt.label }}</a-radio>
              </a-radio-group>
              <p class="mac-tpl-theme-color__aux">{{ t('views.tpl_config.theme.tips.colorRowMsAux') }}</p>
            </div>
          </a-form-item>
        </a-form>
      </div>
    </fieldset>
  </div>
</template>

<script lang="ts" setup>
  import { computed } from 'vue'
  import { get } from 'lodash-es'
  import { useI18n } from '@/hooks/useI18n'

  defineOptions({ name: 'ThemeColorPanel' })

  const props = defineProps<{ config: Record<string, unknown> }>()
  const emit = defineEmits<{ update: [key: string, value: unknown] }>()

  const { t } = useI18n()

  const yesNoOptions = computed(() => [
    { label: t('views.tpl_config.theme.options.off'), value: '0' },
    { label: t('views.tpl_config.theme.options.on'), value: '1' },
  ])

  const paletteOptions = computed(() => [
    { label: t('views.tpl_config.theme.options.themeDefault'), value: '0' },
    { label: t('views.tpl_config.theme.options.themeGreen'), value: 'green' },
    { label: t('views.tpl_config.theme.options.themeBlue'), value: 'blue' },
    { label: t('views.tpl_config.theme.options.themePink'), value: 'pink' },
    { label: t('views.tpl_config.theme.options.themeRed'), value: 'red' },
    { label: t('views.tpl_config.theme.options.themeGold'), value: 'gold' },
  ])

  const modeOptions = computed(() => [
    { label: t('views.tpl_config.theme.options.themeLight'), value: 'white' },
    { label: t('views.tpl_config.theme.options.themeDark'), value: 'dark' },
  ])

  const selectValue = computed(() => String(get(props.config, 'color.select') ?? '0'))
  const sbtnValue = computed(() => String(get(props.config, 'color.sbtn') ?? '1'))
  const msValue = computed(() => String(get(props.config, 'color.ms') ?? 'white'))
  const mbtnValue = computed(() => String(get(props.config, 'color.mbtn') ?? '1'))
</script>

<style lang="less" scoped>
  @import '@/styles/system-config-form.less';

  .mac-tpl-theme-color__form {
    :deep(.ant-form-item) {
      margin-bottom: 28px;
    }

    :deep(.ant-form-item:last-child) {
      margin-bottom: 0;
    }

    :deep(.ant-form-item-label > label) {
      height: 32px;
      align-items: center;
    }
  }

  .mac-tpl-theme-color__row {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 12px 16px;
    min-width: 0;
  }

  .mac-tpl-theme-color__select {
    width: 200px;
    flex: 0 0 auto;
  }

  .mac-tpl-theme-color__toggle {
    flex: 0 0 auto;
    white-space: nowrap;
  }

  .mac-tpl-theme-color__aux {
    flex: 1 1 220px;
    margin: 0;
    min-width: 200px;
    color: var(--mac-admin-muted, #999);
    font-size: 12px;
    line-height: 1.5;
  }

  @media (max-width: 767px) {
    .mac-tpl-theme-color__aux {
      flex-basis: 100%;
    }
  }
</style>
