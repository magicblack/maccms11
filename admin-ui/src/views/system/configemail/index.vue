<template>
  <MacPageShell
    :title="pageTitle"
    :loading="loading"
    :saving="saving"
    wide
    :primary-tabs="primaryTabs"
    v-model:primary-tab="activeTab"
    @save="save"
    @reset="load"
  >
    <template #headerExtra>
      <a-button data-testid="mail-log-open-btn" @click="logOpen = true">{{ $t('views.system.configemail.k292a9c') }}</a-button>
    </template>

    <template v-if="activeTab === 'mail_base'">
      <a-alert
        type="info"
        show-icon
        class="mac-sys-form__banner"
        :message="$t('views.system.configemail.k6da0b5')"
      />
      <a-form layout="vertical" class="mac-sys-form" data-testid="mail-config-form">
        <a-form-item :label="$t('views.system.configemail.k5914ea')">
          <a-select
            v-model:value="form.driver"
            :options="MAIL_DRIVER_OPTIONS"
            style="width: 240px"
            data-testid="mail-config-driver"
          />
        </a-form-item>
        <a-form-item :label="$t('views.system.configemail.k599417')">
          <a-input v-model:value="form.host" style="width: 360px" data-testid="mail-config-host" />
        </a-form-item>
        <a-form-item :label="$t('views.system.configemail.kc76cfe')">
          <a-input
            v-model:value="form.port"
            style="width: 160px"
            data-testid="mail-config-port"
            placeholder="1–65535"
          />
        </a-form-item>
        <a-form-item :label="$t('views.system.configemail.k1de6a7')">
          <a-radio-group
            v-model:value="form.encryption"
            :options="MAIL_ENCRYPTION_OPTIONS"
            data-testid="mail-config-encryption"
          />
        </a-form-item>
        <a-form-item :label="$t('views.system.configemail.account')">
          <a-input v-model:value="form.username" style="width: 360px" data-testid="mail-config-username" />
        </a-form-item>
        <a-form-item :label="$t('views.system.configemail.password')">
          <a-input-password
            v-model:value="form.password"
            style="width: 360px"
            data-testid="mail-config-password"
            :placeholder="$t('views.system.configemail.k4dd672')"
          />
        </a-form-item>
        <a-form-item :label="$t('views.system.configemail.k82d7cf')">
          <a-input
            v-model:value="form.from_address"
            style="width: 360px"
            data-testid="mail-config-from-address"
          />
        </a-form-item>
        <a-form-item :label="$t('views.system.configemail.k046e4a')">
          <a-input v-model:value="form.from_name" style="width: 240px" data-testid="mail-config-from-name" />
        </a-form-item>
      </a-form>
    </template>

    <template v-else-if="activeTab === 'mail_verify'">
      <a-alert
        type="info"
        show-icon
        class="mac-sys-form__banner"
        :message="$t('views.system.configemail.kdaaf01')"
      />
      <a-form layout="vertical" class="mac-sys-form" data-testid="mail-verify-form">
        <a-form-item :label="$t('views.system.configemail.k039550')">
          <a-input
            v-model:value="form.verify_code_ttl_seconds"
            style="width: 160px"
            placeholder="60–3600"
          />
        </a-form-item>
        <a-form-item :label="$t('views.system.configemail.k190df8')">
          <a-input
            v-model:value="form.verify_code_max_attempts"
            style="width: 160px"
          />
        </a-form-item>
        <a-form-item :label="$t('views.system.configemail.k6d26bf')">
          <a-input
            v-model:value="form.verify_code_rate_max"
            style="width: 160px"
          />
        </a-form-item>
        <a-form-item :label="$t('views.system.configemail.k9a8bf2')">
          <a-input
            v-model:value="form.verify_code_rate_window"
            style="width: 160px"
          />
        </a-form-item>
        <a-form-item :label="$t('views.system.configemail.kbbbf6f')">
          <a-input
            v-model:value="form.hourly_limit"
            style="width: 160px"
          />
        </a-form-item>
        <a-form-item :label="$t('views.system.configemail.kc97e84')">
          <a-input
            v-model:value="form.test_rate_max"
            style="width: 160px"
          />
        </a-form-item>
        <a-form-item :label="$t('views.system.configemail.ke503a2')">
          <a-input
            v-model:value="form.test_rate_window"
            style="width: 160px"
          />
        </a-form-item>
      </a-form>
    </template>

    <template v-else-if="activeTab === 'mail_template'">
      <a-alert
        type="info"
        show-icon
        class="mac-sys-form__banner"
        :message="$t('views.system.configemail.k27477d')"
      />
      <a-form layout="vertical" class="mac-sys-form" data-testid="mail-template-form">
        <a-form-item :label="$t('views.system.configemail.customTemplate')">
          <a-radio-group
            v-model:value="templateOverride"
            data-testid="mail-template-override"
            :options="[
              { label: $t('views.system.configemail.off'), value: '0' },
              { label: $t('views.system.configemail.open'), value: '1' },
            ]"
          />
        </a-form-item>
        <a-divider orientation="left">{{ $t('views.system.configemail.k3d32ad') }}</a-divider>
        <a-form-item :label="$t('views.system.configemail.title')">
          <a-input v-model:value="form.template_verify_register_subject" />
        </a-form-item>
        <a-form-item :label="$t('views.system.configemail.body')">
          <a-textarea v-model:value="form.template_verify_register_body" :rows="4" />
        </a-form-item>
        <a-divider orientation="left">{{ $t('views.system.configemail.kab978c') }}</a-divider>
        <a-form-item :label="$t('views.system.configemail.title')">
          <a-input v-model:value="form.template_verify_find_password_subject" />
        </a-form-item>
        <a-form-item :label="$t('views.system.configemail.body')">
          <a-textarea v-model:value="form.template_verify_find_password_body" :rows="4" />
        </a-form-item>
        <a-divider orientation="left">{{ $t('views.system.configemail.bindEmailTemplate') }}</a-divider>
        <a-form-item :label="$t('views.system.configemail.title')">
          <a-input v-model:value="form.template_verify_bind_subject" data-testid="mail-template-bind-subject" />
        </a-form-item>
        <a-form-item :label="$t('views.system.configemail.body')">
          <a-textarea v-model:value="form.template_verify_bind_body" :rows="4" data-testid="mail-template-bind-body" />
        </a-form-item>
        <a-divider orientation="left">{{ $t('views.system.configemail.k6d28f6') }}</a-divider>
        <a-form-item :label="$t('views.system.configemail.title')">
          <a-input v-model:value="form.template_notify_copy_subject" />
        </a-form-item>
        <a-form-item :label="$t('views.system.configemail.body')">
          <a-textarea v-model:value="form.template_notify_copy_body" :rows="4" />
        </a-form-item>
        <a-divider orientation="left">{{ $t('views.system.configemail.testMailTemplate') }}</a-divider>
        <p class="mac-sys-form__tip">{{ $t('views.system.configemail.testMailTemplateTip') }}</p>
        <a-form-item :label="$t('views.system.configemail.title')">
          <a-input v-model:value="form.template_test_subject" data-testid="mail-template-test-subject" />
        </a-form-item>
        <a-form-item :label="$t('views.system.configemail.body')">
          <a-textarea v-model:value="form.template_test_body" :rows="4" data-testid="mail-template-test-body" />
        </a-form-item>
      </a-form>
    </template>

    <template v-else>
      <a-alert
        type="info"
        show-icon
        class="mac-sys-form__banner"
        :message="$t('views.system.configemail.kd15e97')"
      />
      <a-form layout="vertical" class="mac-sys-form" data-testid="mail-unsub-form">
        <a-form-item :label="$t('views.system.configemail.k658c8b')">
          <a-input-password v-model:value="form.unsubscribe_secret" style="width: 360px" />
        </a-form-item>
      </a-form>
      <a-divider orientation="left">{{ $t('views.system.configemail.kf957c7') }}</a-divider>
      <a-space>
        <a-input
          v-model:value="form.test_to"
          :placeholder="$t('views.system.configemail.testToPlaceholder')"
          style="width: 300px"
          data-testid="mail-test-to"
        />
        <a-button :loading="testing" data-testid="mail-test-btn" @click="runTest">{{ $t('views.system.configemail.k65803a') }}</a-button>
      </a-space>
      <p class="mac-sys-form__tip">
        {{ $t('views.system.configemail.k01c35f') }}
      </p>
      <p class="mac-sys-form__tip">
        {{ $t('views.system.configemail.testToSavedTip') }}
      </p>
    </template>

    <!-- 发信台账：只读，属邮件配置的附属视图，用抽屉而不是新开菜单页 -->
    <a-drawer
      v-model:open="logOpen"
      :title="$t('views.system.configemail.k292a9c')"
      width="1040"
      destroy-on-close
      data-testid="mail-log-drawer"
    >
      <MailLogPanel />
    </a-drawer>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import { message } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import MailLogPanel from '@/components/mail/MailLogPanel.vue'
  import {
    MAIL_ENCRYPTION_OPTIONS,
    MAIL_DRIVER_OPTIONS,
    MAIL_TEST_REASON_LABEL,
    fetchMailConfig,
    saveMailConfig,
    testMail,
  } from '@/api/mail'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'SystemConfigemailPage' })

  const pageTitle = computed(() => t('views.system.configemail.emailConfig'))
  const activeTab = ref('mail_base')
  const loading = ref(false)
  const saving = ref(false)
  const testing = ref(false)
  const logOpen = ref(false)

  const primaryTabs = computed(() => [
    { id: 'mail_base', label: t('views.system.configemail.basicSet') },
    { id: 'mail_verify', label: t('views.system.configemail.k34b026') },
    { id: 'mail_template', label: t('views.system.configemail.emailTemplate') },
    { id: 'mail_unsub', label: t('views.system.configemail.k3ae15c') },
  ])

  /** 表单口径：数值走短文本、开关走单选，故这里统一存字符串 */
  const form = reactive<Record<string, string>>({})

  /** 「自定义模板」单选 ↔ 布尔配置键 */
  const templateOverride = computed({
    get: () => (form.template_override_enabled === '1' ? '1' : '0'),
    set: (v: string) => {
      form.template_override_enabled = v === '1' ? '1' : '0'
    },
  })

  /** 载入时的快照（字符串口径），用于「只提交改动过的键」 */
  const loadedSnapshot = ref<Record<string, string>>({})

  /** 接口值 → 表单字符串：布尔转 '1'/'0'，其余原样 */
  function toForm(cfg: Record<string, unknown>): Record<string, string> {
    const out: Record<string, string> = {}
    for (const [k, v] of Object.entries(cfg)) {
      out[k] = typeof v === 'boolean' ? (v ? '1' : '0') : v === null || v === undefined ? '' : String(v)
    }
    return out
  }

  async function load() {
    loading.value = true
    try {
      const cfg = toForm((await fetchMailConfig()) as unknown as Record<string, unknown>)
      Object.keys(form).forEach((k) => delete form[k])
      Object.assign(form, cfg)
      loadedSnapshot.value = { ...cfg }
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  /**
   * 只提交改动过的键。两个 secret 字段（password/unsubscribe_secret）读取时是掩码，
   * 只要用户没动它就不进 patch——既不会把密钥写成八个星号，也不会误改别人刚改的值。
   * 要清空就手动删掉掩码（提交空串）。
   */
  function buildPatch(): Record<string, string> {
    const patch: Record<string, string> = {}
    for (const key of Object.keys(form)) {
      if (form[key] !== loadedSnapshot.value[key]) patch[key] = form[key]
    }
    return patch
  }

  async function save() {
    const patch = buildPatch()
    if (!Object.keys(patch).length) {
      message.info(t('views.system.configemail.k2a9b22'))
      return
    }
    saving.value = true
    try {
      const cfg = toForm((await saveMailConfig(patch)) as unknown as Record<string, unknown>)
      Object.keys(form).forEach((k) => delete form[k])
      Object.assign(form, cfg)
      loadedSnapshot.value = { ...cfg }
      message.success(t('views.common.saveSuccess'))
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
    } finally {
      saving.value = false
    }
  }

  async function runTest() {
    const to = (form.test_to || '').trim()
    testing.value = true
    try {
      const res = await testMail(to)
      const label = MAIL_TEST_REASON_LABEL[res.reason] || res.reason
      if (res.ok) message.success(t('views.system.configemail.testSent', { reason: label }))
      else message.error(t('views.system.configemail.testFailReason', { reason: label }))
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.system.configemail.testFailed'))
    } finally {
      testing.value = false
    }
  }

  onMounted(load)
</script>

<style lang="less" scoped>
  @import '@/styles/system-config-form.less';

  .mac-sys-form__tip {
    margin: 10px 0 0;
    color: rgb(0 0 0 / 45%);
    font-size: 12px;
    line-height: 1.6;
  }
</style>
