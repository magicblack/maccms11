<template>
  <div class="td-pb-body mac-pb-page" data-testid="theme-design-page-builder">
    <PbStudioHeader
      :title="pageTitle"
      :theme="theme"
      :route="route"
      :route-label="routeLabel"
      :page-groups="pageRegistry"
      :saving="saving"
      :refreshing="previewRefreshing"
      :initting="initting"
      :show-member-mock="isMemberShellRoute"
      :member-mock="memberMock"
      @back="goBack"
      @save="() => saveDraft()"
      @refresh="refreshPreview"
      @init-page="onInitPage"
      @viewport="viewport = $event"
      @route-change="onRouteChange"
      @member-mock-change="onMemberMockChange"
    />
    <div v-if="loading" class="mac-pb-page__loading">
      <a-spin :tip="$t('views.theme_design.pageBuilder.k933211')" />
    </div>
    <PbEditorShell
      v-else
      ref="shellRef"
      v-model="blocks"
      v-model:regions="pageRegions"
      :kit="kit"
      :theme="theme"
      :route="route"
      :route-palette="routePalette"
      :page-type="currentPageType"
      :preview-url="previewUrl"
      :viewport="viewport"
      :site-title="siteTitle"
      :nav-links="navLinks"
      :primary-color="primaryColor"
      :bg-color="bgColor"
      :text-color="textColor"
      :member-mock="memberMock"
    />
  </div>
</template>

<script lang="ts" setup>
  import { computed, onMounted, ref } from 'vue'
  import { useRoute, useRouter } from 'vue-router'
  import { message } from 'ant-design-vue'
  import PbEditorShell from '../page-builder/PbEditorShell.vue'
  import PbStudioHeader from '../page-builder/PbStudioHeader.vue'
  import { useI18n } from '@/hooks/useI18n'
  import type { PbBlock, PbKitItem } from '@/views/theme_design/types'
  import { adminThemeDesignDraftGet, adminThemeDesignDraftSave } from '@/api/generated/endpoints/admin-theme-design'
  import type { ThemeDesignDraftResponse } from '@/api/generated/models/themeDesignDraftResponse'
  import { fetchPageBuilderCatalog, initPageBuilderRoute } from '@/api/themeDesignPb'
  import {
    pageBlocksFromDraft,
    pageRegionsFromDraft,
    uiBlocksToHomepagePayload,
    uiBlocksToPagePayload,
    type PbPageRegions,
  } from '../design/mapPbDraft'
  import type { PbPagePickerGroups } from '../page-builder/PbPagePicker.vue'
  import { normalizeThemeDesignPreviewPath } from '../design/v11SiteOrigin'
  import { apiToUi } from '../design/mapThemeDesignDraft'
  import { designerLocation } from '../design/pageBuilderNav'
  import { ApiError } from '@/adapters/http/types'

  const { t } = useI18n()

  defineOptions({ name: 'ThemeDesignPageBuilder' })

  const router = useRouter()
  const routeMeta = useRoute()

  const loading = ref(true)
  const saving = ref(false)
  const initting = ref(false)
  const previewRefreshing = ref(false)
  const memberMock = ref('member')
  const shellRef = ref<{ refreshPreview?: () => void } | null>(null)
  const viewport = ref<'desktop' | 'mobile'>('desktop')
  const pageTitle = computed(() => t('views.theme_design.pageBuilder.kedb66b'))
  const theme = ref('default')
  const route = ref('index/index')
  const kit = ref<PbKitItem[]>([])
  const blocks = ref<PbBlock[]>([])
  const pageRegions = ref<PbPageRegions>({})
  const siteTitle = ref('')
  const navLinks = ref<{ label: string; url: string }[]>([])
  const primaryColor = ref('#1677ff')
  const bgColor = ref('#ffffff')
  const textColor = ref('#1f1f1f')
  const previewUrl = ref('/')
  const pageRegistry = ref<PbPagePickerGroups | undefined>(undefined)
  const routePreviewPaths = ref<Record<string, string>>({})
  const routePalette = ref<Record<string, string[]>>({})
  const currentPageType = computed(() => {
    const groups = pageRegistry.value
    if (groups) {
      for (const rows of Object.values(groups)) {
        const hit = rows.find((r) => r.route === route.value)
        if (hit?.page_type) return hit.page_type
      }
    }
    return route.value === 'index/index' ? 'home' : 'list'
  })

  const moduleKey = computed(() => String(routeMeta.params.moduleKey || '7'))

  const routeLabels = computed<Record<string, string>>(() => ({
    'index/index': t('views.theme_design.pageBuilder.kdb1c89'),
    'vod/show': t('views.theme_design.pageBuilder.categoryList'),
    'vod/detail': t('views.theme_design.pageBuilder.kd474c4'),
    'vod/play': t('views.theme_design.pageBuilder.vodPlay'),
    'art/detail': t('views.theme_design.pageBuilder.artDetail'),
    'art/read': t('views.theme_design.pageBuilder.artRead'),
    'manga/detail': t('views.theme_design.pageBuilder.mangaDetail'),
    'manga/play': t('views.theme_design.pageBuilder.mangaRead'),
  }))

  const routeLabel = computed(() => routeLabels.value[route.value] || route.value)

  const AUTH_PAGE_ROUTES = new Set(['user/login', 'user/findpass', 'user/findpass_msg', 'user/reg'])
  const isMemberShellRoute = computed(
    () => route.value.startsWith('user/') && !AUTH_PAGE_ROUTES.has(route.value),
  )

  function errMessage(e: unknown): string {
    if (e instanceof ApiError) return e.message
    if (e instanceof Error) return e.message
    return t('views.common.operateFailed')
  }

  function goBack() {
    router.push(designerLocation(moduleKey.value, theme.value))
  }

  async function load() {
    loading.value = true
    try {
      const qTheme = String(routeMeta.query.theme || '').trim()
      const qRoute = String(routeMeta.query.route || 'index/index').trim()
      theme.value = qTheme || theme.value
      route.value = qRoute || 'index/index'

      const [catalog, draftRes] = await Promise.all([
        fetchPageBuilderCatalog(theme.value),
        adminThemeDesignDraftGet(theme.value) as unknown as Promise<ThemeDesignDraftResponse>,
      ])
      kit.value = catalog.items || []
      pageRegistry.value = catalog.page_registry
      routePreviewPaths.value = catalog.route_preview_paths || {}
      routePalette.value = catalog.route_palette || {}
      const ui = apiToUi(draftRes.draft, draftRes.theme || theme.value)
      theme.value = ui.theme
      siteTitle.value = ui.header?.title || t('views.theme_design.pageBuilder.kfaafc6')
      navLinks.value = ui.nav || []
      primaryColor.value = ui.colors?.primary || '#1677ff'
      bgColor.value = ui.colors?.bg || '#ffffff'
      textColor.value = ui.colors?.text || '#1f1f1f'
      blocks.value = pageBlocksFromDraft(draftRes.draft as Record<string, unknown>, route.value)
      pageRegions.value = pageRegionsFromDraft(draftRes.draft as Record<string, unknown>, route.value)
      syncPreviewPath()
      // ：纯打开只读，不自动 init-page；空画布由用户点「初始化」
    } catch (e) {
      message.error(errMessage(e))
    } finally {
      loading.value = false
    }
  }

  function syncPreviewPath() {
    const r = route.value
    let raw = routePreviewPaths.value[r]
    if (!raw) {
      if (r === 'index/index') {
        raw = '/'
      } else if (/^[a-z0-9_]+\/[a-z0-9_]+$/.test(r)) {
        raw = `/${r}`
      } else {
        raw = '/'
      }
    }
    previewUrl.value = normalizeThemeDesignPreviewPath(raw)
  }

  const AUTH_MODAL_ROUTE = '__auth_modal__'

  async function onRouteChange(next: string) {
    if (next === AUTH_MODAL_ROUTE) {
      message.info(t('views.theme_design.pageBuilder.authModalInWizard'))
      return
    }
    await saveDraft(true)
    route.value = next
    await router.replace({
      path: routeMeta.path,
      query: { ...routeMeta.query, theme: theme.value, route: next },
    })
    const draftRes = (await adminThemeDesignDraftGet(theme.value)) as unknown as ThemeDesignDraftResponse
    blocks.value = pageBlocksFromDraft(draftRes.draft as Record<string, unknown>, next)
    pageRegions.value = pageRegionsFromDraft(draftRes.draft as Record<string, unknown>, next)
    syncPreviewPath()
    // ：换页不自动 init；空路由等用户点「初始化」
    shellRef.value?.refreshPreview?.()
  }

  async function saveDraft(silent = false) {
    saving.value = true
    try {
      const isHome = route.value === 'index/index'
      const payload = isHome
        ? uiBlocksToHomepagePayload(blocks.value, pageRegions.value)
        : uiBlocksToPagePayload(route.value, blocks.value, pageRegions.value)
      await adminThemeDesignDraftSave(theme.value, {
        step: (isHome ? 'homepage' : 'page') as import('@/api/generated/models/themeDesignSaveStepRequestStep').ThemeDesignSaveStepRequestStep,
        data: payload as import('@/api/generated/models/themeDesignSaveStepRequestData').ThemeDesignSaveStepRequestData,
      })
      // 预览同步不再自动 PUT；显式保存后刷新 iframe，使画布与草稿一致
      shellRef.value?.refreshPreview?.()
      if (!silent) {
        message.success(t('views.theme_design.pageBuilder.draftAlreadySave'))
      }
    } catch (e) {
      message.error(errMessage(e))
    } finally {
      saving.value = false
    }
  }

  function onMemberMockChange(mode: string) {
    memberMock.value = mode
    shellRef.value?.refreshPreview?.()
  }


  async function onInitPage() {
    initting.value = true
    try {
      const res = await initPageBuilderRoute(theme.value, route.value)
      const draftRes = (await adminThemeDesignDraftGet(theme.value)) as unknown as ThemeDesignDraftResponse
      blocks.value = pageBlocksFromDraft(draftRes.draft as Record<string, unknown>, route.value)
      pageRegions.value = pageRegionsFromDraft(draftRes.draft as Record<string, unknown>, route.value)
      if (res.preview_path) {
        previewUrl.value = normalizeThemeDesignPreviewPath(res.preview_path)
      }
      message.success(t('views.theme_design.pageBuilder.pbStudioHeader.initPageOk'))
      shellRef.value?.refreshPreview?.()
    } catch (e) {
      message.error(errMessage(e))
    } finally {
      initting.value = false
    }
  }

  async function refreshPreview() {
    previewRefreshing.value = true
    try {
      shellRef.value?.refreshPreview?.()
    } finally {
      setTimeout(() => {
        previewRefreshing.value = false
      }, 400)
    }
  }

  onMounted(load)
</script>

<style lang="less">
  @import '../page-builder/styles/pb-studio.less';
</style>

<style lang="less" scoped>
  .mac-pb-page {
    display: flex;
    flex-direction: column;
    height: 100%;
    min-height: 100vh;
    margin: 0;
    overflow: hidden;
    font-family: Inter, 'Noto Sans SC', system-ui, sans-serif;
    background: #1a1d23;
    color: #e8eaed;
  }

  .mac-pb-page__loading {
    flex: 1;
    display: flex;
    align-items: center;
    justify-content: center;
  }
</style>
