import { computed, onMounted, ref } from 'vue'
import { message } from 'ant-design-vue'
import { saveAdminAssistant } from '@/api/adminAssistantConfig'
import { saveAiCover } from '@/api/aiCoverConfig'
import { saveAiSearch } from '@/api/aiSearchConfig'
import { saveAiSeo } from '@/api/aiSeoConfig'
import { saveMeilisearch } from '@/api/meiliConfig'
import { UnmappedScopeError, fetchSystemPage, pruneSystemConfigSavePayload, saveSystemForm } from '@/api/system'
import { saveThemeAi } from '@/api/themeAiConfig'
import { saveUserAccess } from '@/api/userAccessConfig'
import { FLAT_SCOPE_SECRET_MASK } from '@/api/flatUiConfigScope'
import { isLegacyMacI18nKey, transformI18n, useI18n } from '@/hooks/useI18n'

/**
 * `autoLoad: false`：挂载时不自动拉取，由页面自己在 `load()` 之后叠加其它 scope 的回显（——
 * 自动拉取与页面叠加并发时，后到的整份 `config` 会把已叠加的键冲掉）。
 */
export function useSystemConfigPage(
  controller: string,
  action: string,
  options?: { payloadRoot?: string; autoLoad?: boolean },
) {
  const { t } = useI18n()
  const loading = ref(false)
  const saving = ref(false)
  const config = ref<Record<string, unknown>>({})
  const meta = ref<Record<string, unknown>>({})
  const rawTitle = ref('')
  // 标题在渲染时按当前语言翻译：load() 时一次性翻好存起来，切换语言后会停在旧语言
  const pageTitle = computed(() => transformI18n(rawTitle.value) || (isLegacyMacI18nKey(rawTitle.value) ? '' : rawTitle.value))

  async function load() {
    loading.value = true
    try {
      const data = await fetchSystemPage(controller, action)
      rawTitle.value = String(data.title || '')
      const nextConfig = (data.config || {}) as Record<string, unknown>
      config.value = nextConfig
      meta.value = (data.meta || {}) as Record<string, unknown>
    } catch (e) {
      // 该 scope 在 v11 没有数据源（未映射）：静默留空即可，别报「加载失败」；真错误照常提示
      if (!(e instanceof UnmappedScopeError)) {
        message.error(e instanceof Error ? e.message : t('components.configFields.loadFailed'))
      }
    } finally {
      loading.value = false
    }
  }

  async function savePayload(postPath: string, payload: Record<string, unknown>) {
    if (options?.payloadRoot === 'meilisearch') {
      await saveMeilisearch(payload.meilisearch as Record<string, unknown>)
      return
    }
    if (options?.payloadRoot === 'ai_search') {
      await saveAiSearch(payload.ai_search as Record<string, unknown>)
      return
    }
    if (options?.payloadRoot === 'user_access') {
      await saveUserAccess(payload.user_access as Record<string, unknown>)
      return
    }
    if (options?.payloadRoot === 'ai_seo') {
      await saveAiSeo(payload.ai_seo as Record<string, unknown>)
      return
    }
    if (options?.payloadRoot === 'ai_cover') {
      await saveAiCover(payload.ai_cover as Record<string, unknown>)
      return
    }
    if (options?.payloadRoot === 'admin_assistant') {
      await saveAdminAssistant(payload.admin_assistant as Record<string, unknown>)
      return
    }
    if (options?.payloadRoot === 'theme_ai') {
      await saveThemeAi(payload.theme_ai as Record<string, unknown>)
      return
    }
    await saveSystemForm(postPath, payload)
  }

  /** 把提交的嵌套 payload 拍平成 路径 → 值（只取标量叶子） */
  function flatten(obj: unknown, prefix = '', out: Record<string, string> = {}) {
    if (obj === null || typeof obj !== 'object') {
      if (prefix) out[prefix] = obj === null || obj === undefined ? '' : String(obj)
      return out
    }
    for (const [k, v] of Object.entries(obj as Record<string, unknown>)) {
      flatten(v, prefix ? `${prefix}.${k}` : k, out)
    }
    return out
  }

  function readPath(obj: unknown, path: string): unknown {
    return path.split('.').reduce<unknown>((acc, k) => {
      if (acc === null || typeof acc !== 'object') return undefined
      return (acc as Record<string, unknown>)[k]
    }, obj)
  }

  /**
   * 保存后**回读比对**：提交了但回读不一致（或回读里根本没有这个键）的字段，
   * 说明后端没有接收它——如实提示条数，不再一律「保存成功」（v10 的
   * config_2/config_3 那两个 tab 就是这么假成功的）。
   *
   * 两种 secret 情形要跳过，否则会误报：
   * 1. 提交值本身是掩码（或空串）＝ 这次没改密钥，掩码不进 PUT；
   * 2. **回读值是掩码** ＝ 密钥只写不回显（`ConfigService::maskSecrets()`），
   *    提交了真实密钥也永远比不出相等，此时没有「后端没接收」的任何证据，
   *    按已保存处理。
   */
  function unsavedPaths(payload: Record<string, unknown>, reloaded: Record<string, unknown>): string[] {
    const submitted = flatten(payload)
    return Object.entries(submitted)
      .filter(([path, value]) => {
        if (value === '' || value === FLAT_SCOPE_SECRET_MASK) return false
        const reloadedValue = String(readPath(reloaded, path) ?? '')
        if (reloadedValue === FLAT_SCOPE_SECRET_MASK) return false
        return reloadedValue !== value
      })
      .map(([path]) => path)
  }

  async function save(
    postPath: string,
    payload: Record<string, unknown>,
    hooks?: { afterLoad?: () => Promise<void> },
  ) {
    saving.value = true
    const verifyPayload =
      postPath === 'system/config' ? pruneSystemConfigSavePayload(payload) : payload
    try {
      await savePayload(postPath, verifyPayload)
      await load()
      if (hooks?.afterLoad) await hooks.afterLoad()
      const unsaved = unsavedPaths(verifyPayload, config.value as Record<string, unknown>)
      if (unsaved.length) {
        message.warning(t('components.configFields.partialSave', { n: unsaved.length }))
      } else {
        message.success(t('components.configFields.saveSuccess'))
      }
    } catch (e) {
      // 显式保存动作不该没反应：该 scope 无 v11 端点时给一句中性提示
      if (e instanceof UnmappedScopeError) message.info(t('views.mac.pending.k9fd1a0'))
      else message.error(e instanceof Error ? e.message : t('components.configFields.saveFailed'))
    } finally {
      saving.value = false
    }
  }

  if (options?.autoLoad !== false) onMounted(load)

  return {
    loading,
    saving,
    config,
    meta,
    pageTitle,
    load,
    save,
  }
}
