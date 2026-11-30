<template>
  <MacPageShell
    :title="pageTitle"
    :loading="loading"
    :saving="saving"
    wide
    v-model:primary-tab="activeTab"
    :primary-tabs="primaryTabs"
    @save="save"
    @reset="loadAll"
  >
    <template v-if="activeTab === 'conn_oauth'">
      <a-alert type="info" show-icon class="mac-sys-form__banner" :message="$t('views.system.configconnect.k806a3a')" />
      <div class="mac-sys-form__section-title">{{ $t('views.system.configconnect.qqTitle') }}</div>
      <SystemConfigFields :fields="OAUTH_QQ_FIELDS" :config="config" @update="setVal" />
      <p class="mac-sys-form__callback" data-testid="oauth-qq-callback">
        {{ $t('views.system.configconnect.callbackUrl') }}：<code>{{ callbackUrl('qq') }}</code>
      </p>
      <div class="mac-sys-form__section-title">{{ $t('views.system.configconnect.kd4bf6e') }}</div>
      <SystemConfigFields :fields="OAUTH_WX_FIELDS" :config="config" @update="setVal" />
      <p class="mac-sys-form__callback" data-testid="oauth-weixin-callback">
        {{ $t('views.system.configconnect.callbackUrl') }}：<code>{{ callbackUrl('weixin') }}</code>
      </p>
      <p class="mac-sys-form__callback-hint">{{ $t('views.system.configconnect.callbackHint') }}</p>
    </template>

    <SystemConfigFields
      v-else-if="activeTab === 'conn_weixin'"
      :fields="WEIXIN_FIELDS"
      :config="config"
      @update="setVal"
    />

    <MacFormPanel
      v-else
      v-model="payInnerTab"
      :toolbar-label="$t('views.system.configconnect.payGroup')"
      :tabs="payInnerTabs"
      :aria-label="$t('views.system.configconnect.kcda8e1')"
    >
      <SystemConfigFields :fields="activePayFields" :config="config" @update="setVal" />
    </MacFormPanel>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, ref } from 'vue'
  import { set } from 'lodash-es'
  import { message } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import MacFormPanel from '@/components/mac/MacFormPanel.vue'
  import SystemConfigFields from '@/components/mac/SystemConfigFields.vue'
  import {
    OAUTH_QQ_FIELDS,
    OAUTH_WX_FIELDS,
    PAY_BASE_FIELDS,
    PAY_CARD_FIELDS,
    WEIXIN_FIELDS,
    type ConfigField,
  } from '@/composables/useConfigFieldHelpers'
  import { PAY_EXTEND_TABS } from '@/composables/useExtendFields'
  import { useSystemConfigPage } from '@/composables/useSystemConfigPage'
  import {
    fetchAdminConfigScope,
    saveAdminConfigScope,
    type V11OauthConfig,
    type V11PayConfig,
    type V11WeixinConfig,
  } from '@/api/adminScopedConfig'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'SystemConfigconnectPage' })

  const primaryTabs = computed(() => [
    { id: 'conn_oauth', label: t('views.system.configconnect.k0f004c') },
    { id: 'conn_weixin', label: t('views.system.configconnect.k44a38b') },
    { id: 'conn_pay', label: t('views.system.configconnect.k1c3835') },
  ])

  const payInnerTab = ref('pay_base')
  const activeTab = ref(primaryTabs.value[0].id)

  const payInnerTabs = computed(() => [
    { id: 'pay_base', label: t('views.system.configconnect.kfcd0ba') },
    { id: 'pay_card', label: t('views.system.configconnect.ka8378a') },
    ...PAY_EXTEND_TABS.map((tab) => ({ id: tab.key, label: t(tab.label) })),
  ])

  const activePayFields = computed((): ConfigField[] => {
    if (payInnerTab.value === 'pay_base') return PAY_BASE_FIELDS
    if (payInnerTab.value === 'pay_card') return PAY_CARD_FIELDS
    return PAY_EXTEND_TABS.find((tab) => tab.key === payInnerTab.value)?.fields || []
  })

  const { loading, saving, config, pageTitle, load: loadPage } = useSystemConfigPage('system', 'configconnect')

  function setVal(key: string, value: unknown) {
    set(config.value, key, value)
  }

  const SECRET_MASK = '********'

  /** 微信（公众号被动回复） */
  const weixinLoaded = ref<Record<string, string>>({})
  const WEIXIN_BOOL_KEYS = ['status']
  const WEIXIN_INT_KEYS = [
    'timestamp_tolerance_seconds',
    'rate_limit_max',
    'rate_limit_window_seconds',
    'bofang',
    'msgtype',
  ]
  const WEIXIN_READONLY_KEYS = ['duijie']

  /** 支付 PayConfig */
  const payLoaded = ref<Record<string, string>>({})
  const PAY_INT_KEYS = [
    'min',
    'scale',
    'notify_rate_max',
    'notify_rate_window',
    'card_redeem_rate_max',
    'card_redeem_rate_window',
  ]
  const PAY_SECRET_KEYS = [
    'alipay_private_key',
    'alipay_public_key',
    'alipay_mapi_key',
    'weixin_api_key',
    'codepay_secret',
    'zhapay_secret',
    'epay_secret',
    'jeepay_secret',
  ]
  const PAY_BOOL_KEYS = ['enabled', 'jeepay_verify_ssl']
  /** SPA 编辑的键 */
  const PAY_EDIT_KEYS = [
    'enabled',
    'driver',
    'min',
    'scale',
    'notify_rate_max',
    'notify_rate_window',
    'card_redeem_rate_max',
    'card_redeem_rate_window',
    'alipay_mode',
    'alipay_app_id',
    'alipay_private_key',
    'alipay_public_key',
    'alipay_gateway_url',
    'alipay_mapi_account',
    'alipay_mapi_key',
    'weixin_app_id',
    'weixin_mch_id',
    'weixin_api_key',
    'weixin_gateway_url',
    'card_url',
    'codepay_app_id',
    'codepay_secret',
    'codepay_gateway_url',
    'codepay_pay_type',
    'codepay_act',
    'zhapay_app_id',
    'zhapay_secret',
    'zhapay_gateway_url',
    'zhapay_pay_type',
    'zhapay_settle_mode',
    'epay_gateway_url',
    'epay_app_id',
    'epay_secret',
    'epay_pay_type',
    'jeepay_gateway_url',
    'jeepay_mch_no',
    'jeepay_app_id',
    'jeepay_secret',
    'jeepay_way_codes',
    'jeepay_verify_ssl',
  ]

  /** 整合登录：后端 `oauth` scope 的 QQ / 微信六项 */
  const oauthLoaded = ref<Record<string, string>>({})
  const OAUTH_EDIT_KEYS = ['qq_status', 'qq_client_id', 'qq_client_secret', 'weixin_status', 'weixin_client_id', 'weixin_client_secret']
  const OAUTH_BOOL_KEYS = ['qq_status', 'weixin_status']
  const OAUTH_SECRET_KEYS = ['qq_client_secret', 'weixin_client_secret']
  const siteUrl = ref('')

  /** 与后端 `OAuthRedirectUri` 同一形状（v10 `THIRD_LOGIN_CALLBACK`）；`site.url` 未填时退回当前访问地址 */
  function callbackUrl(provider: string): string {
    const base = (siteUrl.value || window.location.origin).replace(/\/+$/, '')
    return `${base}/index.php/user/logincallback/type/${provider}`
  }

  async function loadOauth() {
    const data = await fetchAdminConfigScope<V11OauthConfig>('oauth')
    const row: Record<string, string> = {}
    for (const k of OAUTH_EDIT_KEYS) {
      const v = (data as Record<string, unknown>)[k]
      row[k] = typeof v === 'boolean' ? (v ? '1' : '0') : v === null || v === undefined ? '' : String(v)
    }
    Object.assign(config.value, { oauth: { ...row } })
    oauthLoaded.value = { ...row }
  }

  async function loadSiteUrl() {
    const data = await fetchAdminConfigScope<{ url?: string }>('site')
    siteUrl.value = String(data.url ?? '')
  }

  function oauthPatch(): Record<string, unknown> {
    const current = (config.value as Record<string, unknown>).oauth as Record<string, string> | undefined
    const patch: Record<string, unknown> = {}
    if (!current) return patch
    for (const k of OAUTH_EDIT_KEYS) {
      const v = String(current[k] ?? '')
      if (v === (oauthLoaded.value[k] ?? '')) continue
      // Secret 只写不读：掩码原样或留空都表示「不修改」
      if (OAUTH_SECRET_KEYS.includes(k) && (v === SECRET_MASK || v === '')) continue
      patch[k] = OAUTH_BOOL_KEYS.includes(k) ? v === '1' : v
    }
    return patch
  }

  async function loadWeixin() {
    const data = await fetchAdminConfigScope<V11WeixinConfig>('weixin')
    const row: Record<string, string> = {}
    for (const [k, v] of Object.entries(data)) {
      row[k] = typeof v === 'boolean' ? (v ? '1' : '0') : v === null || v === undefined ? '' : String(v)
    }
    Object.assign(config.value, { weixin: { ...row } })
    weixinLoaded.value = { ...row }
  }

  async function loadPay() {
    const data = await fetchAdminConfigScope<V11PayConfig>('pay')
    const row: Record<string, string> = {}
    for (const k of PAY_EDIT_KEYS) {
      const v = (data as Record<string, unknown>)[k]
      row[k] = typeof v === 'boolean' ? (v ? '1' : '0') : v === null || v === undefined ? '' : String(v)
    }
    Object.assign(config.value, { pay: { ...row } })
    payLoaded.value = { ...row }
  }

  function weixinPatch(): Record<string, unknown> {
    const current = (config.value as Record<string, unknown>).weixin as Record<string, string> | undefined
    const patch: Record<string, unknown> = {}
    if (!current) return patch
    for (const [k, v] of Object.entries(current)) {
      if (WEIXIN_READONLY_KEYS.includes(k)) continue
      const before = weixinLoaded.value[k] ?? ''
      if (String(v ?? '') === before) continue
      if (k === 'token' && String(v) === SECRET_MASK) continue
      if (WEIXIN_BOOL_KEYS.includes(k)) patch[k] = String(v) === '1'
      else if (WEIXIN_INT_KEYS.includes(k)) patch[k] = Number(v)
      else patch[k] = String(v ?? '')
    }
    return patch
  }

  function payPatch(): Record<string, unknown> {
    const current = (config.value as Record<string, unknown>).pay as Record<string, string> | undefined
    const patch: Record<string, unknown> = {}
    if (!current) return patch
    for (const k of PAY_EDIT_KEYS) {
      const v = current[k]
      const before = payLoaded.value[k] ?? ''
      if (String(v ?? '') === before) continue
      // 密钥只写不读：掩码原样或留空都表示「不修改」
      if (PAY_SECRET_KEYS.includes(k) && (String(v) === SECRET_MASK || String(v ?? '') === '')) continue
      if (PAY_BOOL_KEYS.includes(k)) {
        patch[k] = String(v) === '1'
      } else if (PAY_INT_KEYS.includes(k)) {
        const n = Number(v)
        if (!Number.isFinite(n)) continue
        patch[k] = n
      } else {
        patch[k] = String(v ?? '')
      }
    }
    return patch
  }

  async function save() {
    if (activeTab.value === 'conn_oauth') {
      const patch = oauthPatch()
      if (!Object.keys(patch).length) {
        message.info(t('views.system.configanalytics.noChange'))
        return
      }
      saving.value = true
      try {
        await saveAdminConfigScope('oauth', patch)
        await loadOauth()
        message.success(t('views.common.saveSuccess'))
      } catch (e) {
        message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
      } finally {
        saving.value = false
      }
      return
    }
    if (activeTab.value === 'conn_weixin') {
      const patch = weixinPatch()
      if (!Object.keys(patch).length) {
        message.info(t('views.system.configanalytics.noChange'))
        return
      }
      saving.value = true
      try {
        await saveAdminConfigScope('weixin', patch)
        await loadWeixin()
        message.success(t('views.common.saveSuccess'))
      } catch (e) {
        message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
      } finally {
        saving.value = false
      }
      return
    }
    if (activeTab.value === 'conn_pay') {
      const patch = payPatch()
      if (!Object.keys(patch).length) {
        message.info(t('views.system.configanalytics.noChange'))
        return
      }
      saving.value = true
      try {
        await saveAdminConfigScope('pay', patch)
        await loadPay()
        message.success(t('views.common.saveSuccess'))
      } catch (e) {
        message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
      } finally {
        saving.value = false
      }
    }
  }

  async function loadAll() {
    loading.value = true
    try {
      await loadPage()
      await Promise.all([
        loadOauth().catch(() => undefined),
        loadSiteUrl().catch(() => undefined),
        loadWeixin().catch(() => undefined),
        loadPay().catch(() => undefined),
      ])
    } finally {
      loading.value = false
    }
  }

  onMounted(() => {
    // useSystemConfigPage 也会 onMounted(load)；此处再拉 oauth/weixin/pay，覆盖 stub
    Promise.all([
      loadOauth().catch(() => undefined),
      loadSiteUrl().catch(() => undefined),
      loadWeixin().catch(() => undefined),
      loadPay().catch(() => undefined),
    ])
  })
</script>

<style lang="less" scoped>
  @import '@/styles/system-config-form.less';

  .mac-sys-form__banner {
    margin-bottom: 16px;
  }

  .mac-sys-form__callback {
    margin: 0 0 16px;
    color: var(--mac-admin-ink, #1a2233);
    word-break: break-all;
  }

  .mac-sys-form__callback-hint {
    color: var(--mac-admin-muted, #6b7280);
    font-size: 12px;
  }

  .mac-sys-form__section-title {
    margin: 8px 0 12px;
    color: var(--mac-admin-ink, #1a2233);
    font-size: 14px;
    font-weight: 600;
  }
</style>
