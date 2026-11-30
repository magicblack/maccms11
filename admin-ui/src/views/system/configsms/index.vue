<template>
  <MacPageShell
    :title="pageTitle"
    :loading="loading"
    :saving="saving"
    wide
    v-model:primary-tab="activeTab"
    :primary-tabs="primaryTabs"
    @save="save"
    @reset="load"
  >
    <a-alert
      v-if="activeTab === 'sms_base'"
      type="info"
      show-icon
      class="mac-sys-form__banner"
      :message="$t('views.system.configsms.k625a2c')"
    />
    <SystemConfigFields v-if="activeTab !== 'sms_test'" :fields="activeFields" :config="form" @update="setVal" />

    <template v-else>
      <a-form layout="vertical" class="mac-sys-form" data-testid="sms-test-form">
        <a-form-item :label="$t('views.system.configsms.kfe6118')">
          <a-input
            v-model:value="testTo"
            style="width: 240px"
            :placeholder="$t('views.system.configsms.phonePlaceholder')"
            data-testid="sms-test-to"
          />
        </a-form-item>
        <a-form-item :label="$t('views.system.configsms.templateCode')">
          <a-input
            v-model:value="testTemplate"
            style="width: 240px"
            :placeholder="$t('views.system.configsms.k51b483')"
            data-testid="sms-test-template"
          />
        </a-form-item>
        <a-form-item :label="$t('views.system.configsms.kdc8e7c')">
          <a-input
            v-model:value="testParams"
            style="width: 360px"
            :placeholder="$t('views.system.configsms.paramsPlaceholder')"
            data-testid="sms-test-params"
          />
        </a-form-item>
        <a-form-item>
          <a-button type="primary" :loading="testing" data-testid="sms-test-btn" @click="runTest">
            {{ $t('views.system.configsms.k8a598a') }}
          </a-button>
        </a-form-item>
      </a-form>

      <a-alert
        v-if="testResult"
        :type="testResult.type"
        show-icon
        :message="testResult.text"
        data-testid="sms-test-result"
      />
    </template>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref, watch } from 'vue'
  import { message } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import SystemConfigFields from '@/components/mac/SystemConfigFields.vue'
  import type { ConfigField } from '@/composables/useConfigFieldHelpers'
  import {
    SMS_DRIVER_OPTIONS,
    SMS_FIELDS,
    SMS_TEST_REASON_LABEL,
    fetchSmsConfig,
    isValidSmsPhone,
    parseSmsTemplateParams,
    saveSmsConfig,
    smsTestErrorMessage,
    testSmsConnection,
  } from '@/api/smsConfig'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'SystemConfigsmsPage' })

  const pageTitle = computed(() => t('views.system.configsms.kd190b4'))
  const activeTab = ref('sms_base')
  const loading = ref(false)
  const saving = ref(false)
  const form = reactive<Record<string, string>>({})
  const loaded = ref<Record<string, string>>({})

  const primaryTabs = computed(() => [
    { id: 'sms_base', label: t('views.system.configsms.ke2ab6f') },
    { id: 'sms_limit', label: t('views.system.configsms.k34b026') },
    { id: 'sms_test', label: t('views.system.configsms.kf957c7') },
  ])

  const BASE_KEYS = ['driver', 'access_key_id', 'access_key_secret', 'app_id', 'tencent_v5_appkey', 'sign_name', 'template_code_register', 'template_code_bind', 'template_code_find_password']

  const testing = ref(false)
  const testTo = ref('')
  const testTemplate = ref('')
  const testParams = ref('')
  const testResult = ref<{ type: 'success' | 'error'; text: string } | null>(null)

  /** 数值走短文本（口径），select/secret 交给同一套渲染器 */
  const defs = computed(() => SMS_FIELDS.filter((f) => (activeTab.value === 'sms_base' ? BASE_KEYS.includes(f.key) : f.key.startsWith('verify_code_') || f.key === 'hourly_limit')))

  const activeFields = computed<ConfigField[]>(() =>
    defs.value.map((def) => {
      const base = { key: def.key, name: def.key, label: def.label, tip: def.tip, testid: def.testid }
      if (def.kind === 'select') return { ...base, type: 'select', options: SMS_DRIVER_OPTIONS }
      if (def.kind === 'secret') return { ...base, type: 'text', secret: true }
      // 数值走短文本（口径：不用 a-input-number），取值范围写在 tip 里
      if (def.kind === 'number') return { ...base, type: 'text' }
      return { ...base, type: 'text' }
    }),
  )

  function setVal(key: string, value: unknown) {
    form[key] = String(value ?? '')
  }

  async function load() {
    loading.value = true
    try {
      const cfg = await fetchSmsConfig()
      Object.keys(form).forEach((k) => delete form[k])
      Object.assign(form, cfg)
      loaded.value = { ...cfg }
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  /** 只提交改动过的键：密钥没动就不进 patch，不会被写成星号 */
  async function save() {
    const patch: Record<string, string> = {}
    for (const key of Object.keys(form)) {
      if (form[key] !== loaded.value[key]) patch[key] = form[key]
    }
    if (!Object.keys(patch).length) {
      message.info(t('views.system.configsms.k2a9b22'))
      return
    }
    saving.value = true
    try {
      const cfg = await saveSmsConfig(patch)
      Object.keys(form).forEach((k) => delete form[k])
      Object.assign(form, cfg)
      loaded.value = { ...cfg }
      message.success(t('views.common.saveSuccess'))
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
    } finally {
      saving.value = false
    }
  }

  onMounted(load)

  /** 进测试页签时默认带上注册模板编号，站长也可以改成别的已报备模板 */
  watch(activeTab, (tab) => {
    if (tab === 'sms_test' && !testTemplate.value) {
      testTemplate.value = form.template_code_register || ''
    }
  })

  async function runTest() {
    const to = testTo.value.trim()
    if (!to) {
      message.warning(t('views.system.configsms.k65a9a8'))
      return
    }
    if (!isValidSmsPhone(to)) {
      message.warning(t('views.system.configsms.keb994d'))
      return
    }
    const templateCode = testTemplate.value.trim()
    if (!templateCode) {
      message.warning(t('views.system.configsms.kccf9cd'))
      return
    }

    testing.value = true
    testResult.value = null
    try {
      const res = await testSmsConnection(to, templateCode, parseSmsTemplateParams(testParams.value))
      const label = SMS_TEST_REASON_LABEL[res.reason] || t('views.system.configsms.testUnPass')
      testResult.value = res.ok
        ? { type: 'success', text: t('views.system.configsms.smsTestSent', { reason: label }) }
        : { type: 'error', text: t('views.system.configsms.testNotPassReason', { reason: label }) }
    } catch (e) {
      testResult.value = { type: 'error', text: smsTestErrorMessage(e) }
    } finally {
      testing.value = false
    }
  }
</script>

<style lang="less" scoped>
  @import '@/styles/system-config-form.less';

  .mac-sys-form__banner {
    margin-bottom: 16px;
  }
</style>
