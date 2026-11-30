<template>
  <fieldset class="mac-layui-field mac-tpl-theme-home__categories">
    <legend class="mac-layui-field__legend">{{ t('views.tpl_config.theme.sections.homeCategories') }}</legend>
    <div class="mac-layui-field__box">
      <ThemeHomeModuleTable :rows="homModules" @update:rows="(rows) => emit('update', 'type.hom', rows)" />
      <div v-if="vodCountField" class="mac-tpl-theme-home__vod-count">
        <FieldItem :field="vodCountField" :config="config" @update="(k, v) => emit('update', k, v)" />
      </div>
    </div>
  </fieldset>

  <SystemConfigFields
    group-layout="layui-field"
    :sections="sections"
    :fields="fields"
    :config="config"
    @update="(k, v) => emit('update', k, v)"
  />

  <fieldset class="mac-layui-field mac-tpl-theme-home__nested">
    <legend class="mac-layui-field__legend">{{ t('views.tpl_config.theme.tabs.homeTab.hotvodTabsLegend') }}</legend>
    <div class="mac-layui-field__box">
      <ThemeHotvodTabsTable :rows="hotvodTabs" @update:rows="(rows) => emit('update', 'hotvod.tabs', rows)" />
    </div>
  </fieldset>

  <fieldset class="mac-layui-field mac-tpl-theme-home__nested">
    <legend class="mac-layui-field__legend">{{ t('views.tpl_config.theme.tabs.homeTab.topicCellsLegend') }}</legend>
    <div class="mac-layui-field__box">
      <ThemeTopicCellsTable :rows="topicCells" @update:rows="(rows) => emit('update', 'topic.cells', rows)" />
    </div>
  </fieldset>
</template>

<script lang="ts" setup>
  import { computed } from 'vue'
  import { get } from 'lodash-es'
  import SystemConfigFields from '@/components/mac/SystemConfigFields.vue'
  import FieldItem from '@/components/mac/SystemConfigFieldItem.vue'
  import ThemeHomeModuleTable from '../ThemeHomeModuleTable.vue'
  import ThemeHotvodTabsTable from '../ThemeHotvodTabsTable.vue'
  import ThemeTopicCellsTable from '../ThemeTopicCellsTable.vue'
  import { tplThemeFields, tplThemeSections } from '../tplThemeFields'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'TplThemeHomeTab' })

  const props = defineProps<{ config: Record<string, unknown> }>()
  const emit = defineEmits<{ update: [key: string, value: unknown] }>()

  const fields = computed(() => tplThemeFields('home').filter((f) => f.key !== 'vod.hnum'))
  const sections = computed(() => tplThemeSections('home'))
  const vodCountField = computed(() => tplThemeFields('home').find((f) => f.key === 'vod.hnum'))

  const homModules = computed(() => {
    const list = get(props.config, 'type.hom')
    return Array.isArray(list) ? list : []
  })

  const hotvodTabs = computed(() => {
    const list = get(props.config, 'hotvod.tabs')
    return Array.isArray(list) ? list : []
  })

  const topicCells = computed(() => {
    const list = get(props.config, 'topic.cells')
    return Array.isArray(list) ? list : []
  })
</script>

<style lang="less" scoped>
  @import '@/styles/system-config-form.less';

  .mac-tpl-theme-home__categories {
    margin-bottom: 20px;
  }

  .mac-tpl-theme-home__vod-count {
    margin-top: 24px;
    padding-top: 24px;
    border-top: 1px solid #e6e6e6;
  }

  .mac-tpl-theme-home__nested {
    margin-top: 20px;
  }
</style>
