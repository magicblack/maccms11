<template>
  <fieldset class="mac-layui-field mac-tpl-theme-nav__types">
    <legend class="mac-layui-field__legend">{{ t('views.tpl_config.theme.sections.navTypes') }}</legend>
    <div class="mac-layui-field__box">
      <div class="mac-tpl-theme-nav__type-field">
        <label class="mac-tpl-theme-nav__type-label">{{ t('views.tpl_config.theme.fields.navTypeIds') }}</label>
        <p class="mac-tpl-theme-nav__type-tip">{{ t('views.tpl_config.theme.tips.navTypeIds') }}</p>
        <MacTypePicker
          block
          multiple
          module-tabs
          multi-preset="nav"
          input-test-id="nav-id"
          :model-value="navTypeIds"
          @update:model-value="(v: string) => emit('update', 'nav.id', v)"
        />
      </div>
    </div>
  </fieldset>

  <fieldset class="mac-layui-field mac-tpl-theme-nav__custom">
    <legend class="mac-layui-field__legend">{{ t('views.tpl_config.theme.sections.navCustomLinks') }}</legend>
    <div class="mac-layui-field__box">
      <div v-for="(row, index) in navLinks" :key="index" class="mac-tpl-theme-nav__row">
        <a-input :value="row.name" :placeholder="t('views.common.name')" @update:value="(v: string) => patchNav(index, 'name', v)" />
        <a-input
          :value="row.link"
          :placeholder="t('views.tpl_config.theme.tabs.navTab.link')"
          @update:value="(v: string) => patchNav(index, 'link', v)"
        />
        <a-button type="link" danger @click="removeNav(index)">{{ t('views.common.delete') }}</a-button>
      </div>
      <a-button size="small" @click="addNav">{{ t('views.tpl_config.theme.tabs.navTab.addLink') }}</a-button>
    </div>
  </fieldset>

  <fieldset class="mac-layui-field mac-tpl-theme-nav__allmenu">
    <legend class="mac-layui-field__legend">{{ t('views.tpl_config.theme.tabs.navTab.allmenuLegend') }}</legend>
    <div class="mac-layui-field__box">
      <ThemeAllmenuTable :rows="allmenuRows" @update:rows="(rows) => emit('update', 'allmenu', rows)" />
    </div>
  </fieldset>

  <!-- ：v10 移动端首页快捷入口（theme.homemenu，默认模板 index_theme_vars.html 读取） -->
  <fieldset class="mac-layui-field mac-tpl-theme-nav__homemenu">
    <legend class="mac-layui-field__legend">{{ t('views.tpl_config.theme.v10Keys.homemenuTitle') }}</legend>
    <div class="mac-layui-field__box">
      <ThemeHomemenuTable :rows="homemenuRows" @update:rows="(rows) => emit('update', 'homemenu', rows)" />
    </div>
  </fieldset>

  <fieldset class="mac-layui-field mac-tpl-theme-nav__bnav">
    <legend class="mac-layui-field__legend">{{ t('views.tpl_config.theme.tabs.navTab.bnavLegend') }}</legend>
    <div class="mac-layui-field__box">
      <ThemeBnavTable :rows="bnavRows" @update:rows="(rows) => emit('update', 'bnav', rows)" />
    </div>
  </fieldset>
</template>

<script lang="ts" setup>
  import { computed } from 'vue'
  import { get } from 'lodash-es'
  import MacTypePicker from '@/components/mac/MacTypePicker.vue'
  import ThemeAllmenuTable from '../ThemeAllmenuTable.vue'
  import ThemeBnavTable from '../ThemeBnavTable.vue'
  import ThemeHomemenuTable from '../ThemeHomemenuTable.vue'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'TplThemeNavTab' })

  const props = defineProps<{ config: Record<string, unknown> }>()
  const emit = defineEmits<{ update: [key: string, value: unknown] }>()

  const navTypeIds = computed(() => String(get(props.config, 'nav.id') ?? ''))

  const navLinks = computed(() => {
    const list = get(props.config, 'nav.customs')
    return Array.isArray(list) ? list : []
  })

  function patchNav(index: number, key: string, value: string) {
    const next = navLinks.value.map((row: Record<string, unknown>, i: number) =>
      i === index ? { ...row, [key]: value } : row,
    )
    emit('update', 'nav.customs', next)
  }

  function removeNav(index: number) {
    emit('update', 'nav.customs', navLinks.value.filter((_: unknown, i: number) => i !== index))
  }

  function addNav() {
    emit('update', 'nav.customs', [...navLinks.value, { enabled: '1', name: '', link: '/' }])
  }

  const allmenuRows = computed(() => {
    const list = get(props.config, 'allmenu')
    return Array.isArray(list) ? list : []
  })

  const homemenuRows = computed(() => {
    const list = get(props.config, 'homemenu')
    return Array.isArray(list) ? list : []
  })

  const bnavRows = computed(() => {
    const list = get(props.config, 'bnav')
    return Array.isArray(list) ? list : []
  })
</script>

<style lang="less" scoped>
  @import '@/styles/system-config-form.less';

  .mac-tpl-theme-nav__types {
    margin-bottom: 20px;
  }

  .mac-tpl-theme-nav__type-label {
    display: block;
    margin-bottom: 8px;
    font-size: 13px;
    font-weight: 500;
    color: var(--mac-admin-ink, #1a2233);
  }

  .mac-tpl-theme-nav__type-tip {
    margin: 0 0 14px;
    font-size: 12px;
    line-height: 1.6;
    color: var(--mac-admin-muted, #64748b);
  }

  .mac-tpl-theme-nav__custom {
    margin-top: 20px;
  }

  .mac-tpl-theme-nav__row {
    display: flex;
    gap: 8px;
    margin-bottom: 12px;
    align-items: center;
  }

  .mac-tpl-theme-nav__allmenu,
  .mac-tpl-theme-nav__homemenu,
  .mac-tpl-theme-nav__bnav {
    margin-top: 20px;
  }
</style>
