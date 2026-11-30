<template>
  <MacPageShell :title="pageTitle" :loading="loading" :saving="saving" wide @save="save" @reset="load">
    <div data-testid="configaicontent-sections">
      <a-alert
        type="info"
        show-icon
        class="mac-ai-cfg__tip"
        data-testid="configaicontent-model-tip"
        :message="$t('views.system.configaicontent.modelSectionIntro')"
      />
      <!-- 与主题配置 / 会员互动同款 fieldset；三份 scope 仍共用一张表单 -->
      <SystemConfigFields
        group-layout="layui-field"
        :sections="pageSections"
        :fields="allFields"
        :config="config"
        @update="setVal"
      />
      <div class="mac-ai-cfg__test" data-testid="configaicontent-test">
        <a-button :loading="testing" data-testid="ai-content-test-btn" @click="runTest">
          {{ $t('views.system.configaicontent.testConnection') }}
        </a-button>
        <span class="mac-ai-cfg__test-tip">{{ $t('views.system.configaicontent.testConnectionTip') }}</span>
        <a-alert
          v-if="testResult"
          class="mac-ai-cfg__test-result"
          show-icon
          data-testid="ai-content-test-result"
          :type="testResult.ok ? 'success' : 'error'"
          :message="testMessage"
        />
      </div>
    </div>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref, watch } from 'vue'
  import { message } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import SystemConfigFields from '@/components/mac/SystemConfigFields.vue'
  import type { ConfigField, ConfigSectionDef } from '@/composables/useConfigFieldHelpers'
  import {
    AI_CONTENT_LANGUAGES,
    AI_CONTENT_PROVIDERS,
    AI_CONTENT_SECRET_MASK,
    type AiContentModelOption,
    type AiContentTestResult,
    fetchAiContentConfig,
    fetchAiContentModels,
    isAiContentProvider,
    saveAiContentFromUi,
    testAiContentConnection,
    v11AiContentToUi,
  } from '@/api/aiContentConfig'
  import {
    AICONTENT_PLUGIN_SLUG,
    buildPluginConfigPayload,
    fetchPluginConfig,
    pluginConfigFields,
    pluginConfigForm,
    updatePluginConfig,
    validatePluginConfig,
  } from '@/api/plugin'
  import {
    AI_CONFIG_LIMITS,
    AI_CONTENT_LIMITS,
    AI_DRIVER_VALUES,
    AI_MEMBER_QUOTA_GROUP_PATTERN,
    AI_MEMBER_QUOTA_GROUPS_MAX,
    AI_SECRET_MASK,
    fetchAiConfig,
    isIntegerInRange,
    looksLikePrivateEndpoint,
    saveAiConfig,
  } from '@/api/aiConfig'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'SystemConfigaicontentPage' })

  const pageTitle = computed(() => t('views.system.configaicontent.pageTitle'))
  const loading = ref(false)
  const saving = ref(false)

  /** 标注模型的候选（随服务商切换重新拉取，） */
  const modelOptions = ref<AiContentModelOption[]>([])
  let modelsFor = ''

  async function loadModels(provider: unknown) {
    if (!isAiContentProvider(provider) || provider === modelsFor) return
    modelsFor = provider
    try {
      const items = await fetchAiContentModels(provider)
      if (modelsFor === provider) modelOptions.value = items
    } catch {
      if (modelsFor === provider) modelOptions.value = []
    }
  }

  const testing = ref(false)
  const testResult = ref<AiContentTestResult | null>(null)
  const testMessage = computed(() => {
    const r = testResult.value
    if (!r) return ''
    if (r.ok) return t('views.system.configaicontent.testOk', { driver: r.driver, model: r.model })
    return t('views.system.configaicontent.testFailed', {
      reason: t(`views.system.configaicontent.testReasons.${r.reason ?? 'connection_failed'}`),
    })
  })

  /**
   * 一、标注与建议（`config.ai_content`，16D）：开关、单批上限、撤销窗口。
   * 数值按项目口径走短文本（不用 a-input-number），范围写进 tip。
   */
  const aicontentPluginFieldDefs = pluginConfigFields(AICONTENT_PLUGIN_SLUG)

  /** 二、插件 `plugin.aicontent`（18C）：保存时自动入队缺失字段建议 */
  const pluginFields = computed<ConfigField[]>(() => [
    {
      key: 'plugin_enabled',
      name: 'plugin_enabled',
      testid: 'plugin-aicontent-enabled',
      label: t('views.system.configaicontent.pluginEnabled'),
      type: 'radio',
      options: [
        { label: t('views.common.close'), value: '0' },
        { label: t('views.system.configaicontent.open'), value: '1' },
      ],
    },
    {
      key: 'plugin_types',
      name: 'plugin_types',
      testid: 'plugin-aicontent-types',
      label: t('views.system.configaicontent.pluginTypes'),
      type: 'checkbox-group',
      tip: t('views.system.configaicontent.pluginTypesTip'),
      options: [
        { label: t('views.system.configaicontent.pluginTypeTitle'), value: 'title' },
        { label: t('views.system.configaicontent.pluginTypeSummary'), value: 'summary' },
        { label: t('views.system.configaicontent.pluginTypeTag'), value: 'tag' },
        { label: t('views.system.configaicontent.pluginTypeBody'), value: 'body' },
      ],
    },
  ])

  const contentFields = computed<ConfigField[]>(() => [
    {
      key: 'enabled',
      name: 'enabled',
      testid: 'ai-content-enabled',
      label: t('views.system.configaicontent.enableBatch'),
      type: 'radio',
      options: [
        { label: t('views.common.close'), value: '0' },
        { label: t('views.system.configaicontent.open'), value: '1' },
      ],
    },
    {
      key: 'use_ai_search_credentials',
      name: 'use_ai_search_credentials',
      testid: 'ai-content-use-ai-search',
      label: t('views.system.configaicontent.useAiSearchCreds'),
      type: 'radio',
      tip: t('views.system.configaicontent.useAiSearchCredsTip'),
      options: [
        { label: t('views.common.close'), value: '0' },
        { label: t('views.system.configaicontent.open'), value: '1' },
      ],
    },
    {
      key: 'content_provider',
      name: 'content_provider',
      testid: 'ai-content-provider',
      label: t('views.system.configaicontent.contentProvider'),
      type: 'select',
      options: AI_CONTENT_PROVIDERS.map((p) => ({
        label: `views.system.configaicontent.providers.${p}`,
        value: p,
      })),
      tip: t('views.system.configaicontent.contentProviderTip'),
    },
    {
      key: 'content_model',
      name: 'content_model',
      testid: 'ai-content-model',
      label: t('views.system.configaicontent.contentModel'),
      type: 'autocomplete',
      options: modelOptions.value.map((m) => ({ label: m.name, value: m.id })),
      tip: t('views.system.configaicontent.contentModelTip'),
    },
    {
      key: 'content_api_base',
      name: 'content_api_base',
      testid: 'ai-content-api-base',
      label: t('views.system.configaicontent.contentApiBase'),
      type: 'text',
    },
    {
      key: 'content_api_key',
      name: 'content_api_key',
      testid: 'ai-content-api-key',
      label: t('views.system.configaicontent.contentApiKey'),
      type: 'text',
      secret: true,
      tip: t('views.system.configaicontent.apiSecretTip'),
    },
    {
      key: 'content_timeout',
      name: 'content_timeout',
      testid: 'ai-content-timeout',
      label: t('views.system.configaicontent.contentTimeout'),
      type: 'text',
      tip: t('views.system.configaicontent.contentTimeoutTip'),
    },
    {
      key: 'content_max_tokens',
      name: 'content_max_tokens',
      testid: 'ai-content-max-tokens',
      label: t('views.system.configaicontent.contentMaxTokens'),
      type: 'text',
      tip: t('views.system.configaicontent.contentMaxTokensTip'),
    },
    {
      key: 'batch_size',
      name: 'batch_size',
      testid: 'ai-content-batch-size',
      label: t('views.system.configaicontent.batchSize'),
      type: 'text',
      tip: t('views.system.configaicontent.batchSizeTip'),
    },
    {
      key: 'auto_adopt_empty',
      name: 'auto_adopt_empty',
      testid: 'ai-content-auto-adopt',
      label: t('views.system.configaicontent.autoAdoptEmpty'),
      type: 'radio',
      tip: t('views.system.configaicontent.autoAdoptEmptyTip'),
      options: [
        { label: t('views.common.close'), value: '0' },
        { label: t('views.system.configaicontent.open'), value: '1' },
      ],
    },
    {
      key: 'revoke_window_minutes',
      name: 'revoke_window_minutes',
      testid: 'ai-content-revoke-window',
      label: t('views.system.configaicontent.revokeWindow'),
      type: 'text',
      tip: t('views.system.configaicontent.revokeWindowTip'),
    },
    {
      key: 'content_language',
      name: 'content_language',
      testid: 'ai-content-language',
      label: t('views.system.configaicontent.contentLanguage'),
      type: 'select',
      options: AI_CONTENT_LANGUAGES.map((l) => ({ label: `views.system.configaicontent.languages.${l}`, value: l })),
      tip: t('views.system.configaicontent.contentLanguageTip'),
    },
    ...(['video', 'article', 'topic'] as const).map(
      (kind): ConfigField => ({
        key: `content_prompt_${kind}`,
        name: `content_prompt_${kind}`,
        testid: `ai-content-prompt-${kind}`,
        label: t(`views.system.configaicontent.prompt_${kind}`),
        type: 'textarea',
        rows: 3,
        newRow: kind === 'video',
        tip: t(kind === 'video' ? 'views.system.configaicontent.promptVideoTip' : 'views.system.configaicontent.promptFallbackTip'),
      }),
    ),
  ])

  const pageSections = computed<ConfigSectionDef[]>(() => [
    {
      id: 'content',
      label: 'views.system.configaicontent.contentSection',
      keys: [
        'enabled',
        'use_ai_search_credentials',
        'content_provider',
        'content_model',
        'content_api_base',
        'content_api_key',
        'content_timeout',
        'content_max_tokens',
        'batch_size',
        'auto_adopt_empty',
        'revoke_window_minutes',
        'content_language',
        'content_prompt_video',
        'content_prompt_article',
        'content_prompt_topic',
      ],
    },
    {
      id: 'plugin',
      label: 'views.system.configaicontent.pluginSection',
      keys: ['plugin_enabled', 'plugin_types'],
    },
    {
      id: 'model_conn',
      label: 'views.system.configaicontent.sections.modelConn',
      keys: ['driver', 'endpoint', 'model', 'secret'],
    },
    {
      id: 'model_limits',
      label: 'views.system.configaicontent.sections.modelLimits',
      keys: [
        'timeout_seconds',
        'max_output_tokens',
        'daily_call_limit',
        'daily_spend_limit_cents',
        'cost_per_1k_output_tokens_cents',
      ],
    },
    {
      id: 'model_prompt',
      label: 'views.system.configaicontent.sections.modelPrompt',
      keys: ['prompt_version', 'prompt_template'],
    },
    {
      id: 'member_quota',
      label: 'views.system.configaicontent.sections.memberQuota',
      keys: ['member_quota_enabled', 'member_quota_daily', 'member_quota_groups'],
    },
    {
      id: 'member_image',
      label: 'views.system.configaicontent.sections.memberImage',
      keys: ['member_image_enabled', 'member_image_prompt_max', 'member_image_concurrency'],
    },
    {
      id: 'asr',
      label: 'views.system.configaicontent.sections.asr',
      keys: ['asr_endpoint', 'asr_model', 'asr_secret', 'asr_max_bytes', 'asr_max_seconds'],
    },
    {
      id: 'playlist',
      label: 'views.system.configaicontent.sections.playlist',
      keys: ['playlist_enabled', 'playlist_max_items', 'playlist_concurrency', 'playlist_vision_model'],
    },
  ])

  /** 三、模型服务（`config.ai`，16C）——11 键里的每一项都配上范围/口径提示 */
  const aiFields = computed<ConfigField[]>(() => [
    {
      key: 'driver',
      name: 'driver',
      testid: 'ai-driver',
      label: t('views.system.configaicontent.provider'),
      type: 'select',
      options: AI_DRIVER_VALUES.map((v) => ({ label: v, value: v })),
      tip: t('views.system.configaicontent.providerTip'),
    },
    {
      key: 'endpoint',
      name: 'endpoint',
      testid: 'ai-endpoint',
      label: t('views.system.configaicontent.apiAddress'),
      type: 'text',
      tip: t('views.system.configaicontent.apiAddressTip'),
      placeholder: 'https://api.example.com/v1',
    },
    {
      key: 'model',
      name: 'model',
      testid: 'ai-model',
      label: t('views.system.configaicontent.modelName'),
      type: 'text',
      tip: t('views.system.configaicontent.modelNameTip'),
      placeholder: 'gpt-4o-mini',
    },
    {
      key: 'secret',
      name: 'secret',
      testid: 'ai-secret',
      label: t('views.system.configaicontent.apiSecret'),
      type: 'text',
      secret: true,
      tip: t('views.system.configaicontent.apiSecretTip'),
      placeholder: t('views.system.configaicontent.apiSecretPlaceholder'),
    },
    {
      key: 'timeout_seconds',
      name: 'timeout_seconds',
      testid: 'ai-timeout',
      label: t('views.system.configaicontent.timeout'),
      type: 'text',
      tip: t('views.system.configaicontent.timeoutTip'),
    },
    {
      key: 'max_output_tokens',
      name: 'max_output_tokens',
      testid: 'ai-max-output-tokens',
      label: t('views.system.configaicontent.maxOutputTokens'),
      type: 'text',
      tip: t('views.system.configaicontent.maxOutputTokensTip'),
    },
    {
      key: 'daily_call_limit',
      name: 'daily_call_limit',
      testid: 'ai-daily-call-limit',
      label: t('views.system.configaicontent.dailyCallLimit'),
      type: 'text',
      tip: t('views.system.configaicontent.dailyCallLimitTip'),
    },
    {
      key: 'daily_spend_limit_cents',
      name: 'daily_spend_limit_cents',
      testid: 'ai-daily-spend-limit',
      label: t('views.system.configaicontent.dailySpendLimit'),
      type: 'text',
      tip: t('views.system.configaicontent.dailySpendLimitTip'),
    },
    {
      key: 'cost_per_1k_output_tokens_cents',
      name: 'cost_per_1k_output_tokens_cents',
      testid: 'ai-unit-cost',
      label: t('views.system.configaicontent.unitCost'),
      type: 'text',
      tip: t('views.system.configaicontent.unitCostTip'),
    },
    {
      key: 'prompt_version',
      name: 'prompt_version',
      testid: 'ai-prompt-version',
      label: t('views.system.configaicontent.promptVersion'),
      type: 'text',
      tip: t('views.system.configaicontent.promptVersionTip'),
    },
    {
      key: 'prompt_template',
      name: 'prompt_template',
      testid: 'ai-prompt-template',
      label: t('views.system.configaicontent.promptTemplate'),
      type: 'textarea',
      rows: 4,
      tip: t('views.system.configaicontent.promptTemplateTip'),
    },
    {
      key: 'member_quota_enabled',
      name: 'member_quota_enabled',
      testid: 'ai-member-quota-enabled',
      label: t('views.system.configaicontent.memberQuotaEnabled'),
      type: 'radio',
      options: [
        { label: t('views.common.close'), value: '0' },
        { label: t('views.system.configaicontent.open'), value: '1' },
      ],
      tip: t('views.system.configaicontent.memberQuotaEnabledTip'),
    },
    {
      key: 'member_quota_daily',
      name: 'member_quota_daily',
      testid: 'ai-member-quota-daily',
      label: t('views.system.configaicontent.memberQuotaDaily'),
      type: 'text',
      tip: t('views.system.configaicontent.memberQuotaDailyTip'),
    },
    {
      key: 'member_quota_groups',
      name: 'member_quota_groups',
      testid: 'ai-member-quota-groups',
      label: t('views.system.configaicontent.memberQuotaGroups'),
      type: 'textarea',
      rows: 3,
      tip: t('views.system.configaicontent.memberQuotaGroupsTip'),
      placeholder: '3:100',
    },
    {
      key: 'member_image_enabled',
      name: 'member_image_enabled',
      testid: 'ai-member-image-enabled',
      label: t('views.system.configaicontent.memberImageEnabled'),
      type: 'radio',
      options: [
        { label: t('views.common.close'), value: '0' },
        { label: t('views.system.configaicontent.open'), value: '1' },
      ],
      tip: t('views.system.configaicontent.memberImageEnabledTip'),
    },
    {
      key: 'member_image_prompt_max',
      name: 'member_image_prompt_max',
      testid: 'ai-member-image-prompt-max',
      label: t('views.system.configaicontent.memberImagePromptMax'),
      type: 'text',
      tip: t('views.system.configaicontent.memberImagePromptMaxTip'),
    },
    {
      key: 'member_image_concurrency',
      name: 'member_image_concurrency',
      testid: 'ai-member-image-concurrency',
      label: t('views.system.configaicontent.memberImageConcurrency'),
      type: 'text',
      tip: t('views.system.configaicontent.memberImageConcurrencyTip'),
    },
    {
      key: 'asr_endpoint',
      name: 'asr_endpoint',
      testid: 'ai-asr-endpoint',
      label: t('views.system.configaicontent.asrEndpoint'),
      type: 'text',
      tip: t('views.system.configaicontent.asrEndpointTip'),
      placeholder: 'https://api.openai.com/v1',
    },
    {
      key: 'asr_model',
      name: 'asr_model',
      testid: 'ai-asr-model',
      label: t('views.system.configaicontent.asrModel'),
      type: 'text',
      placeholder: 'whisper-1',
    },
    {
      key: 'asr_secret',
      name: 'asr_secret',
      testid: 'ai-asr-secret',
      label: t('views.system.configaicontent.asrSecret'),
      type: 'text',
      secret: true,
      tip: t('views.system.configaicontent.apiSecretTip'),
      placeholder: t('views.system.configaicontent.apiSecretPlaceholder'),
    },
    {
      key: 'asr_max_bytes',
      name: 'asr_max_bytes',
      testid: 'ai-asr-max-bytes',
      label: t('views.system.configaicontent.asrMaxBytes'),
      type: 'text',
      tip: t('views.system.configaicontent.asrMaxBytesTip'),
    },
    {
      key: 'asr_max_seconds',
      name: 'asr_max_seconds',
      testid: 'ai-asr-max-seconds',
      label: t('views.system.configaicontent.asrMaxSeconds'),
      type: 'text',
      tip: t('views.system.configaicontent.asrMaxSecondsTip'),
    },
    {
      key: 'playlist_enabled',
      name: 'playlist_enabled',
      testid: 'ai-playlist-enabled',
      label: t('views.system.configaicontent.playlistEnabled'),
      type: 'radio',
      options: [
        { label: t('views.common.close'), value: '0' },
        { label: t('views.system.configaicontent.open'), value: '1' },
      ],
      tip: t('views.system.configaicontent.playlistEnabledTip'),
    },
    {
      key: 'playlist_max_items',
      name: 'playlist_max_items',
      testid: 'ai-playlist-max-items',
      label: t('views.system.configaicontent.playlistMaxItems'),
      type: 'text',
      tip: t('views.system.configaicontent.playlistMaxItemsTip'),
    },
    {
      key: 'playlist_concurrency',
      name: 'playlist_concurrency',
      testid: 'ai-playlist-concurrency',
      label: t('views.system.configaicontent.playlistConcurrency'),
      type: 'text',
      tip: t('views.system.configaicontent.playlistConcurrencyTip'),
    },
    {
      key: 'playlist_vision_model',
      name: 'playlist_vision_model',
      testid: 'ai-playlist-vision-model',
      label: t('views.system.configaicontent.playlistVisionModel'),
      type: 'text',
      tip: t('views.system.configaicontent.playlistVisionModelTip'),
      placeholder: 'gpt-4o-mini',
    },
  ])

  const allFields = computed<ConfigField[]>(() => [
    ...contentFields.value,
    ...pluginFields.value,
    ...aiFields.value,
  ])

  const config = reactive<Record<string, unknown>>({})
  const loaded = ref<Record<string, unknown>>({})

  const AI_NUMERIC_KEYS = [
    'timeout_seconds',
    'max_output_tokens',
    'daily_call_limit',
    'daily_spend_limit_cents',
    'cost_per_1k_output_tokens_cents',
    'member_quota_daily',
    'member_image_prompt_max',
    'member_image_concurrency',
    'asr_max_bytes',
    'asr_max_seconds',
    'playlist_max_items',
    'playlist_concurrency',
  ]

  /** 每行一项 `<组 id>:<额度>`，空行忽略 */
  function quotaGroupLines(raw: unknown): string[] {
    return String(raw ?? '')
      .split(/\r?\n/)
      .map((line) => line.trim())
      .filter((line) => line !== '')
  }

  function setVal(key: string, value: unknown) {
    config[key] = value
  }

  watch(
    () => config.content_provider,
    (provider) => void loadModels(provider),
  )

  /** 测试连接用的是**已保存**的设置；标注区块有未保存改动时先提示保存 */
  async function runTest() {
    if (CONTENT_KEY_MAP.some(([uiKey]) => config[uiKey] !== loaded.value[uiKey])) {
      message.warning(t('views.system.configaicontent.testSaveFirst'))
      return
    }
    testing.value = true
    testResult.value = null
    try {
      testResult.value = await testAiContentConnection()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.system.configaicontent.testReasons.connection_failed'))
    } finally {
      testing.value = false
    }
  }

  function pluginFormFromUi(): Record<string, string | string[]> {
    return {
      enabled: String(config.plugin_enabled ?? '0'),
      types: Array.isArray(config.plugin_types) ? config.plugin_types.map(String) : [],
    }
  }

  function pluginFormFromLoaded(): Record<string, string | string[]> {
    return {
      enabled: String(loaded.value.plugin_enabled ?? '0'),
      types: Array.isArray(loaded.value.plugin_types) ? [...(loaded.value.plugin_types as string[])] : [],
    }
  }

  function pluginFormChanged(): boolean {
    const a = pluginFormFromUi()
    const b = pluginFormFromLoaded()
    if (a.enabled !== b.enabled) return true
    const ta = [...(a.types as string[])].sort().join(',')
    const tb = [...(b.types as string[])].sort().join(',')
    return ta !== tb
  }

  /** 快照当前表单（plugin_types 必须深拷贝，避免与 config 共享数组引用） */
  function snapshotConfig(): Record<string, unknown> {
    return {
      ...config,
      plugin_types: Array.isArray(config.plugin_types)
        ? [...(config.plugin_types as string[])]
        : [],
    }
  }

  /**
   * 主数据（ai_content + ai）先回填并放开 loading，再软载插件配置。
   * 三者 Promise.all 时，插件请求在 PHP 内置单线程下易被静态资源堵住，
   * a-spin 会一直盖住保存栏，表现为「点保存无 PUT」。
   */
  async function load() {
    loading.value = true
    try {
      const [content, ai] = await Promise.all([fetchAiContentConfig(), fetchAiConfig()])
      const contentUi = v11AiContentToUi(content)
      Object.assign(config, {
        enabled: contentUi.enabled,
        use_ai_search_credentials: contentUi.use_ai_search_credentials,
        content_provider: contentUi.provider,
        content_model: contentUi.model,
        content_api_base: contentUi.api_base,
        content_api_key: contentUi.api_key,
        content_timeout: contentUi.timeout,
        content_max_tokens: contentUi.max_tokens,
        batch_size: contentUi.batch_size,
        auto_adopt_empty: contentUi.auto_adopt_empty,
        revoke_window_minutes: contentUi.revoke_window_minutes,
        content_language: contentUi.language,
        content_prompt_video: contentUi.prompt_video,
        content_prompt_article: contentUi.prompt_article,
        content_prompt_topic: contentUi.prompt_topic,
        plugin_enabled: String(config.plugin_enabled ?? '0'),
        plugin_types: Array.isArray(config.plugin_types) ? config.plugin_types : [],
        driver: ai.driver,
        endpoint: ai.endpoint || '',
        model: ai.model || '',
        secret: ai.secret || '',
        timeout_seconds: String(ai.timeout_seconds),
        max_output_tokens: String(ai.max_output_tokens),
        daily_call_limit: String(ai.daily_call_limit),
        daily_spend_limit_cents: String(ai.daily_spend_limit_cents),
        cost_per_1k_output_tokens_cents: String(ai.cost_per_1k_output_tokens_cents),
        prompt_version: ai.prompt_version || '',
        prompt_template: ai.prompt_template || '',
        member_quota_enabled: ai.member_quota_enabled ? '1' : '0',
        member_quota_daily: String(ai.member_quota_daily ?? 0),
        member_quota_groups: (ai.member_quota_groups ?? []).join('\n'),
        member_image_enabled: ai.member_image_enabled ? '1' : '0',
        member_image_prompt_max: String(ai.member_image_prompt_max ?? 1000),
        member_image_concurrency: String(ai.member_image_concurrency ?? 2),
        asr_endpoint: ai.asr_endpoint || '',
        asr_model: ai.asr_model || '',
        asr_secret: ai.asr_secret || '',
        asr_max_bytes: String(ai.asr_max_bytes ?? 10485760),
        asr_max_seconds: String(ai.asr_max_seconds ?? 60),
        playlist_enabled: ai.playlist_enabled ? '1' : '0',
        playlist_max_items: String(ai.playlist_max_items ?? 20),
        playlist_concurrency: String(ai.playlist_concurrency ?? 1),
        playlist_vision_model: ai.playlist_vision_model || '',
      })
      loaded.value = snapshotConfig()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
      return
    } finally {
      loading.value = false
    }

    try {
      const pluginRaw = await fetchPluginConfig(AICONTENT_PLUGIN_SLUG)
      const pluginForm = pluginConfigForm(aicontentPluginFieldDefs, pluginRaw)
      config.plugin_enabled = pluginForm.enabled
      config.plugin_types = Array.isArray(pluginForm.types) ? [...pluginForm.types] : []
      // 只回写插件键到 baseline，避免覆盖用户已改的 content/ai 字段
      loaded.value = {
        ...loaded.value,
        plugin_enabled: config.plugin_enabled,
        plugin_types: [...(config.plugin_types as string[])],
      }
    } catch {
      // 插件未装/接口失败不挡主表单保存
    }
  }

  /**
   * 提交前自检：把「注定 422 的输入」挡在本地（后端仍是权威）。
   * 返回 null 表示通过；否则返回一条 i18n 提示（含字段名与规则）。
   * 只校验本次真正要提交的 scope，避免「只改 batch_size」被未改的 AI 端点拦住。
   */
  function validateForm(opts: {
    content: boolean
    ai: boolean
    plugin: boolean
  }): string | null {
    const labelOf = (key: string) => fieldsOf(key).label
    const numericLimits: Record<string, { min: number; max: number }> = {}
    if (opts.content) {
      for (const [key, limit] of Object.entries(AI_CONTENT_LIMITS)) {
        if ('min' in limit) numericLimits[key] = limit as { min: number; max: number }
      }
    }
    if (opts.ai) {
      for (const [key, limit] of Object.entries(AI_CONFIG_LIMITS)) {
        if ('min' in limit) numericLimits[key] = limit as { min: number; max: number }
      }
    }
    for (const [key, limit] of Object.entries(numericLimits)) {
      if (!(key in config)) continue
      if (!isIntegerInRange(config[key], limit.min, limit.max)) {
        return t('views.system.configaicontent.ruleInteger', {
          field: labelOf(key),
          min: limit.min,
          max: limit.max,
        })
      }
    }
    if (opts.ai) {
      for (const [key, limit] of Object.entries(AI_CONFIG_LIMITS)) {
        if (!('maxLength' in limit)) continue
        const max = (limit as { maxLength: number }).maxLength
        if ((key === 'secret' || key === 'asr_secret') && String(config[key] ?? '') === AI_SECRET_MASK) continue
        if (String(config[key] ?? '').length > max) {
          return t('views.system.configaicontent.ruleMaxLength', { field: labelOf(key), n: max })
        }
      }
      // 地址：本机/内网字面量提前拦（后端也会判，这里省一次往返）
      // 注意：**不校验「服务商/地址/模型非空」**——契约允许空值（空＝尚未配置），
      // 强行要求非空会把「只改超时」这类合法保存也挡掉；后果由段首说明负责解释。
      if (looksLikePrivateEndpoint(config.endpoint) || looksLikePrivateEndpoint(config.asr_endpoint)) {
        return t('views.system.configaicontent.rulePrivateEndpoint')
      }
      const groups = quotaGroupLines(config.member_quota_groups)
      if (groups.length > AI_MEMBER_QUOTA_GROUPS_MAX || groups.some((line) => !AI_MEMBER_QUOTA_GROUP_PATTERN.test(line))) {
        return t('views.system.configaicontent.ruleMemberQuotaGroups', { n: AI_MEMBER_QUOTA_GROUPS_MAX })
      }
    }
    if (opts.plugin) {
      const pluginErr = validatePluginConfig(aicontentPluginFieldDefs, pluginFormFromUi())
      if (pluginErr?.reason === 'emptyMulti') {
        return t('views.system.configaicontent.pluginEmptyMulti')
      }
    }
    return null
  }

  /** 按 key 找字段定义（校验提示里要报字段名） */
  function fieldsOf(key: string): ConfigField {
    const all = [...contentFields.value, ...pluginFields.value, ...aiFields.value]
    return all.find((f) => f.key === key) ?? { key, type: 'text', name: key, label: key }
  }

  /** 标注与建议区块：页面键 → `ai_content` 契约键 */
  const CONTENT_KEY_MAP: Array<[string, string]> = [
    ['enabled', 'enabled'],
    ['use_ai_search_credentials', 'use_ai_search_credentials'],
    ['content_provider', 'provider'],
    ['content_model', 'model'],
    ['content_api_base', 'api_base'],
    ['content_api_key', 'api_key'],
    ['content_timeout', 'timeout'],
    ['content_max_tokens', 'max_tokens'],
    ['batch_size', 'batch_size'],
    ['auto_adopt_empty', 'auto_adopt_empty'],
    ['revoke_window_minutes', 'revoke_window_minutes'],
    ['content_language', 'language'],
    ['content_prompt_video', 'prompt_video'],
    ['content_prompt_article', 'prompt_article'],
    ['content_prompt_topic', 'prompt_topic'],
  ]

  /** 只提交改动过的键；密钥未改动（或仍是掩码占位）时不进 patch */
  async function save() {
    const contentUi: Record<string, unknown> = {}
    for (const [uiKey, apiKey] of CONTENT_KEY_MAP) {
      if (config[uiKey] !== loaded.value[uiKey]) contentUi[apiKey] = config[uiKey]
    }
    // 掩码原样不算改动
    if (
      'api_key' in contentUi &&
      String(contentUi.api_key) === AI_CONTENT_SECRET_MASK
    ) {
      delete contentUi.api_key
    }

    const aiPatch: Record<string, unknown> = {}
    for (const key of ['driver', 'endpoint', 'model', 'prompt_version', 'prompt_template', 'asr_endpoint', 'asr_model', 'playlist_vision_model']) {
      if (config[key] !== loaded.value[key]) aiPatch[key] = String(config[key] ?? '')
    }
    for (const key of AI_NUMERIC_KEYS) {
      if (config[key] !== loaded.value[key]) aiPatch[key] = Number(config[key])
    }
    if (config.member_quota_enabled !== loaded.value.member_quota_enabled) {
      aiPatch.member_quota_enabled = config.member_quota_enabled === '1'
    }
    if (config.member_image_enabled !== loaded.value.member_image_enabled) {
      aiPatch.member_image_enabled = config.member_image_enabled === '1'
    }
    if (config.playlist_enabled !== loaded.value.playlist_enabled) {
      aiPatch.playlist_enabled = config.playlist_enabled === '1'
    }
    const asrSecret = String(config.asr_secret ?? '')
    if (asrSecret !== loaded.value.asr_secret && asrSecret !== AI_SECRET_MASK) {
      aiPatch.asr_secret = asrSecret
    }
    if (config.member_quota_groups !== loaded.value.member_quota_groups) {
      aiPatch.member_quota_groups = quotaGroupLines(config.member_quota_groups)
    }
    const secret = String(config.secret ?? '')
    if (secret !== loaded.value.secret && secret !== '' && secret !== AI_SECRET_MASK) {
      aiPatch.secret = secret
    }

    const pluginChanged = pluginFormChanged()

    if (!Object.keys(contentUi).length && !Object.keys(aiPatch).length && !pluginChanged) {
      message.info(t('views.system.configaicontent.noChange'))
      return
    }
    const invalid = validateForm({
      content: Object.keys(contentUi).length > 0,
      ai: Object.keys(aiPatch).length > 0,
      plugin: pluginChanged,
    })
    if (invalid) {
      message.warning(invalid)
      return
    }
    saving.value = true
    try {
      const tasks: Promise<unknown>[] = []
      if (Object.keys(contentUi).length) tasks.push(saveAiContentFromUi(contentUi))
      if (Object.keys(aiPatch).length) tasks.push(saveAiConfig(aiPatch as never))
      if (pluginChanged) {
        tasks.push(
          updatePluginConfig(
            AICONTENT_PLUGIN_SLUG,
            buildPluginConfigPayload(aicontentPluginFieldDefs, pluginFormFromUi()),
          ),
        )
      }
      await Promise.all(tasks)
      message.success(t('components.configFields.saveSuccess'))
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('components.configFields.saveFailed'))
    } finally {
      saving.value = false
    }
  }

  onMounted(load)
</script>

<style lang="less" scoped>
  @import '@/styles/system-config-form.less';

  .mac-ai-cfg__tip {
    margin-bottom: 16px;
  }

  .mac-ai-cfg__test {
    margin: 8px 0 16px;
  }

  .mac-ai-cfg__test-tip {
    margin-left: 12px;
    color: rgba(0, 0, 0, 0.45);
  }

  .mac-ai-cfg__test-result {
    margin-top: 12px;
  }
</style>
