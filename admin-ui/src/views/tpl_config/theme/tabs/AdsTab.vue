<template>
  <!--
    广告页签顺序：①全站总开关 ②六个广告位（代码或图片；对联宽高在「全站对联广告」面板内）③三个「标题 + 图片」卡片位 ④结构化广告位表格。
    全站开关放第一位——它决定下面所有位是否生效，运营进来先看到它。
  -->
  <SystemConfigFields
    group-layout="layui-field"
    :sections="btnSections"
    :fields="btnFields"
    :config="config"
    @update="(k, v) => emit('update', k, v)"
  />

  <fieldset v-if="slotPanels.length" class="mac-layui-field">
    <legend class="mac-layui-field__legend">{{ t('views.tpl_config.theme.v10Ads.adCodeSlotsLegend') }}</legend>
    <div class="mac-layui-field__box">
      <AdsSlotPanel
        v-for="panel in slotPanels"
        :key="panel.slot"
        :slot="panel.slot"
        :title="panel.title"
        :config="adsConfig"
        :disabled="disabled"
        :sides="panel.sides"
        :side-labels="panel.sideLabels"
        @update="(k, v) => emit('update', k, v)"
      />
    </div>
  </fieldset>

  <SystemConfigFields
    group-layout="layui-field"
    :sections="sections"
    :fields="fields"
    :config="config"
    @update="(k, v) => emit('update', k, v)"
  />

  <fieldset class="mac-layui-field mac-tpl-theme-ads__slots">
    <legend class="mac-layui-field__legend">{{ t('views.tpl_config.theme.sections.adsSlots') }}</legend>
    <div class="mac-layui-field__box">
      <ThemeAdSlotsPanel :value="adSlots" @update="(v) => emit('update', 'ad_slots', v)" />
    </div>
  </fieldset>
</template>

<script lang="ts" setup>
  import { computed } from 'vue'
  import SystemConfigFields from '@/components/mac/SystemConfigFields.vue'
  import AdsSlotPanel from '../AdsSlotPanel.vue'
  import ThemeAdSlotsPanel from '../ThemeAdSlotsPanel.vue'
  import { tplThemeFields, tplThemeSections } from '../tplThemeFields'
  import type { ConfigSectionDef } from '@/composables/useConfigFieldHelpers'
  import { useI18n } from '@/hooks/useI18n'

  defineOptions({ name: 'TplThemeAdsTab' })

  const props = defineProps<{ config: Record<string, unknown>; disabled?: boolean }>()
  const emit = defineEmits<{ update: [key: string, value: unknown] }>()

  const { t } = useI18n()
  const adSlots = computed(() => (props.config.ad_slots ?? {}) as Record<string, unknown>)
  const adsConfig = computed(() => (props.config.ads ?? {}) as Record<string, unknown>)

  const fields = computed(() => tplThemeFields('ads').filter((f) => f.key !== 'ads.btn'))
  const sections = computed(() => tplThemeSections('ads').filter((s) => s.id !== 'adsBtn'))

  // 「全站广告开关」单独提到页签最前（模板里第一个 SystemConfigFields），其余字段走 fields/sections
  const btnKeys = ['ads.btn']
  const btnFields = computed(() => tplThemeFields('ads').filter((f) => btnKeys.includes(f.key)))
  // 分组标题用「广告总开关」，与字段标签「全站广告开关」区分，避免 legend 与 label 重复
  const btnSections = computed<ConfigSectionDef[]>(() =>
    tplThemeSections('ads')
      .filter((s) => s.id === 'adsBtn')
      .map((s) => ({ ...s, label: 'views.tpl_config.theme.v10Ads.adsBtnLegend' })),
  )

  const K = (key: string) => t(`views.tpl_config.theme.v10Ads.${key}`)
  /** 七个「代码 / 图片」位：位名与标签照 v10 表单顺序；左右各一张图的位（对联、首页搜索框两侧）用双栏面板 */
  type SlotPanel = {
    slot: string
    title: string
    sides?: 'left-right'
    sideLabels?: { left: string; right: string }
  }
  const slotPanels = computed<SlotPanel[]>(() => [
    { slot: 'all', title: K('adAll') },
    { slot: 'double', title: K('adDouble'), sides: 'left-right' },
    // ：首页搜索框两侧图，与全站浮层对联分开配置
    {
      slot: 'hero',
      title: K('adHero'),
      sides: 'left-right',
      sideLabels: { left: K('adHeroLeft'), right: K('adHeroRight') },
    },
    { slot: 'vod_w', title: K('adVodW') },
    { slot: 'vod_r', title: K('adVodR') },
    { slot: 'art_w', title: K('adArtW') },
    { slot: 'art_r', title: K('adArtR') },
  ])
</script>

<style lang="less" scoped>
  @import '@/styles/system-config-form.less';

  .mac-tpl-theme-ads__slots {
    margin-top: 20px;
  }
</style>
