<template>
  <MacPageShell :title="pageTitle" :loading="loading" :saving="saving" wide @save="save" @reset="load">
    <SystemConfigFields :fields="fields" :config="form" @update="setVal" />
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import { message } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import SystemConfigFields from '@/components/mac/SystemConfigFields.vue'
  import type { ConfigField } from '@/composables/useConfigFieldHelpers'
  import {
    fetchAdminConfigScope,
    linesToList,
    listToLines,
    saveAdminConfigScope,
    type V11AnalyticsConfig,
  } from '@/api/adminScopedConfig'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'SystemConfiganalyticsPage' })

  const pageTitle = computed(() => t('common.macAdmin.configanalytics'))
  const loading = ref(false)
  const saving = ref(false)

  const onOff = computed(() => [
    { label: t('views.common.close'), value: '0' },
    { label: t('views.common.open'), value: '1' },
  ])

  const fields = computed<ConfigField[]>(() => [
    {
      key: 'events_whitelist',
      name: 'events_whitelist',
      testid: 'analytics-events-whitelist',
      label: t('views.system.configanalytics.eventsWhitelist'),
      type: 'radio',
      options: onOff.value,
      tip: t('views.system.configanalytics.eventsWhitelistTip'),
    },
    {
      key: 'eventsText',
      name: 'events',
      testid: 'analytics-events',
      label: t('views.system.configanalytics.events'),
      type: 'textarea',
      rows: 4,
      tip: t('views.system.configanalytics.eventsTip'),
    },
    {
      key: 'eventPropKeysText',
      name: 'event_prop_keys',
      testid: 'analytics-event-prop-keys',
      label: t('views.system.configanalytics.eventPropKeys'),
      type: 'textarea',
      rows: 4,
      tip: t('views.system.configanalytics.eventPropKeysTip'),
    },
    {
      key: 'event_props_max_bytes',
      name: 'event_props_max_bytes',
      testid: 'analytics-event-props-max-bytes',
      label: t('views.system.configanalytics.eventPropsMaxBytes'),
      type: 'text',
    },
    {
      key: 'batch_max_items',
      name: 'batch_max_items',
      testid: 'analytics-batch-max-items',
      label: t('views.system.configanalytics.batchMaxItems'),
      type: 'text',
    },
    {
      key: 'batch_max_bytes',
      name: 'batch_max_bytes',
      testid: 'analytics-batch-max-bytes',
      label: t('views.system.configanalytics.batchMaxBytes'),
      type: 'text',
    },
    {
      key: 'rate_window_sec',
      name: 'rate_window_sec',
      testid: 'analytics-rate-window-sec',
      label: t('views.system.configanalytics.rateWindowSec'),
      type: 'text',
    },
    {
      key: 'rate_limit_ip',
      name: 'rate_limit_ip',
      testid: 'analytics-rate-limit-ip',
      label: t('views.system.configanalytics.rateLimitIp'),
      type: 'text',
    },
    {
      key: 'rate_limit_visitor',
      name: 'rate_limit_visitor',
      testid: 'analytics-rate-limit-visitor',
      label: t('views.system.configanalytics.rateLimitVisitor'),
      type: 'text',
    },
    {
      key: 'global_rate_max',
      name: 'global_rate_max',
      testid: 'analytics-global-rate-max',
      label: t('views.system.configanalytics.globalRateMax'),
      type: 'text',
      tip: t('views.system.configanalytics.globalRateMaxTip'),
    },
    {
      key: 'global_rate_window_sec',
      name: 'global_rate_window_sec',
      testid: 'analytics-global-rate-window-sec',
      label: t('views.system.configanalytics.globalRateWindowSec'),
      type: 'text',
    },
    {
      key: 'server_track',
      name: 'server_track',
      testid: 'analytics-server-track',
      label: t('views.system.configanalytics.serverTrack'),
      type: 'radio',
      options: onOff.value,
      tip: t('views.system.configanalytics.serverTrackTip'),
    },
    {
      key: 'track_region',
      name: 'track_region',
      testid: 'analytics-track-region',
      label: t('views.system.configanalytics.trackRegion'),
      type: 'radio',
      options: onOff.value,
      tip: t('views.system.configanalytics.trackRegionTip'),
    },
  ])

  const form = reactive<Record<string, unknown>>({})
  const loaded = ref<Record<string, unknown>>({})

  function setVal(key: string, value: unknown) {
    form[key] = value
  }

  function toUi(data: V11AnalyticsConfig) {
    return {
      eventsText: listToLines(data.events),
      eventPropKeysText: listToLines(data.event_prop_keys),
      event_props_max_bytes: String(data.event_props_max_bytes),
      batch_max_items: String(data.batch_max_items),
      batch_max_bytes: String(data.batch_max_bytes),
      rate_window_sec: String(data.rate_window_sec),
      rate_limit_ip: String(data.rate_limit_ip),
      rate_limit_visitor: String(data.rate_limit_visitor),
      global_rate_max: String(data.global_rate_max),
      global_rate_window_sec: String(data.global_rate_window_sec),
      server_track: data.server_track ? '1' : '0',
      track_region: data.track_region ? '1' : '0',
      events_whitelist: data.events_whitelist ? '1' : '0',
    }
  }

  function toPatch(current: Record<string, unknown>, baseline: Record<string, unknown>): Partial<V11AnalyticsConfig> {
    const patch: Partial<V11AnalyticsConfig> = {}
    if (current.eventsText !== baseline.eventsText) patch.events = linesToList(String(current.eventsText || ''))
    if (current.eventPropKeysText !== baseline.eventPropKeysText) {
      patch.event_prop_keys = linesToList(String(current.eventPropKeysText || ''))
    }
    for (const key of [
      'event_props_max_bytes',
      'batch_max_items',
      'batch_max_bytes',
      'rate_window_sec',
      'rate_limit_ip',
      'rate_limit_visitor',
      'global_rate_max',
      'global_rate_window_sec',
    ] as const) {
      if (current[key] !== baseline[key]) patch[key] = Number(current[key])
    }
    for (const key of ['server_track', 'track_region', 'events_whitelist'] as const) {
      if (current[key] !== baseline[key]) patch[key] = String(current[key]) === '1'
    }
    return patch
  }

  async function load() {
    loading.value = true
    try {
      const data = await fetchAdminConfigScope<V11AnalyticsConfig>('analytics')
      Object.assign(form, toUi(data))
      loaded.value = { ...form }
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  async function save() {
    const patch = toPatch(form, loaded.value)
    if (!Object.keys(patch).length) {
      message.info(t('views.system.configanalytics.noChange'))
      return
    }
    saving.value = true
    try {
      await saveAdminConfigScope('analytics', patch)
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
</style>
