<template>
  <MacPageShell :title="pageTitle" :loading="loading" :saving="saving" wide @save="save" @reset="load">
    <SystemConfigFields :fields="ASSISTANT_FIELDS" :config="config" @update="setVal" />
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed } from 'vue'
  import { set } from 'lodash-es'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import SystemConfigFields from '@/components/mac/SystemConfigFields.vue'
  import { fieldsToPayload, type ConfigField } from '@/composables/useConfigFieldHelpers'
  import { useSystemConfigPage } from '@/composables/useSystemConfigPage'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'SystemConfigassistantPage' })

  const onOff = computed(() => [
    { label: t('views.common.close'), value: '0' },
    { label: t('views.system.configassistant.open'), value: '1' },
  ])

  /** 对齐 v10 view_new/system/configassistant.html；数据落 `admin_assistant` scope */
  const ASSISTANT_FIELDS = computed<ConfigField[]>(() => [
    {
      key: 'admin_assistant.enabled',
      name: 'admin_assistant[enabled]',
      testid: 'cfg-admin-assistant-enabled',
      label: t('views.system.configassistant.k3f1eb8'),
      type: 'radio',
      options: onOff.value,
    },
    {
      key: 'admin_assistant.access_scope',
      name: 'admin_assistant[access_scope]',
      testid: 'cfg-admin-assistant-access-scope',
      label: t('views.system.configassistant.k185de6'),
      type: 'radio',
      options: [
        { label: t('views.system.configassistant.allAdmin'), value: 'all' },
        { label: t('views.system.configassistant.k548b88'), value: 'super' },
      ],
      tip: t('views.system.configassistant.ka24584'),
    },
    {
      key: 'admin_assistant.use_ai_search_credentials',
      name: 'admin_assistant[use_ai_search_credentials]',
      testid: 'cfg-admin-assistant-use-ai-search',
      label: t('views.system.configassistant.k7b0dda'),
      type: 'radio',
      options: onOff.value,
      tip: t('views.system.configassistant.k05ff88'),
    },
    {
      key: 'admin_assistant.provider',
      name: 'admin_assistant[provider]',
      testid: 'cfg-admin-assistant-provider',
      label: t('views.system.configassistant.kb67d50'),
      type: 'text',
    },
    {
      key: 'admin_assistant.model',
      name: 'admin_assistant[model]',
      testid: 'cfg-admin-assistant-model',
      label: t('views.system.configassistant.ka49868'),
      type: 'text',
    },
    {
      key: 'admin_assistant.api_base',
      name: 'admin_assistant[api_base]',
      testid: 'cfg-admin-assistant-api-base',
      label: t('views.system.configassistant.k187830'),
      type: 'text',
    },
    {
      key: 'admin_assistant.api_key',
      name: 'admin_assistant[api_key]',
      testid: 'cfg-admin-assistant-api-key',
      label: t('views.system.configassistant.k795d11'),
      type: 'text',
      secret: true,
      tip: t('views.system.configassistant.k519483'),
    },
    {
      key: 'admin_assistant.timeout',
      name: 'admin_assistant[timeout]',
      testid: 'cfg-admin-assistant-timeout',
      label: t('views.system.configassistant.ke53ef4'),
      type: 'text',
    },
    {
      key: 'admin_assistant.max_tokens',
      name: 'admin_assistant[max_tokens]',
      testid: 'cfg-admin-assistant-max-tokens',
      label: t('views.system.configassistant.k981417'),
      type: 'text',
    },
    {
      key: 'admin_assistant.rate_per_minute',
      name: 'admin_assistant[rate_per_minute]',
      testid: 'cfg-admin-assistant-rate',
      label: t('views.system.configassistant.k28c92d'),
      type: 'text',
    },
    {
      key: 'admin_assistant.retrieve_chunks',
      name: 'admin_assistant[retrieve_chunks]',
      testid: 'cfg-admin-assistant-chunks',
      label: t('views.system.configassistant.k98204d'),
      type: 'text',
    },
    {
      key: 'admin_assistant.include_env_snapshot',
      name: 'admin_assistant[include_env_snapshot]',
      testid: 'cfg-admin-assistant-env-snap',
      label: t('views.system.configassistant.k6fdc7b'),
      type: 'radio',
      options: onOff.value,
      tip: t('views.system.configassistant.kcd066e'),
    },
  ])

  const { loading, saving, config, pageTitle, load, save: saveForm } = useSystemConfigPage(
    'system',
    'configassistant',
    { payloadRoot: 'admin_assistant' },
  )

  function setVal(key: string, value: unknown) {
    set(config.value, key, value)
  }

  async function save() {
    await saveForm('system/configassistant', fieldsToPayload(config.value, ASSISTANT_FIELDS.value))
  }
</script>

<style lang="less" scoped>
  @import '@/styles/system-config-form.less';
</style>
