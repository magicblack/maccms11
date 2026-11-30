<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <div class="td-wrap" data-testid="theme-design-wizard">
      <div class="td-nav">
        <div
          v-for="(step, index) in steps"
          :key="step.key"
          class="td-nav-item"
          :data-testid="`td-step-nav-${step.key}`"
          :class="{
            active: currentStep === index,
            done: currentStep > index,
            'is-locked': !pbTheme && index > 0,
          }"
          @click="onNavStep(index)"
        >
          <span class="td-no">{{ index + 1 }}</span>
          <span>{{ step.label }}</span>
        </div>
      </div>

      <div class="td-main td-content">
        <OverviewStep
          v-if="currentStep === 0"
          :draft="draft"
          :themes="themeEntries"
          :layout-presets="layoutPresets"
          :preset-id="presetId"
          @select-theme="selectTheme"
          @select-preset="selectPreset"
          @theme-created="onAiThemeCreated"
        />
        <AppearanceStep
          v-else-if="currentStep === 1"
          :draft="draft"
          :schemes="data?.schemes || []"
          :fonts="data?.fonts || []"
          :theme-logo="data?.theme_logo || ''"
          :theme-avatar="data?.theme_avatar || ''"
          :copyright-ph="data?.footer_copyright_ph || ''"
          @patch="patchAttributes"
          @refresh-preview="onRefreshPreview"
        />
        <NavbarStep
          v-else-if="currentStep === 2"
          :selected="draft.navbar?.type_ids || []"
          :links="draft.navbar?.links || []"
          @update="patchNavbar"
        />
        <FooterStep
          v-else-if="currentStep === 3"
          :links="draft.footer?.links || []"
          :type-ids="draft.footer?.type_ids || []"
          @update="patchFooter"
        />
        <HomepageStep
          v-else-if="currentStep === 4"
          :sections="draft.homepage?.sections || []"
          :catalog="data?.sections_catalog || []"
          :opening="saving"
          :pb-active="homepagePbActive"
          @update="patchHomepage"
          @open-builder="openBuilder"
        />
        <PublishStep
          v-else
          :dir="dir"
          :draft="draft"
          :has-published="data?.has_published || false"
          :iframe-src="iframeSrc"
          :preview-url="previewUrl"
          :preview-loading="previewLoading"
          :preview-status="previewStatus"
          :saving="saving"
          :publishing="publishing"
          :publishing-new="publishingNew"
          :history="history"
          @save="saveAll(true)"
          @publish="publish"
          @publish-new="publishNew"
          @rollback="rollback"
          @refresh-preview="onRefreshPreview"
          @refresh-history="loadHistory"
        />
      </div>

      <div class="td-footer-bar">
        <a-button class="td-prev" :disabled="currentStep === 0" @click="prev">{{ $t('views.theme_design.design.keeb690') }}</a-button>
        <a-space>
          <a-button
            class="td-save"
            :loading="saving"
            :disabled="!pbTheme"
            data-testid="td-save-draft"
            @click="saveAll(true)"
          >{{ $t('views.theme_design.design.draft') }}</a-button>
          <a-button
            v-if="currentStep < steps.length - 1"
            class="td-next"
            type="primary"
            :disabled="loading"
            data-testid="td-next-step"
            @click="next"
          >{{ $t('views.theme_design.design.k38ce27') }}</a-button>
        </a-space>
      </div>
    </div>

    <PresetNextChoiceModal
      :open="presetNextOpen"
      :mode="presetNextMode"
      :pb-theme="pbTheme"
      :busy="presetBusy"
      @cancel="presetNextOpen = false"
      @apply="onPresetNextApply"
      @create-new="openPresetCreate"
      @reset="onPresetNextReset"
    />
    <PresetCreateThemeModal
      :open="presetCreateOpen"
      :preset-id="presetId"
      :busy="presetBusy"
      @cancel="presetCreateOpen = false"
      @submit="onPresetCreateSubmit"
    />
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, ref, watch } from 'vue'
  import { useRoute, useRouter } from 'vue-router'
  import { Modal, message } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import OverviewStep from './steps/OverviewStep.vue'
  import AppearanceStep from './steps/AppearanceStep.vue'
  import NavbarStep from './steps/NavbarStep.vue'
  import FooterStep from './steps/FooterStep.vue'
  import HomepageStep from './steps/HomepageStep.vue'
  import PublishStep from './steps/PublishStep.vue'
  import PresetNextChoiceModal from './components/PresetNextChoiceModal.vue'
  import PresetCreateThemeModal from './components/PresetCreateThemeModal.vue'
  import { pageBuilderLocation } from './pageBuilderNav'
  import { useI18n } from '@/hooks/useI18n'
  import {
    adminThemeDesignDraftGet,
    adminThemeDesignDraftSave,
    adminThemeDesignHistory,
    adminThemeDesignPreview,
    adminThemeDesignPublish,
    adminThemeDesignRollback,
  } from '@/api/generated/endpoints/admin-theme-design'
  import { adminTemplateList } from '@/api/generated/endpoints/admin-template'
  import { adminThemeDesignCreateFromPreset } from '@/api/themeDesignCreateFromPreset'
  import type {
    ThemeDesignConfig,
    ThemeDesignConfigAttributes,
    ThemeDesignConfigFooter,
    ThemeDesignConfigNavbar,
    ThemeDesignDraftResponse,
    ThemeDesignHistoryEntry,
    ThemeDesignSaveStepRequestData,
    ThemeDesignSection,
    ThemeDesignThemeEntry,
  } from '@/api/generated/models'

  defineOptions({ name: 'ThemeDesignPage' })

  const { t } = useI18n()
  const route = useRoute()
  const router = useRouter()

  const steps = computed(() => [
    { key: 'overview', label: t('views.theme_design.design.k863853') },
    { key: 'appearance', label: t('views.theme_design.design.k311a86') },
    { key: 'navbar', label: t('views.theme_design.design.steps.navbarStep.title') },
    { key: 'footer', label: t('views.theme_design.design.steps.footerStep.title') },
    { key: 'homepage', label: t('views.theme_design.design.steps.homepageStep.title') },
    { key: 'publish', label: t('views.theme_design.design.kfbd9f7') },
  ])

  const dir = ref('')
  const loading = ref(false)
  const saving = ref(false)
  const publishing = ref(false)
  const publishingNew = ref(false)
  const currentStep = ref(0)
  const data = ref<ThemeDesignDraftResponse | null>(null)
  const draft = ref<ThemeDesignConfig>({})
  const history = ref<ThemeDesignHistoryEntry[]>([])
  const iframeSrc = ref('about:blank')
  const previewUrl = ref('')
  const previewLoading = ref(false)
  const previewStatus = ref('')
  const dirty = ref(false)

  // ：Page Builder 版式（`GET draft` 的 `pb_presets`），离开「概览」时选择沿用 / 重置 / 另建主题。
  type LayoutPreset = { id: string; label: string; desc?: string; swatch?: string; selected?: boolean }
  const DEFAULT_PRESET = 'preset-clean'
  const layoutPresets = computed<LayoutPreset[]>(() => (data.value as { pb_presets?: LayoutPreset[] } | null)?.pb_presets || [])
  const selectedPreset = ref('')
  const presetId = computed(
    () =>
      selectedPreset.value ||
      String((draft.value.attributes as { preset_id?: string } | undefined)?.preset_id || '') ||
      layoutPresets.value.find((p) => p.selected)?.id ||
      DEFAULT_PRESET,
  )
  const presetNextOpen = ref(false)
  const presetCreateOpen = ref(false)
  const presetBusy = ref(false)
  const themeEntries = computed(() => (data.value?.themes || []) as ThemeDesignThemeEntry[])
  const pbTheme = computed(() => {
    const row = themeEntries.value.find((t) => t.dir === dir.value)
    if (row && typeof row.pb_theme === 'boolean') {
      return row.pb_theme === true
    }
    return (data.value as { pb_theme?: boolean } | null)?.pb_theme === true
  })
  const presetNextMode = computed<'next' | 'new_only'>(() => {
    if (!pbTheme.value) return 'next'
    return dir.value && dir.value !== 'default' ? 'next' : 'new_only'
  })

  const pageTitle = computed(() => t('views.theme_design.design.k6c6d46'))

  async function resolveDefaultDir(): Promise<string> {
    const queryDir = route.query.theme
    if (typeof queryDir === 'string' && queryDir !== '') return queryDir

    const list = (await adminTemplateList()) as unknown as { items?: { name: string; is_active: boolean }[] }
    const items = list.items ?? []
    return items.find((i) => i.is_active)?.name || items[0]?.name || ''
  }

  function ensureDirFromQuery(): void {
    if (dir.value) return
    const queryDir = route.query.theme
    if (typeof queryDir === 'string' && queryDir !== '') {
      dir.value = queryDir
    }
  }

  async function load() {
    loading.value = true
    try {
      ensureDirFromQuery()
      if (!dir.value) {
        dir.value = await resolveDefaultDir()
      }
      if (!dir.value) {
        message.error(t('views.template.index.kb089cb'))
        return
      }

      let res = (await adminThemeDesignDraftGet(dir.value)) as unknown as ThemeDesignDraftResponse
      if (typeof route.query.theme !== 'string' && res.pb_theme === false) {
        const themes = (res.themes || []) as Array<{ dir: string; pb_theme?: boolean }>
        const pb = themes.find((t) => t.pb_theme)
        if (pb && pb.dir !== dir.value) {
          dir.value = pb.dir
          res = (await adminThemeDesignDraftGet(dir.value)) as unknown as ThemeDesignDraftResponse
        }
      }
      data.value = res
      draft.value = JSON.parse(JSON.stringify(res.draft)) as ThemeDesignConfig
      dirty.value = false
      selectedPreset.value = ''
      if (res.pb_theme === false) currentStep.value = 0
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.theme_design.design.previewFailed'))
    } finally {
      loading.value = false
    }
    await refreshPreview(false)
  }

  async function saveAll(notify = false): Promise<boolean> {
    if (!pbTheme.value) return true
    if (!dirty.value && !notify) return true
    saving.value = true
    try {
      await adminThemeDesignDraftSave(dir.value, { step: 'attributes', data: (draft.value.attributes ?? {}) as ThemeDesignSaveStepRequestData })
      await adminThemeDesignDraftSave(dir.value, { step: 'navbar', data: (draft.value.navbar ?? {}) as ThemeDesignSaveStepRequestData })
      await adminThemeDesignDraftSave(dir.value, { step: 'footer', data: (draft.value.footer ?? {}) as ThemeDesignSaveStepRequestData })
      await adminThemeDesignDraftSave(dir.value, { step: 'homepage', data: { sections: draft.value.homepage?.sections ?? [] } as ThemeDesignSaveStepRequestData })
      dirty.value = false
      if (notify) message.success(t('views.theme_design.design.draftAlreadySave'))
      return true
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.theme_design.design.publishFailed'))
      return false
    } finally {
      saving.value = false
    }
  }

  async function refreshPreview(save = true) {
    previewLoading.value = true
    previewStatus.value = t('views.theme_design.design.steps.publishStep.kbc5bba')
    try {
      if (save) await saveAll()
      const res = (await adminThemeDesignPreview(dir.value, { path: '/' })) as unknown as { url: string }
      previewUrl.value = res.url
      iframeSrc.value = res.url
      previewStatus.value = ''
    } catch (e) {
      previewStatus.value = e instanceof Error ? e.message : t('views.theme_design.design.previewFailed')
    } finally {
      previewLoading.value = false
    }
  }

  async function loadHistory() {
    try {
      const res = (await adminThemeDesignHistory(dir.value)) as unknown as { items: ThemeDesignHistoryEntry[] }
      history.value = res.items
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.theme_design.design.steps.publishStep.history'))
    }
  }

  async function publish() {
    publishing.value = true
    try {
      if (!(await saveAll())) return
      await adminThemeDesignPublish(dir.value, { mode: 'update' })
      message.success(t('views.theme_design.design.themeAlreadyPublish'))
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.theme_design.design.publishFailed'))
    } finally {
      publishing.value = false
    }
  }

  async function publishNew(payload: { dir: string; name: string; intro: string }) {
    publishingNew.value = true
    try {
      if (!(await saveAll())) return
      const res = (await adminThemeDesignPublish(dir.value, {
        mode: 'new',
        new_dir: payload.dir,
        new_name: payload.name,
        new_intro: payload.intro,
      })) as unknown as { dir: string }
      dir.value = res.dir
      message.success(t('views.theme_design.design.switchedToNewTheme', { dir: res.dir }))
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.theme_design.design.publishFailed'))
    } finally {
      publishingNew.value = false
    }
  }

  async function rollback(ts: string) {
    try {
      const res = (await adminThemeDesignRollback(dir.value, { ts })) as unknown as {
        draft: ThemeDesignConfig
      }
      draft.value = JSON.parse(JSON.stringify(res.draft)) as ThemeDesignConfig
      dirty.value = false
      message.success(t('views.theme_design.design.steps.publishStep.rollback'))
      await refreshPreview(false)
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.theme_design.design.publishFailed'))
    }
  }

  function patchAttributes(attributes: ThemeDesignConfigAttributes) {
    draft.value = { ...draft.value, attributes: { ...(draft.value.attributes || {}), ...attributes } }
    dirty.value = true
  }

  function patchNavbar(navbar: ThemeDesignConfigNavbar) {
    draft.value = { ...draft.value, navbar }
    dirty.value = true
  }

  function patchFooter(footer: ThemeDesignConfigFooter) {
    draft.value = { ...draft.value, footer }
    dirty.value = true
  }

  /** 草稿含 pages 时首页由搭建器渲染，sections 开关对前台不生效 */
  const homepagePbActive = computed(() => {
    const pages = draft.value?.pages
    return Boolean(pages && typeof pages === 'object' && Object.keys(pages as object).length > 0)
  })

    function patchHomepage(sections: ThemeDesignSection[]) {
    draft.value = { ...draft.value, homepage: { sections } }
    dirty.value = true
  }

  /** ：先存草稿（本步区块开关只在内存里），保存失败（dirty 仍为 true）不跳转。 */
  async function openBuilder() {
    await saveAll()
    if (dirty.value) return
    void router.push(pageBuilderLocation(String(route.params.moduleKey || ''), dir.value))
  }

  function selectTheme(nextDir: string) {
    if (nextDir === dir.value) return
    dir.value = nextDir
    void router.replace({ query: { ...route.query, theme: nextDir } })
    void load()
  }

  function onAiThemeCreated(createdDir: string) {
    dir.value = createdDir
    void load()
  }

  function onRefreshPreview() {
    void refreshPreview(true)
  }

  function onNavStep(index: number) {
    if (!pbTheme.value && index > 0) return
    goStep(index)
  }

  function goStep(index: number) {
    if (!pbTheme.value && index > 0) return
    currentStep.value = index
    if (index === 5) void loadHistory()
  }

  function prev() {
    if (currentStep.value > 0) goStep(currentStep.value - 1)
  }

  function next() {
    if (currentStep.value === 0 && layoutPresets.value.length) {
      presetNextOpen.value = true
      return
    }
    if (!pbTheme.value) return
    if (currentStep.value < steps.value.length - 1) goStep(currentStep.value + 1)
  }

  function selectPreset(id: string) {
    selectedPreset.value = id
  }

  function errMessage(e: unknown): string {
    return e instanceof Error ? e.message : t('views.common.operateFailed')
  }

  async function savePresetStep(step: 'preset' | 'preset_reset', body: Record<string, unknown>) {
    await saveAll()
    const res = (await adminThemeDesignDraftSave(dir.value, { step, data: body as ThemeDesignSaveStepRequestData })) as unknown as {
      draft?: ThemeDesignConfig
    }
    if (res?.draft) draft.value = JSON.parse(JSON.stringify(res.draft)) as ThemeDesignConfig
  }

  async function onPresetNextApply(keepHomepage: boolean) {
    presetBusy.value = true
    try {
      await savePresetStep('preset', { preset_id: presetId.value, keep_homepage: keepHomepage })
      message.info(t('views.theme_design.design.presetNextModal.draftOnlyToast'))
      presetNextOpen.value = false
      goStep(1)
    } catch (e) {
      message.error(errMessage(e))
    } finally {
      presetBusy.value = false
    }
  }

  function onPresetNextReset(keepChrome: boolean) {
    Modal.confirm({
      title: t('views.theme_design.design.presetNextModal.confirmResetTitle'),
      content: keepChrome
        ? t('views.theme_design.design.presetNextModal.confirmResetKeep')
        : t('views.theme_design.design.presetNextModal.confirmReset'),
      okType: 'danger',
      async onOk() {
        presetBusy.value = true
        try {
          await savePresetStep('preset_reset', { preset_id: presetId.value, keep_chrome: keepChrome })
          message.success(t('views.theme_design.design.presetNextModal.resetOk'))
          presetNextOpen.value = false
          await load()
          goStep(1)
        } catch (e) {
          message.error(errMessage(e))
        } finally {
          presetBusy.value = false
        }
      },
    })
  }

  function openPresetCreate() {
    presetNextOpen.value = false
    presetCreateOpen.value = true
  }

  async function onPresetCreateSubmit(payload: { new_name: string; new_dir: string }) {
    presetBusy.value = true
    try {
      const res = await adminThemeDesignCreateFromPreset({
        preset_id: presetId.value,
        new_dir: payload.new_dir,
        new_name: payload.new_name,
        base_dir: dir.value && dir.value !== 'default' ? dir.value : undefined,
      })
      presetCreateOpen.value = false
      message.success(t('views.theme_design.design.presetNextModal.createOk'))
      dir.value = res.new_theme || res.dir
      await load()
      goStep(1)
    } catch (e) {
      message.error(errMessage(e))
    } finally {
      presetBusy.value = false
    }
  }

  watch(currentStep, () => {
    if (currentStep.value >= 1 && dirty.value) void refreshPreview(true)
  })

  watch(
    () => route.query.theme,
    (queryDir) => {
      if (typeof queryDir !== 'string' || queryDir === '' || queryDir === dir.value) return
      dir.value = queryDir
      void load()
    },
  )

  onMounted(load)
</script>

<style lang="less">
  @import './styles/td-design.less';

  .td-nav .td-nav-item.is-locked {
    cursor: not-allowed;
    opacity: 0.45;
    pointer-events: none;
  }

  .td-nav .td-nav-item.is-locked:hover {
    background: transparent;
    color: #666;
  }
</style>
