<template>
  <MacPageShell :title="pageTitle" :loading="loading" :saving="saving" wide @save="save" @reset="load">
    <div class="mac-aisearch__toolbar" data-testid="aisearch-sync-toolbar">
      <a-input
        v-model:value="syncProvider"
        allow-clear
        :placeholder="$t('views.system.configaisearch.syncProviderPlaceholder')"
        style="width: 200px"
        data-testid="aisearch-sync-provider"
      />
      <a-button type="primary" :loading="syncing" data-testid="aisearch-sync-btn" @click="runSync">
        {{ $t('views.system.configaisearch.syncRun') }}
      </a-button>
      <span class="mac-aisearch__hint">{{ $t('views.system.configaisearch.syncHint') }}</span>
    </div>

    <SystemConfigFields :fields="activeFields" :config="config" @update="setVal" />

    <!-- ：v10 同页的「可信代理 IP」（v10 顶层 trusted_proxies），v11 存 security scope -->
    <a-form layout="vertical" class="mac-aisearch__proxies">
      <a-form-item :label="$t('views.system.configaisearch.trustedProxies')" :extra="$t('views.system.configaisearch.trustedProxiesTip')">
        <a-input v-model:value="trustedProxies" placeholder="127.0.0.1,172.16.0.0/12" data-testid="aisearch-trusted-proxies" />
      </a-form-item>
    </a-form>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, ref } from 'vue'
  import { message } from 'ant-design-vue'
  import { ApiError } from '@/adapters/http'
  import { adminAiSearchSync } from '@/api/generated/endpoints/admin-ext'
  import { set } from 'lodash-es'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import SystemConfigFields from '@/components/mac/SystemConfigFields.vue'
  import {
    fieldsToPayload,
    type ConfigField,
  } from '@/composables/useConfigFieldHelpers'
  import { useSystemConfigPage } from '@/composables/useSystemConfigPage'
  import { fetchAdminConfigScope, saveAdminConfigScope } from '@/api/adminScopedConfig'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'SystemConfigaisearchPage' })

  type TabDef = { id: string; postPath: string; fields: ConfigField[] }

  const TABS = computed<TabDef[]>(() => [
  {
    "id": "main",
    "postPath": "system/configaisearch",
    "fields": [
      {
        "key": "ai_search.enabled",
        "name": "ai_search[enabled]",
        "label": t('views.system.configaisearch.enableAiSearch'),
        "type": "radio",
        "options": [
          {
            "label": t('views.common.close'),
            "value": "0"
          },
          {
            "label": t('views.system.configaisearch.open'),
            "value": "1"
          }
        ]
      },
      {
        "key": "ai_search.provider",
        "name": "ai_search[provider]",
        "label": t('views.system.configaisearch.k79f09f'),
        "type": "text"
      },
      {
        "key": "ai_search.model",
        "name": "ai_search[model]",
        "label": t('views.system.configaisearch.k8000f1'),
        "type": "text"
      },
      {
        "key": "ai_search.response_language",
        "name": "ai_search[response_language]",
        "label": t('views.system.configaisearch.kc6a999'),
        "type": "select",
        "tip": t('views.system.configaisearch.ka02252'),
        "options": [
          {
            "label": t('views.system.configaisearch.k3aed2c'),
            "value": "auto"
          },
          {
            "label": t('views.system.configaisearch.ka7bac2'),
            "value": "zh"
          },
          {
            "label": "English",
            "value": "en"
          },
          {
            "label": t('views.system.configaisearch.k00110a'),
            "value": "ja"
          },
          {
            "label": "한국어",
            "value": "ko"
          },
          {
            "label": "Français",
            "value": "fr"
          },
          {
            "label": "Español",
            "value": "es"
          },
          {
            "label": "Deutsch",
            "value": "de"
          },
          {
            "label": "Português",
            "value": "pt"
          }
        ]
      },
      {
        "key": "ai_search.api_base",
        "name": "ai_search[api_base]",
        "label": t('views.system.configaisearch.apiAddress'),
        "type": "text"
      },
      {
        "key": "ai_search.api_key",
        "name": "ai_search[api_key]",
        "label": "API Key",
        "type": "text",
        "tip": t('views.system.configaisearch.k519483'),
        "secret": true
      },
      {
        "key": "ai_search.timeout",
        "name": "ai_search[timeout]",
        "label": t('views.system.configaisearch.k1815af'),
        "type": "text"
      },
      {
        "key": "ai_search.max_terms",
        "name": "ai_search[max_terms]",
        "label": t('views.system.configaisearch.kf37c60'),
        "type": "text"
      },
      {
        "key": "ai_search.min_query_len",
        "name": "ai_search[min_query_len]",
        "label": t('views.system.configaisearch.k2689dc'),
        "type": "text"
      },
      {
        "key": "ai_search.module.vod",
        "name": "ai_search[module][vod]",
        "label": t('views.system.configaisearch.ka66991'),
        "type": "radio",
        "options": [
          { "label": t('views.common.close'), "value": "0" },
          { "label": t('views.system.configaisearch.open'), "value": "1" }
        ]
      },
      {
        "key": "ai_search.module.art",
        "name": "ai_search[module][art]",
        "label": t('views.system.configaisearch.k318c6e'),
        "type": "radio",
        "options": [
          { "label": t('views.common.close'), "value": "0" },
          { "label": t('views.system.configaisearch.open'), "value": "1" }
        ]
      },
      {
        "key": "ai_search.module.manga",
        "name": "ai_search[module][manga]",
        "label": t('views.system.configaisearch.ke7e286'),
        "type": "radio",
        "options": [
          { "label": t('views.common.close'), "value": "0" },
          { "label": t('views.system.configaisearch.open'), "value": "1" }
        ]
      },
      {
        "key": "ai_search.module.topic",
        "name": "ai_search[module][topic]",
        "label": t('views.system.configaisearch.k7373bd'),
        "type": "radio",
        "options": [
          { "label": t('views.common.close'), "value": "0" },
          { "label": t('views.system.configaisearch.open'), "value": "1" }
        ]
      },
      {
        "key": "ai_search.module.actor",
        "name": "ai_search[module][actor]",
        "label": t('views.system.configaisearch.k6c2e4f'),
        "type": "radio",
        "options": [
          { "label": t('views.common.close'), "value": "0" },
          { "label": t('views.system.configaisearch.open'), "value": "1" }
        ]
      },
      {
        "key": "ai_search.module.role",
        "name": "ai_search[module][role]",
        "label": t('views.system.configaisearch.k3f785e'),
        "type": "radio",
        "options": [
          { "label": t('views.common.close'), "value": "0" },
          { "label": t('views.system.configaisearch.open'), "value": "1" }
        ]
      },
      {
        "key": "ai_search.module.website",
        "name": "ai_search[module][website]",
        "label": t('views.system.configaisearch.ka0b8ac'),
        "type": "radio",
        "options": [
          { "label": t('views.common.close'), "value": "0" },
          { "label": t('views.system.configaisearch.open'), "value": "1" }
        ]
      },
      {
        "key": "ai_search.external_enabled",
        "name": "ai_search[external_enabled]",
        "label": t('views.system.configaisearch.k857657'),
        "type": "radio",
        "options": [
          {
            "label": t('views.common.close'),
            "value": "0"
          },
          {
            "label": t('views.system.configaisearch.open'),
            "value": "1"
          }
        ]
      },
      {
        "key": "ai_search.external_max_links",
        "name": "ai_search[external_max_links]",
        "label": t('views.system.configaisearch.k110869'),
        "type": "text"
      },
      {
        "key": "ai_search.external_domains",
        "name": "ai_search[external_domains]",
        "label": t('views.system.configaisearch.k05de50'),
        "type": "text"
      },
      {
        "key": "ai_search.semantic_enabled",
        "name": "ai_search[semantic_enabled]",
        "label": t('views.system.configaisearch.k93f4d7'),
        "type": "radio",
        "options": [
          {
            "label": t('views.common.close'),
            "value": "0"
          },
          {
            "label": t('views.system.configaisearch.open'),
            "value": "1"
          }
        ]
      },
      {
        "key": "ai_search.embedding_model",
        "name": "ai_search[embedding_model]",
        "label": t('views.system.configaisearch.k092134'),
        "type": "text"
      },
      {
        "key": "ai_search.semantic_weight",
        "name": "ai_search[semantic_weight]",
        "label": t('views.system.configaisearch.k57e7c4'),
        "type": "text"
      },
      {
        "key": "ai_search.semantic_candidates",
        "name": "ai_search[semantic_candidates]",
        "label": t('views.system.configaisearch.ke956d9'),
        "type": "text"
      },
      {
        "key": "ai_search.rate_limit_enabled",
        "name": "ai_search[rate_limit_enabled]",
        "label": t('views.system.configaisearch.k64ad5a'),
        "type": "radio",
        "options": [
          {
            "label": t('views.common.close'),
            "value": "0"
          },
          {
            "label": t('views.system.configaisearch.open'),
            "value": "1"
          }
        ]
      },
      {
        "key": "ai_search.rate_limit_window",
        "name": "ai_search[rate_limit_window]",
        "label": t('views.system.configaisearch.k131ef2'),
        "type": "text"
      },
      {
        "key": "ai_search.rate_limit_max",
        "name": "ai_search[rate_limit_max]",
        "label": t('views.system.configaisearch.k1f3dd2'),
        "type": "text"
      },
      {
        "key": "ai_search.max_question_chars",
        "name": "ai_search[max_question_chars]",
        "label": t('views.system.configaisearch.k3c3415'),
        "type": "text"
      },
      {
        "key": "ai_search.require_login",
        "name": "ai_search[require_login]",
        "label": t('views.system.configaisearch.kc05eec'),
        "type": "radio",
        "options": [
          {
            "label": t('views.common.close'),
            "value": "0"
          },
          {
            "label": t('views.system.configaisearch.open'),
            "value": "1"
          }
        ]
      },
      {
        "key": "ai_search.anon_captcha_after",
        "name": "ai_search[anon_captcha_after]",
        "label": t('views.system.configaisearch.k943ba5'),
        "type": "text"
      },
      {
        "key": "ai_search.daily_budget",
        "name": "ai_search[daily_budget]",
        "label": t('views.system.configaisearch.k2347ee'),
        "type": "text"
      },
      {
        "key": "ai_search.llm_call_cap",
        "name": "ai_search[llm_call_cap]",
        "label": t('views.system.configaisearch.k342fd3'),
        "type": "text"
      },
      {
        "key": "ai_search.responses_enabled",
        "name": "ai_search[responses_enabled]",
        "label": t('views.system.configaisearch.responsesEnabled'),
        "tip": t('views.system.configaisearch.responsesEnabledTip'),
        "type": "radio",
        "options": [
          {
            "label": t('views.common.close'),
            "value": "0"
          },
          {
            "label": t('views.system.configaisearch.open'),
            "value": "1"
          }
        ]
      },
      {
        "key": "ai_search.circuit_fail_threshold",
        "name": "ai_search[circuit_fail_threshold]",
        "label": t('views.system.configaisearch.k8cba5c'),
        "type": "text"
      },
      {
        "key": "ai_search.circuit_hold_seconds",
        "name": "ai_search[circuit_hold_seconds]",
        "label": t('views.system.configaisearch.kf7ec00'),
        "type": "text"
      },
      {
        "key": "ai_search.debug_log",
        "name": "ai_search[debug_log]",
        "label": t('views.system.configaisearch.kc67a87'),
        "type": "radio",
        "options": [
          {
            "label": t('views.common.close'),
            "value": "0"
          },
          {
            "label": t('views.system.configaisearch.open'),
            "value": "1"
          }
        ]
      },
      {
        "key": "ai_search.external_sources.enabled",
        "name": "ai_search[external_sources][enabled]",
        "label": t('views.system.configaisearch.k311be5'),
        "type": "radio",
        "options": [
          { "label": t('views.common.close'), "value": "0" },
          { "label": t('views.system.configaisearch.open'), "value": "1" }
        ]
      },
      {
        "key": "ai_search.external_sources.use_live",
        "name": "ai_search[external_sources][use_live]",
        "label": t('views.system.configaisearch.k200790'),
        "type": "radio",
        "options": [
          { "label": t('views.common.close'), "value": "0" },
          { "label": t('views.system.configaisearch.open'), "value": "1" }
        ]
      },
      {
        "key": "ai_search.external_sources.use_cache",
        "name": "ai_search[external_sources][use_cache]",
        "label": t('views.system.configaisearch.ke88d03'),
        "type": "radio",
        "options": [
          { "label": t('views.common.close'), "value": "0" },
          { "label": t('views.system.configaisearch.open'), "value": "1" }
        ]
      },
      {
        "key": "ai_search.external_sources.cache_ttl",
        "name": "ai_search[external_sources][cache_ttl]",
        "label": t('views.system.configaisearch.kde6876'),
        "type": "text"
      },
      {
        "key": "ai_search.external_sources.merge_limit",
        "name": "ai_search[external_sources][merge_limit]",
        "label": t('views.system.configaisearch.kc05c12'),
        "type": "text"
      },
      {
        "key": "ai_search.external_sources.sync_interval",
        "name": "ai_search[external_sources][sync_interval]",
        "label": t('views.system.configaisearch.k0d57ed'),
        "type": "text"
      },
      {
        "key": "ai_search.external_sources.sources.tmdb.enabled",
        "name": "ai_search[external_sources][sources][tmdb][enabled]",
        "label": t('views.system.configaisearch.enableTmdb'),
        "type": "radio",
        "options": [
          { "label": t('views.common.close'), "value": "0" },
          { "label": t('views.system.configaisearch.open'), "value": "1" }
        ]
      },
      {
        "key": "ai_search.external_sources.sources.tmdb.language",
        "name": "ai_search[external_sources][sources][tmdb][language]",
        "label": t('views.system.configaisearch.tmdbLanguage'),
        "type": "text"
      },
      {
        "key": "ai_search.external_sources.sources.tmdb.region",
        "name": "ai_search[external_sources][sources][tmdb][region]",
        "label": t('views.system.configaisearch.kcf2e64'),
        "type": "text"
      },
      {
        "key": "ai_search.external_sources.sources.tmdb.base_url",
        "name": "ai_search[external_sources][sources][tmdb][base_url]",
        "label": t('views.system.configaisearch.tmdbApiAddress'),
        "type": "text"
      },
      {
        "key": "ai_search.external_sources.sources.tmdb.image_base_url",
        "name": "ai_search[external_sources][sources][tmdb][image_base_url]",
        "label": t('views.system.configaisearch.tmdbImageAddress'),
        "type": "text"
      },
      {
        "key": "ai_search.external_sources.sources.tmdb.api_key",
        "name": "ai_search[external_sources][sources][tmdb][api_key]",
        "label": "TMDB API Key",
        "type": "text",
        "tip": t('views.system.configaisearch.k519483'),
        "secret": true
      },
      {
        "key": "ai_search.external_sources.sources.douban.enabled",
        "name": "ai_search[external_sources][sources][douban][enabled]",
        "label": t('views.system.configaisearch.enableDouban'),
        "type": "radio",
        "options": [
          { "label": t('views.common.close'), "value": "0" },
          { "label": t('views.system.configaisearch.open'), "value": "1" }
        ]
      },
      {
        "key": "ai_search.external_sources.sources.douban.api_key",
        "name": "ai_search[external_sources][sources][douban][api_key]",
        "label": "Douban API Key",
        "type": "text",
        "tip": t('views.system.configaisearch.k519483'),
        "secret": true
      },
      {
        "key": "ai_search.external_sources.sources.douban.search_url",
        "name": "ai_search[external_sources][sources][douban][search_url]",
        "label": t('views.system.configaisearch.doubanSearchApi'),
        "type": "text"
      },
      {
        "key": "ai_search.external_sources.sources.douban.recent_url",
        "name": "ai_search[external_sources][sources][douban][recent_url]",
        "label": t('views.system.configaisearch.kbd2126'),
        "type": "text"
      },
      {
        "key": "ai_search.external_sources.sources.douban.referer",
        "name": "ai_search[external_sources][sources][douban][referer]",
        "label": "Douban Referer",
        "type": "text"
      },
      {
        "key": "ai_search.external_sources.sources.douban.user_agent",
        "name": "ai_search[external_sources][sources][douban][user_agent]",
        "label": "Douban User-Agent",
        "type": "text"
      },
      {
        "key": "ai_search.external_sources.sources.imdb.enabled",
        "name": "ai_search[external_sources][sources][imdb][enabled]",
        "label": t('views.system.configaisearch.enableImdb'),
        "type": "radio",
        "options": [
          { "label": t('views.common.close'), "value": "0" },
          { "label": t('views.system.configaisearch.open'), "value": "1" }
        ]
      },
      {
        "key": "ai_search.external_sources.sources.imdb.api_key",
        "name": "ai_search[external_sources][sources][imdb][api_key]",
        "label": "IMDb API Key",
        "type": "text",
        "tip": t('views.system.configaisearch.k519483'),
        "secret": true
      },
      {
        "key": "ai_search.external_sources.sources.imdb.search_url",
        "name": "ai_search[external_sources][sources][imdb][search_url]",
        "label": t('views.system.configaisearch.imdbSearchApi'),
        "type": "text"
      },
      {
        "key": "ai_search.external_sources.sources.imdb.recent_seed_query",
        "name": "ai_search[external_sources][sources][imdb][recent_seed_query]",
        "label": t('views.system.configaisearch.k0b8374'),
        "type": "text"
      },
      {
        "key": "ai_search.external_sources.sources.imdb.user_agent",
        "name": "ai_search[external_sources][sources][imdb][user_agent]",
        "label": "IMDb User-Agent",
        "type": "text"
      },
      {
        "key": "ai_search.anilist_enabled",
        "name": "ai_search[anilist_enabled]",
        "label": t('views.system.configaisearch.k65b4cf'),
        "type": "radio",
        "options": [
          { "label": t('views.common.close'), "value": "0" },
          { "label": t('views.system.configaisearch.open'), "value": "1" }
        ]
      },
      {
        "key": "ai_search.google_books_enabled",
        "name": "ai_search[google_books_enabled]",
        "label": t('views.system.configaisearch.enableGoogleBooks'),
        "type": "radio",
        "options": [
          { "label": t('views.common.close'), "value": "0" },
          { "label": t('views.system.configaisearch.open'), "value": "1" }
        ]
      },
      {
        "key": "ai_search.google_books_api_key",
        "name": "ai_search[google_books_api_key]",
        "label": "Google Books API Key",
        "type": "text",
        "tip": t('views.system.configaisearch.k519483'),
        "secret": true
      },
      {
        "key": "ai_search.catalog_per_source",
        "name": "ai_search[catalog_per_source]",
        "label": t('views.system.configaisearch.kfd7a6a'),
        "type": "text"
      }
    ]
  }
])

  const activeTab = ref(TABS.value[0]?.id || 'main')
  /**
   * 站外目录同步（`POST /admin/ai-search/sync`， / v10 `System::aisearchsync`）：
   * 为每个已启用数据源建/更新 `feed_recent` 任务并执行到期任务。`provider` 留空跑全部；
   * `ai_search.ext_enabled` 关闭时后端 422，按后端 message 提示。
   */
  const syncing = ref(false)
  const syncProvider = ref('')

  async function runSync() {
    syncing.value = true
    try {
      const body = syncProvider.value.trim() ? { provider: syncProvider.value.trim() } : undefined
      const data = (await adminAiSearchSync(body as never)) as unknown as { total?: number; success?: number; msg?: string }
      message.success(
        t('views.system.configaisearch.syncDone', {
          success: Number(data?.success) || 0,
          total: Number(data?.total) || 0,
        }) + (data?.msg ? ` · ${data.msg}` : ''),
      )
    } catch (e) {
      message.error(e instanceof ApiError ? e.message : t('views.common.operateFailed'))
    } finally {
      syncing.value = false
    }
  }

  const { loading, saving, config, pageTitle, load, save: saveForm } = useSystemConfigPage('system', 'configaisearch', {
    payloadRoot: 'ai_search',
  })

  const activeFields = computed(() => TABS.value.find((t) => t.id === activeTab.value)?.fields || TABS.value[0]?.fields || [])

  function setVal(key: string, value: unknown) {
    set(config.value, key, value)
  }

  const trustedProxies = ref('')
  const trustedProxiesLoaded = ref('')

  async function loadTrustedProxies() {
    const data = await fetchAdminConfigScope<{ trusted_proxies?: string }>('security')
    trustedProxies.value = String(data.trusted_proxies ?? '')
    trustedProxiesLoaded.value = trustedProxies.value
  }

  onMounted(() => {
    loadTrustedProxies().catch(() => undefined)
  })

  async function save() {
    const tab = TABS.value.find((t) => t.id === activeTab.value) || TABS.value[0]
    if (!tab) return
    if (trustedProxies.value.trim() !== trustedProxiesLoaded.value) {
      try {
        await saveAdminConfigScope('security', { trusted_proxies: trustedProxies.value.trim() })
        await loadTrustedProxies()
      } catch (e) {
        message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
        return
      }
    }
    await saveForm(tab.postPath, fieldsToPayload(config.value, tab.fields))
  }
</script>

<style lang="less" scoped>
  .mac-aisearch__toolbar {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
    margin-bottom: 14px;
  }

  .mac-aisearch__proxies {
    margin-top: 16px;
    max-width: 720px;
  }

  .mac-aisearch__hint {
    color: var(--mac-admin-muted, #64748b);
    font-size: 12px;
  }

  @import '@/styles/system-config-form.less';
</style>
