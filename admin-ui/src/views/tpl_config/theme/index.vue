<template>
  <MacPageShell
    :title="pageTitle"
    :loading="loading"
    :saving="saving"
    wide
    v-model:primary-tab="activeTab"
    :primary-tabs="primaryTabs"
    @save="save"
    @reset="load"
  >
    <CompanionFields
      v-if="activeCompanion"
      ref="companionRef"
      :fields="activeCompanion.fields"
      :values="valuesFor(activeCompanion.slug)"
      :can-update="activeCompanion.canUpdate"
      data-testid="tpl-config-theme-tabs"
    />
    <component
      v-else
      :is="tabComponents[activeTab as TplThemeTabKey]"
      :config="themeConfig"
      data-testid="tpl-config-theme-tabs"
      @update="setThemeVal"
    />
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, ref } from 'vue'
  import { set } from 'lodash-es'
  import { message } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import { tplThemeTabs, type TplThemeTabKey } from './tplThemeFields'
  import BasicTab from './tabs/BasicTab.vue'
  import HomeTab from './tabs/HomeTab.vue'
  import PageTab from './tabs/PageTab.vue'
  import NavTab from './tabs/NavTab.vue'
  import OtherTab from './tabs/OtherTab.vue'
  import SeoTab from './tabs/SeoTab.vue'
  import AdsTab from './tabs/AdsTab.vue'
  import CompanionFields from './CompanionFields.vue'
  import { companionSavePlan, companionTabs, type CompanionPlugin, type CompanionTab } from './companionTabs'
  import { fetchThemeCompanions, fetchThemeDisplayConfig, saveThemeDisplayConfig } from '@/api/themeDisplayConfig'
  import { updatePluginConfig } from '@/api/plugin'
  import { apiConfigToUiForm, buildThemeDisplayPatch } from '@/api/themeDisplayMapper'
  import { ApiError } from '@/adapters/http/types'
  import { themeTabForField } from './themeErrorTab'
  import type { ThemeDisplayConfig } from '@/api/generated/models/themeDisplayConfig'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'TplConfigThemePage' })

  const tabComponents: Record<TplThemeTabKey, object> = {
    basic: BasicTab,
    home: HomeTab,
    page: PageTab,
    nav: NavTab,
    other: OtherTab,
    seo: SeoTab,
    ads: AdsTab,
  }

  const apiTitle = ref('')
  const pageTitle = computed(() => apiTitle.value || t('views.tpl_config.theme.themeConfig'))
  const loading = ref(false)
  const saving = ref(false)
  const activeTab = ref<string>('basic')
  const themeConfig = ref<Record<string, unknown>>({})
  const baselineApi = ref<ThemeDisplayConfig | null>(null)
  const extraTabs = ref<CompanionTab[]>([])
  const companionValues = ref<Record<string, Record<string, unknown>>>({})
  const companionRef = ref<{ payload: () => Record<string, unknown> } | null>(null)

  const primaryTabs = computed(() => [
    ...tplThemeTabs().map((tab) => ({ id: tab.key, label: tab.label })),
    ...extraTabs.value.map((tab) => ({ id: tab.id, label: tab.label })),
  ])

  const activeCompanion = computed(() => extraTabs.value.find((tab) => tab.id === activeTab.value) ?? null)

  function valuesFor(slug: string) {
    return companionValues.value[slug] ?? {}
  }

  function setThemeVal(key: string, value: unknown) {
    const next = { ...themeConfig.value }
    set(next, key, value)
    themeConfig.value = next
  }

  function rememberCompanions(companions: CompanionPlugin[]) {
    extraTabs.value = companionTabs(companions)
    const next: Record<string, Record<string, unknown>> = {}
    for (const plugin of companions) next[plugin.slug] = plugin.values ?? {}
    companionValues.value = next
    if (!primaryTabs.value.some((tab) => tab.id === activeTab.value)) activeTab.value = 'basic'
  }

  async function load() {
    loading.value = true
    try {
      const [data, companions] = await Promise.all([fetchThemeDisplayConfig(), fetchThemeCompanions()])
      baselineApi.value = data
      themeConfig.value = apiConfigToUiForm(data)
      rememberCompanions(companions.companions)
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  async function save() {
    const plan = companionSavePlan(activeTab.value, activeCompanion.value?.canUpdate ?? false)
    if (plan === 'readonly') return
    if (plan === 'plugin') {
      const tab = activeCompanion.value
      if (!tab) return
      saving.value = true
      try {
        const patch = companionRef.value?.payload() ?? {}
        const updated = await updatePluginConfig(tab.slug, patch)
        companionValues.value = { ...companionValues.value, [tab.slug]: { ...companionValues.value[tab.slug], ...updated } }
        message.success(t('components.configFields.saveSuccess'))
      } catch (e) {
        message.error(e instanceof Error ? e.message : t('components.configFields.saveFailed'))
      } finally {
        saving.value = false
      }
      return
    }
    if (!baselineApi.value) return
    const patch = buildThemeDisplayPatch(themeConfig.value, baselineApi.value)
    if (!Object.keys(patch).length) {
      message.info(t('views.system.configanalytics.noChange'))
      return
    }
    saving.value = true
    try {
      const updated = await saveThemeDisplayConfig(patch)
      baselineApi.value = updated
      themeConfig.value = apiConfigToUiForm(updated)
      message.success(t('components.configFields.saveSuccess'))
    } catch (e) {
      // ：整页提交，422 带出的字段名已在提示文案里；再切到该字段所在的标签页，站长不用逐页找
      const tab = e instanceof ApiError ? themeTabForField(e.field) : null
      if (tab) activeTab.value = tab
      message.error(e instanceof Error ? e.message : t('components.configFields.saveFailed'))
    } finally {
      saving.value = false
    }
  }

  onMounted(load)
</script>
