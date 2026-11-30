<template>
  <MacPageShell
    :title="$t('views.system.config.websiteParam')"
    :description="$t('views.system.config.kb81e9b')"
    :icon="SettingOutlined"
    :loading="loading"
    :saving="saving"
    wide
    v-model:primary-tab="activeTab"
    :primary-tabs="primaryTabs"
    :sections="[]"
    @save="save"
    @reset="load"
  >
    <MacFormPanel
      v-if="activeTab === 'config_seo'"
      v-model="seoInnerTab"
      :toolbar-label="$t('views.system.config.k98bc00')"
      :tabs="seoTabItems"
      :aria-label="$t('views.system.config.k98bc00')"
    >
      <SystemSeoFields
        v-if="activeSeoModule"
        :prefix="`seo.${activeSeoModule.key}`"
        :config="config"
        :module-label="activeSeoModule.label"
        :route="activeSeoModule.route"
        @update="setVal"
      />
      <SystemConfigFields
        v-else-if="seoInnerTab === 'seo_tpl'"
        :fields="SEO_TEMPLATE_FIELDS"
        :config="config"
        :section-title="$t('views.system.config.pageTemplate')"
        :section-intro="$t('views.system.config.seoTplIntro')"
        @update="setVal"
      />
      <SystemSitemapPanel
        v-else-if="seoInnerTab === 'seo_sitemap'"
        :config="config"
        @update="setVal"
      />
    </MacFormPanel>
    <template v-else>
      <a-alert
        v-if="activeTab === 'config_3'"
        type="info"
        show-icon
        class="mac-sys-form__tab-alert"
        :message="$t('views.system.config.k4a0c41')"
      />
      <a-alert
        v-else-if="activeTab === 'config_urlrule'"
        type="info"
        show-icon
        class="mac-sys-form__tab-alert"
        :message="$t('views.system.config.urlRuleEffectTip')"
      />
      <SystemConfigFields
        :fields="visibleFields"
        :config="config"
        :meta="meta"
        :sections="activeFieldSections"
        :group-layout="activeGroupLayout"
        :disabled="!tabSaveEnabled"
        @update="setVal"
        @reload="reloadAfterSiteImage"
      />
      <SystemPageCachePurge v-if="activeTab === 'config_pagecache'" />
    </template>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, ref, watch } from 'vue'
  import { useRoute } from 'vue-router'
  import { set } from 'lodash-es'
  import { SettingOutlined } from '@ant-design/icons-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import MacFormPanel from '@/components/mac/MacFormPanel.vue'
  import SystemConfigFields from '@/components/mac/SystemConfigFields.vue'
  import SystemSeoFields from '@/components/mac/SystemSeoFields.vue'
  import SystemPageCachePurge from './components/SystemPageCachePurge.vue'
  import SystemSitemapPanel from './components/SystemSitemapPanel.vue'
  import {
    CONFIG_BASIC_SECTIONS,
    CONFIG2_SECTIONS,
    CONFIG3_SECTIONS,
    CONFIG_PAGE_TABS,
    PAGE_CACHE_SECTIONS,
    SEO_MODULES,
    SEO_TEMPLATE_FIELDS,
    URL_RULE_SECTIONS,
    configTabById,
    fieldsToPayload,
    seoExtFields,
    seoTabFields,
    type ConfigSectionDef,
  } from '@/composables/useConfigFieldHelpers'
  import { useSystemConfigPage } from '@/composables/useSystemConfigPage'
  import { PUBLISH_GROUP_ID_RE, validPublishGroupCount } from '@/utils/publishGroups'
  import { fetchLegacyConfig, saveLegacyConfig, type V11LegacyConfig } from '@/api/legacyConfig'
  import { fetchUrlRuleScope, saveUrlRulePatch } from '@/api/urlRule'
  import { fetchAdminConfigScope, saveAdminConfigScope } from '@/api/adminScopedConfig'
  import { fetchSeoExtForUi, saveSeoExtFromUi } from '@/api/sitemap'
  import {
    fetchTemplateConfig,
    templateItemsToSelectOptions,
    saveTemplateConfig,
    siteUiToTemplatePatch,
    templateConfigToSiteUi,
  } from '@/api/templateConfig'
  import { fetchTemplates } from '@/api/templateActive'
  import { message } from 'ant-design-vue'
  import { useI18n } from '@/hooks/useI18n'
  import {
    emptyWebsiteParamBaselines,
    loadWebsiteParamScopes,
    reloadWebsiteParamScopes,
    saveWebsiteParamScopes,
    type WebsiteParamScopeBaselines,
  } from '@/api/websiteParamBindings'

  const { t } = useI18n()

  defineOptions({ name: 'SystemConfigPage' })

  const seoModules = SEO_MODULES
  const seoInnerTab = ref('vod')
  const seoTabItems = computed(() => [
    ...seoModules.map((mod) => ({ id: mod.key, label: t(mod.label) })),
    { id: 'seo_tpl', label: t('views.system.config.pageTemplate') },
    { id: 'seo_sitemap', label: t('views.system.config.ka8f9a6') },
  ])
  const activeSeoModule = computed(() => seoModules.find((mod) => mod.key === seoInnerTab.value))
  const route = useRoute()

  function resolveTabFromQuery(): string {
    const tab = route.query.tab
    const allowed = [...CONFIG_PAGE_TABS.map((item) => item.id), 'config_seo']
    if (tab === 'config_4') return 'config_1'
    if (typeof tab === 'string' && allowed.includes(tab)) return tab
    return CONFIG_PAGE_TABS[0]?.id || 'config_1'
  }

  const activeTab = ref(resolveTabFromQuery())

  const { loading, saving, config, meta, load: loadBase, save: saveForm } = useSystemConfigPage('system', 'config', {
    autoLoad: false,
  })

  /** `GET /admin/config/template` 快照，用于差量保存 */
  const templateLoaded = ref<Record<string, string>>({})

  async function loadTemplateGlobals() {
    const tpl = await fetchTemplateConfig()
    const ui = templateConfigToSiteUi(tpl)
    const site = { ...((config.value.site as Record<string, unknown>) || {}), ...ui }
    set(config.value, 'site', site)
    templateLoaded.value = { ...ui }
    let templates = tpl.available_templates?.length
      ? templateItemsToSelectOptions(tpl.available_templates)
      : []
    if (!templates.length) {
      try {
        templates = templateItemsToSelectOptions(await fetchTemplates())
      } catch {
        /* 无 template.read 时依赖 available_templates */
      }
    }
    meta.value = { ...(meta.value || {}), templates }
  }

  const scopeBaselines = ref<WebsiteParamScopeBaselines>(emptyWebsiteParamBaselines())

  async function loadScopeBindings() {
    await loadWebsiteParamScopes(config.value as Record<string, unknown>, scopeBaselines.value)
  }

  /**
   * ：`loadBase()`（含每次 `saveForm()` 之后的重载）整份替换 `config`，其它 scope 叠加上去的键（模板目录、
   * search/security 等、legacy、页面缓存、URL 规则、SEO 扩展）随之丢失，而各自的 `*Loaded` 基线还是旧值——下一次保存
   * 就把空串当成「改动」提交（模板 `html_dir: ""` → 422）。所以每次整份重载之后都把这些叠加重新拉一遍。
   */
  async function reapplyOverlays() {
    await Promise.all([
      loadTemplateGlobals().catch(() => {
        /* template scope 不可用时保留占位，模板区块仍可展示但无选项 */
      }),
      loadScopeBindings().catch(() => {
        /* 单 scope 不可用时保留占位 */
      }),
      loadLegacyGlobals().catch(() => undefined),
      loadLegacyRewrite().catch(() => undefined),
      loadPageCache().catch(() => undefined),
      loadUrlRule().catch(() => undefined),
      loadSeoExtIntoConfig().catch(() => undefined),
    ])
  }

  async function load() {
    await loadBase()
    await reapplyOverlays()
  }

  const primaryTabs = computed(() => [
    ...CONFIG_PAGE_TABS.map((tab) => ({ id: tab.id, label: t(tab.label) })),
    { id: 'config_seo', label: t('views.system.config.seoConfig') },
  ])

  watch(
    () => route.query.tab,
    () => {
      activeTab.value = resolveTabFromQuery()
    },
  )

  // URL 规则走独立 scope，进页就预填；切到该 tab 时再拉一次，避免别处改过之后显示旧值
  watch(activeTab, (tab) => {
    if (tab === 'config_urlrule') {
      loadUrlRule().catch(() => undefined)
      loadLegacyRewrite().catch(() => undefined)
    }
    if (tab === 'config_pagecache') loadPageCache().catch(() => undefined)
    if (tab === 'config_2') loadLegacyGlobals().catch(() => undefined)
  })

  /** legacy scope 的两个全局键（v10 伪静态），config_2 tab 保存时随改动提交 */
  const legacyLoaded = ref<Record<string, string>>({})

  async function loadLegacyGlobals() {
    const cfg = await fetchLegacyConfig()
    const row: Record<string, string> = { pathinfo_depr: String(cfg.pathinfo_depr ?? '/'), url_html_suffix: String(cfg.url_html_suffix ?? '') }
    set(config.value, 'legacy', { ...((config.value.legacy as Record<string, unknown>) || {}), ...row })
    legacyLoaded.value = { ...legacyLoaded.value, ...row }
  }

  /**
   * ：URL 规则 tab 的 v10 伪静态规则与静态路径（`legacy` scope）。开关为 `'1'/'0'`，规则与静态路径一行一条。
   * 规则改动先于 `url_rule` 保存：服务端据此重新派生 `url_rule` 模板，保存后两组都重拉。
   */
  const LEGACY_REWRITE_KEYS = ['rewrite_route_status', 'rewrite_suffix_hide', 'rewrite_routes'] as const

  async function loadLegacyRewrite() {
    const cfg = await fetchLegacyConfig()
    const row: Record<string, string> = {
      rewrite_route_status: cfg.rewrite_route_status ? '1' : '0',
      rewrite_suffix_hide: cfg.rewrite_suffix_hide ? '1' : '0',
      rewrite_routes: (cfg.rewrite_routes ?? []).join('\n'),
      static_paths: (cfg.static_paths ?? []).join('\n'),
      static_page_sp: String(cfg.static_page_sp ?? '_'),
      static_suffix: String(cfg.static_suffix ?? 'html'),
    }
    set(config.value, 'legacy', { ...((config.value.legacy as Record<string, unknown>) || {}), ...row })
    legacyLoaded.value = { ...legacyLoaded.value, ...row }
  }

  function legacyRewritePatch(): Partial<V11LegacyConfig> {
    const cur = (config.value.legacy || {}) as Record<string, string>
    const patch: Partial<V11LegacyConfig> = {}
    for (const k of LEGACY_REWRITE_KEYS) {
      const value = String(cur[k] ?? '')
      if (value === (legacyLoaded.value[k] ?? '')) continue
      if (k === 'rewrite_routes') {
        patch.rewrite_routes = value.split('\n').map((line) => line.trim()).filter(Boolean)
      } else {
        patch[k] = value === '1'
      }
    }
    return patch
  }

  // 先整份拉 site 等基础数据，再叠加各 scope；各 scope 读不到就留空，保存只提交改动键，不会误覆盖
  onMounted(() => {
    load().catch(() => undefined)
  })

  async function loadSeoExtIntoConfig() {
    const ext = await fetchSeoExtForUi()
    set(config.value, 'seo', { ...((config.value.seo as Record<string, unknown>) || {}), ...ext })
  }

  const visibleFields = computed(() => {
    const tab = configTabById(activeTab.value) || CONFIG_PAGE_TABS[0]
    return tab.fields
  })

  /** 基本设置 / 性能优化 / 预留参数 / 页面缓存 / URL 规则：layui-field 分组 */
  const activeFieldSections = computed((): ConfigSectionDef[] | undefined => {
    if (activeTab.value === 'config_1') return CONFIG_BASIC_SECTIONS
    if (activeTab.value === 'config_2') return CONFIG2_SECTIONS
    if (activeTab.value === 'config_3') return CONFIG3_SECTIONS
    if (activeTab.value === 'config_pagecache') return PAGE_CACHE_SECTIONS
    if (activeTab.value === 'config_urlrule') return URL_RULE_SECTIONS
    return undefined
  })

  const LAYUI_FIELD_TABS = new Set([
    'config_1',
    'config_2',
    'config_3',
    'config_pagecache',
    'config_urlrule',
  ])

  const activeGroupLayout = computed((): 'default' | 'layui-field' =>
    LAYUI_FIELD_TABS.has(activeTab.value) ? 'layui-field' : 'default',
  )

  /** 站点图片/轮播直接调专用端点，成功后重拉 site scope 回显 */
  function reloadAfterSiteImage() {
    load().catch(() => undefined)
  }

  /** 支持保存的 tab；其余 tab 只读展示。 */
  const SAVED_TAB_IDS = new Set([
    'config_1',
    'config_2',
    'config_3',
    'config_seo',
    'config_pagecache',
    'config_urlrule',
    'config_publish',
    // #87-D：AI SEO / AI 封面已接 v11 scope，允许保存
    'config_aiseo',
    'config_aicover',
  ])
  /** 未入 SAVED 的 tab 禁止编辑，避免「能改不能存」。 */
  const tabSaveEnabled = computed(() => SAVED_TAB_IDS.has(activeTab.value))

  function setVal(key: string, value: unknown) {
    set(config.value, key, value)
  }

  /**
   * 页面缓存（`page_cache` scope）+ 预热（`static` scope 的 18U 键）。
   * 两个 scope 一次保存各提交自己的改动键；预热块自身直接调预热端点。
   */
  const cacheLoaded = ref<Record<string, string>>({})
  const staticLoaded = ref<Record<string, string>>({})

  /**
   * scope 值 → 表单值：**布尔转 `'1'/'0'`**（单选选项就是这两个值，用 `String(true)`
   * 会得到 `'true'` 导致回显选不中），数组转逗号串（多选控件按逗号串绑定）。
   */
  function toStrRow(data: Record<string, unknown>): Record<string, string> {
    const row: Record<string, string> = {}
    for (const [k, v] of Object.entries(data)) {
      if (typeof v === 'boolean') row[k] = v ? '1' : '0'
      else if (Array.isArray(v)) row[k] = v.join(',')
      else row[k] = v === null || v === undefined ? '' : String(v)
    }
    return row
  }

  async function loadPageCache() {
    const [cache, statics] = await Promise.all([
      fetchAdminConfigScope<Record<string, unknown>>('page_cache'),
      fetchAdminConfigScope<Record<string, unknown>>('static'),
    ])
    const cacheUi = toStrRow(cache)
    const staticUi = toStrRow(statics)
    set(config.value, 'page_cache', { ...cacheUi })
    set(config.value, 'static', { ...staticUi })
    cacheLoaded.value = { ...cacheUi }
    staticLoaded.value = { ...staticUi }
    // 预热块要按 `static.force_refresh_default` 给默认值
    meta.value = { ...(meta.value || {}), staticForceRefreshDefault: statics.force_refresh_default === true }
  }

  /** 只提交改动键；布尔/数组/数值按 scope 类型转换 */
  function scopePatch(
    scopeKey: 'page_cache' | 'static',
    loaded: Record<string, string>,
    boolKeys: string[],
    intKeys: string[],
    listKeys: string[] = [],
  ): Record<string, unknown> {
    const current = (config.value as Record<string, unknown>)[scopeKey] as Record<string, string> | undefined
    const patch: Record<string, unknown> = {}
    if (!current) return patch
    for (const [k, v] of Object.entries(current)) {
      if (String(v ?? '') === (loaded[k] ?? '')) continue
      if (listKeys.includes(k)) patch[k] = String(v ?? '').split(',').map((x) => x.trim()).filter(Boolean)
      else if (boolKeys.includes(k)) patch[k] = String(v) === '1'
      else if (intKeys.includes(k)) patch[k] = Number(v)
      else patch[k] = String(v ?? '')
    }
    return patch
  }

  async function saveCacheScopes() {
    const cachePatch = scopePatch(
      'page_cache',
      cacheLoaded.value,
      ['enabled', 'disable_for_authenticated', 'core_enabled'],
      ['ttl_home', 'ttl_detail', 'ttl_category', 'data_ttl_seconds'],
    )
    const staticPatch = scopePatch(
      'static',
      staticLoaded.value,
      ['enabled', 'force_refresh_default', 'warm_all_langs'],
      ['default_limit_detail'],
      ['page_types'],
    )
    if (!Object.keys(cachePatch).length && !Object.keys(staticPatch).length) {
      message.info(t('views.system.configanalytics.noChange'))
      return
    }
    if (Object.keys(cachePatch).length) await saveAdminConfigScope('page_cache', cachePatch)
    if (Object.keys(staticPatch).length) await saveAdminConfigScope('static', staticPatch)
    await loadPageCache()
    message.success(t('components.configFields.saveSuccess'))
  }

  /**
   * URL 规则（`url_rule` scope）：字段名与 scope 键一一对应（`url_rule.vod` →
   * 键 `vod`），局部更新只提交改动键。RW-5 起保存会真实改前台路由（见 tab 提示）。
   */
  const urlRuleLoaded = ref<Record<string, string>>({})

  async function loadUrlRule() {
    const data = await fetchUrlRuleScope()
    const row = toStrRow(data as Record<string, unknown>)
    set(config.value, 'url_rule', { ...row })
    urlRuleLoaded.value = { ...row }
  }

  function urlRulePatch(): Record<string, unknown> {
    const current = (config.value as Record<string, unknown>).url_rule as Record<string, string> | undefined
    const patch: Record<string, unknown> = {}
    if (!current) return patch
    const intKeys = ['encode_len']
    const modeKeys = ['vod_id_mode', 'art_id_mode', 'manga_id_mode', 'actor_id_mode', 'role_id_mode', 'topic_id_mode', 'website_id_mode', 'live_id_mode', 'type_id_mode']
    for (const [k, v] of Object.entries(current)) {
      const before = urlRuleLoaded.value[k] ?? ''
      if (String(v ?? '') === before) continue
      // 模板类清空为空串服务端会 422，跳过以保持原值
      if (String(v ?? '').trim() === '' && !modeKeys.includes(k) && !intKeys.includes(k)) continue
      if (intKeys.includes(k)) patch[k] = Number(v)
      else if (modeKeys.includes(k)) patch[k] = Number(v)
      else patch[k] = String(v ?? '').trim()
    }
    return patch
  }

  /** 返回第一个格式非法的域名组 id（合法即返回空串） */
  function publishGroupIdError(groups: unknown): string {
    const list = Array.isArray(groups) ? (groups as { id?: unknown }[]) : []
    for (const g of list) {
      const id = String(g?.id ?? '').trim()
      if (id && !PUBLISH_GROUP_ID_RE.test(id)) return id
    }
    return ''
  }

  async function save() {
    if (!SAVED_TAB_IDS.has(activeTab.value)) {
      message.warning(t('views.system.config.kfa68d7'))
      return
    }
    if (activeTab.value === 'config_pagecache') {
      await saveCacheScopes()
      return
    }
    if (activeTab.value === 'config_urlrule') {
      const legacyPatch = legacyRewritePatch()
      const patch = urlRulePatch()
      if (!Object.keys(patch).length && !Object.keys(legacyPatch).length) {
        message.info(t('views.system.configanalytics.noChange'))
        return
      }
      if (Object.keys(legacyPatch).length) await saveLegacyConfig(legacyPatch)
      await saveUrlRulePatch(patch)
      await Promise.all([loadUrlRule(), loadLegacyRewrite()])
      message.success(t('components.configFields.saveSuccess'))
      return
    }
    if (activeTab.value === 'config_seo') {
      const extPayload = fieldsToPayload(config.value, seoExtFields())
      await saveSeoExtFromUi(extPayload)
      await loadSeoExtIntoConfig()
      await saveForm('system/config', fieldsToPayload(config.value, seoTabFields()), { afterLoad: reapplyOverlays })
      return
    }
    if (activeTab.value === 'config_2') {
      const cur = (config.value.legacy || {}) as Record<string, string>
      const legacyPatch: Record<string, unknown> = {}
      for (const k of ['pathinfo_depr', 'url_html_suffix']) {
        if (String(cur[k] ?? '') !== (legacyLoaded.value[k] ?? '')) legacyPatch[k] = String(cur[k] ?? '')
      }
      const tab = configTabById('config_2')!
      const formPayload = fieldsToPayload(config.value, tab.fields)
      saving.value = true
      try {
        const scopeSaved = await saveWebsiteParamScopes(
          config.value as Record<string, unknown>,
          scopeBaselines.value,
          'config_2',
        )
        if (Object.keys(legacyPatch).length) {
          await saveLegacyConfig(legacyPatch)
          await loadLegacyGlobals()
        }
        if (scopeSaved) {
          await reloadWebsiteParamScopes(config.value as Record<string, unknown>, scopeBaselines.value)
        }
        if (formPayload.app) {
          await saveForm(tab.postPath, formPayload, { afterLoad: reapplyOverlays })
        }
        message.success(t('components.configFields.saveSuccess'))
      } catch (e) {
        message.error(e instanceof Error ? e.message : t('components.configFields.saveFailed'))
      } finally {
        saving.value = false
      }
      return
    }
    if (activeTab.value === 'config_3') {
      const tab = configTabById('config_3')!
      const payload = fieldsToPayload(config.value, tab.fields)
      saving.value = true
      try {
        const scopeSaved = await saveWebsiteParamScopes(
          config.value as Record<string, unknown>,
          scopeBaselines.value,
          'config_3',
        )
        if (scopeSaved) {
          await reloadWebsiteParamScopes(config.value as Record<string, unknown>, scopeBaselines.value)
        }
        await saveForm(tab.postPath, payload, { afterLoad: reapplyOverlays })
      } catch (e) {
        message.error(e instanceof Error ? e.message : t('components.configFields.saveFailed'))
      } finally {
        saving.value = false
      }
      return
    }
    if (activeTab.value === 'config_publish') {
      // 开关打开时必须至少有一组有效域名（后端也会 422，这里先给可读提示）
      const site = (config.value.site || {}) as Record<string, unknown>
      if (String(site.publish_status) === '1' && validPublishGroupCount(site.publish_groups_ui) === 0) {
        message.warning(t('components.configFields.publishGroupsRequired'))
        return
      }
      const badId = publishGroupIdError(site.publish_groups_ui)
      if (badId) {
        message.warning(t('components.configFields.publishGroupIdInvalid', { id: badId }))
        return
      }
    }
    const tab = configTabById(activeTab.value) || CONFIG_PAGE_TABS[0]
    if (activeTab.value === 'config_1') {
      saving.value = true
      try {
        const scopeSaved = await saveWebsiteParamScopes(
          config.value as Record<string, unknown>,
          scopeBaselines.value,
          'config_1',
        )
        if (scopeSaved) {
          await reloadWebsiteParamScopes(config.value as Record<string, unknown>, scopeBaselines.value)
        }
        const site = (config.value.site || {}) as Record<string, unknown>
        const tplPatch = siteUiToTemplatePatch(site, templateLoaded.value)
        if (Object.keys(tplPatch).length) {
          await saveTemplateConfig(tplPatch)
          await loadTemplateGlobals()
        }
        await saveForm(tab.postPath, fieldsToPayload(config.value, tab.fields), {
          afterLoad: reapplyOverlays,
        })
      } catch (e) {
        message.error(e instanceof Error ? e.message : t('components.configFields.saveFailed'))
      } finally {
        saving.value = false
      }
      return
    }
    await saveForm(tab.postPath, fieldsToPayload(config.value, tab.fields), {
      afterLoad: reapplyOverlays,
    })
  }
</script>

<style lang="less" scoped>
  .mac-sys-form__tab-alert {
    margin-bottom: 12px;
  }
</style>
