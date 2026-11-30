<template>
  <MacPageShell :title="pageTitle" :loading="loading" :saving="saving" wide @save="save" @reset="load">
    <SystemConfigFields :fields="USER_ACCESS_FIELDS" :config="config" @update="setVal" />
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

  defineOptions({ name: 'SystemConfiguseraccessPage' })

  /**
   * 对齐 v10 view_new/system/configuseraccess.html（开关用 radio）。
   * 后两项为 v10 隐藏键，v11 契约仍暴露，后台一并可配。
   * 数据落在 `monitor` scope（非独立 user_access）。
   */
  const USER_ACCESS_FIELDS = computed<ConfigField[]>(() => [
    {
      key: 'user_access.user_access_log_enabled',
      name: 'user_access[user_access_log_enabled]',
      testid: 'cfg-user-access-log-enabled',
      label: t('views.system.configuseraccess.recordVisitLog'),
      type: 'radio',
      tip: t('views.system.configuseraccess.k008d03'),
      options: [
        { label: t('views.common.close'), value: '0' },
        { label: t('views.system.configuseraccess.open'), value: '1' },
      ],
    },
    {
      key: 'user_access.user_access_throttle_min',
      name: 'user_access[user_access_throttle_min]',
      testid: 'cfg-user-access-throttle-min',
      label: t('views.system.configuseraccess.k1311f1'),
      type: 'text',
      tip: t('views.system.configuseraccess.k83f49a'),
    },
    {
      key: 'user_access.retain_user_access_days',
      name: 'user_access[retain_user_access_days]',
      testid: 'cfg-retain-user-access-days',
      label: t('views.system.configuseraccess.kaaf116'),
      type: 'text',
      tip: t('views.system.configuseraccess.k2ddf83'),
    },
    {
      key: 'user_access.user_access_anonymize_days',
      name: 'user_access[user_access_anonymize_days]',
      testid: 'cfg-user-access-anonymize-days',
      label: t('views.system.configuseraccess.k8324ac'),
      type: 'text',
      tip: t('views.system.configuseraccess.k6f0e30'),
    },
    {
      key: 'user_access.user_access_fail_ip_window',
      name: 'user_access[user_access_fail_ip_window]',
      testid: 'cfg-user-access-fail-ip-window',
      label: t('views.system.configuseraccess.failIpWindow'),
      type: 'text',
      tip: t('views.system.configuseraccess.failIpWindowTip'),
    },
    {
      key: 'user_access.user_access_fail_ip_cap',
      name: 'user_access[user_access_fail_ip_cap]',
      testid: 'cfg-user-access-fail-ip-cap',
      label: t('views.system.configuseraccess.failIpCap'),
      type: 'text',
      tip: t('views.system.configuseraccess.failIpCapTip'),
    },
  ])

  const { loading, saving, config, pageTitle, load, save: saveForm } = useSystemConfigPage(
    'system',
    'configuseraccess',
    { payloadRoot: 'user_access' },
  )

  function setVal(key: string, value: unknown) {
    set(config.value, key, value)
  }

  async function save() {
    await saveForm('system/configuseraccess', fieldsToPayload(config.value, USER_ACCESS_FIELDS.value))
  }
</script>

<style lang="less" scoped>
  @import '@/styles/system-config-form.less';
</style>
