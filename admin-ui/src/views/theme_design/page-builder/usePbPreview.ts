import { computed, ref, watch, type ComputedRef, type Ref } from 'vue'
import { useDebounceFn } from '@vueuse/core'
import { adminThemeDesignDraftSave, adminThemeDesignPreview } from '@/api/generated/endpoints/admin-theme-design'
import { uiBlocksToHomepagePayload, uiBlocksToPagePayload } from '../design/mapPbDraft'
import type { ThemeDesignPreviewLink } from '@/api/generated/models/themeDesignPreviewLink'
import { absolutePreviewUrl, normalizeThemeDesignPreviewPath } from '../design/v11SiteOrigin'
import { ApiError } from '@/adapters/http/types'
import { i18n } from '@/locales'
import { useThemeDesignPbStore } from '@/store/modules/themeDesignPb'
import {
  fallbackPreviewUrl,
  fetchMac10PreviewUrl,
  isMac10BridgeEnabled,
  saveMac10ContentBlocks,
} from './pbMac10Bridge'
import type { PbBlock } from './types'
import { createDraftPersistGate } from './draftPersistGate'

type PreviewHtmlResult = {
  rev: number
  html: string
  css: string[]
}

export type PbPreviewMode = 'iframe' | 'shadow'

export function resolvePbPreviewMode(): PbPreviewMode {
  const env = import.meta.env.VITE_PB_PREVIEW_MODE as string | undefined
  if (env === 'shadow') return 'shadow'
  if (env === 'iframe') return 'iframe'
  return 'iframe'
}

export function mac10PathToBlockId(blocks: PbBlock[], path: string): string | null {
  if (/^blocks\.\d+$/.test(path)) {
    const m = /^blocks\.(\d+)$/.exec(path)
    if (!m) return null
    const list = blocks.filter((b) => b.enabled)
    return list[Number(m[1])]?.id ?? null
  }
  if (/^\d+$/.test(path)) {
    const list = blocks.filter((b) => b.enabled)
    return list[Number(path)]?.id ?? null
  }
  return null
}

export function usePbPreview(
  blocks: Ref<PbBlock[]>,
  selectedId: Ref<string | null>,
  ctx: Ref<{
    theme?: string
    route?: string
    previewPath?: string
    memberMock?: string
    siteTitle?: string
    navLinks?: { label: string; url: string }[]
    primaryColor?: string
    bg?: string
    text?: string
  }>,
  previewUrlSeed: Ref<string | undefined>,
  options?: {
    enabled?: Ref<boolean> | ComputedRef<boolean>
    debounceMs?: number
    persistDraft?: boolean
    mode?: PbPreviewMode
    /** 壳区域（site_header/hero/channel/footer）与 content 一并写入草稿 */
    regions?: Ref<import('../design/mapPbDraft').PbPageRegions>
  },
) {
  const mode = options?.mode ?? resolvePbPreviewMode()
  const enabled = options?.enabled ?? ref(true)
  const preview = ref<PreviewHtmlResult>({ rev: 0, html: '', css: [] })
  const iframeSrc = ref('')
  const loading = ref(false)
  const previewError = ref<string | null>(null)
  const pbStore = useThemeDesignPbStore()
  const useIframe = computed(() => mode === 'iframe')

  // ：打开 / 换页读出的内容不写回草稿，只有画布真的改了才写（见 draftPersistGate.ts）
  const shouldPersist = createDraftPersistGate()
  let syncRunning = false
  let syncQueued = false

  const runSyncPreview = async () => {
    if (!enabled.value) return
    if (syncRunning) {
      syncQueued = true
      return
    }
    syncRunning = true
    loading.value = true
    previewError.value = null
    try {
      const theme = ctx.value.theme || 'default'
      const route = ctx.value.route || 'index/index'

      if (useIframe.value) {
        if (options?.persistDraft && isMac10BridgeEnabled()) {
          if (shouldPersist(`${theme}|${route}`, JSON.stringify(blocks.value))) {
            const saveRes = await saveMac10ContentBlocks(theme, route, blocks.value)
            if (saveRes.code !== 1) {
              throw new Error(saveRes.msg || i18n.global.t('views.theme_design.pageBuilder.mac10.saveFailed'))
            }
          }
          iframeSrc.value = await fetchMac10PreviewUrl(theme, route)
        } else {
          if (options?.persistDraft) {
            const isHome = route === 'index/index'
            const regions = options.regions?.value
            const payload = isHome
              ? uiBlocksToHomepagePayload(blocks.value, regions)
              : uiBlocksToPagePayload(route, blocks.value, regions)
            if (shouldPersist(`${theme}|${route}`, JSON.stringify(payload))) {
              await adminThemeDesignDraftSave(theme, {
                step: isHome ? 'homepage' : 'page',
                data: payload as import('@/api/generated/models/themeDesignSaveStepRequestData').ThemeDesignSaveStepRequestData,
              })
            }
          }
          const path = normalizeThemeDesignPreviewPath(
            ctx.value.previewPath || previewUrlSeed.value || '/',
          )
          const link = (await adminThemeDesignPreview(theme, { path })) as unknown as ThemeDesignPreviewLink
          let absolute = absolutePreviewUrl(link.url)
          // ：只有搭建器画布声明编辑模式，前台才注入组件点选桥；向导实时预览不带，保持只读
          absolute = `${absolute}${absolute.includes('?') ? '&' : '?'}td_pb_edit=1`
          const mock = (ctx.value.memberMock || '').trim()
          if (mock && ['guest', 'member', 'vip'].includes(mock)) {
            const sep = absolute.includes('?') ? '&' : '?'
            absolute = `${absolute}${sep}td_member_mock=${encodeURIComponent(mock)}`
          }
          const bust = absolute.includes('?') ? '&' : '?'
          iframeSrc.value = `${absolute}${bust}_td=${Date.now()}`
        }
        pbStore.setPreviewRev(pbStore.previewRev + 1)
      }
    } catch (e) {
      previewError.value = e instanceof ApiError ? e.message : e instanceof Error ? e.message : i18n.global.t('views.theme_design.pageBuilder.previewFailed')
      if (useIframe.value && !iframeSrc.value) {
        iframeSrc.value = fallbackPreviewUrl(ctx.value.theme || 'default')
      }
    } finally {
      loading.value = false
      syncRunning = false
      if (syncQueued) {
        syncQueued = false
        void runSyncPreview()
      }
    }
  }

  const syncPreview = useDebounceFn(() => {
    void runSyncPreview()
  }, options?.debounceMs ?? 720)

  watch(blocks, () => syncPreview(), { deep: true, immediate: true })
  if (options?.regions) {
    watch(options.regions, () => syncPreview(), { deep: true })
  }
  watch(selectedId, () => {
    if (!useIframe.value) syncPreview()
  })
  watch(ctx, () => syncPreview(), { deep: true })
  watch(previewUrlSeed, () => {
    if (useIframe.value) syncPreview()
  })

  return {
    mode,
    useIframe,
    preview,
    iframeSrc,
    loading,
    previewError,
    refreshPreview: syncPreview,
  }
}
