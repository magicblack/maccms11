<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <a-card :title="$t('views.monitor.setting.heartbeatTitle')" size="small" class="mac-monitor-setting__card" data-testid="monitor-heartbeat-card">
      <a-descriptions :column="{ xs: 1, sm: 2 }" size="small">
        <a-descriptions-item :label="$t('views.common.status')">
          <a-tag :color="heartbeatColor">{{ heartbeatText }}</a-tag>
        </a-descriptions-item>
        <a-descriptions-item :label="$t('views.monitor.setting.lastHeartbeat')">
          {{ lastHeartbeatText }}
        </a-descriptions-item>
        <a-descriptions-item :label="$t('views.monitor.setting.schedulerHeartbeat')">
          <span data-testid="monitor-heartbeat-scheduler">{{ heartbeatAtText(heartbeat?.scheduler_heartbeat_at) }}</span>
        </a-descriptions-item>
        <a-descriptions-item :label="$t('views.monitor.setting.cronHeartbeat')">
          <span data-testid="monitor-heartbeat-cron">{{ heartbeatAtText(heartbeat?.cron_heartbeat_at) }}</span>
        </a-descriptions-item>
      </a-descriptions>
      <p class="mac-monitor-setting__hint">{{ $t('views.monitor.setting.heartbeatHint') }}</p>
    </a-card>

    <a-form
      layout="vertical"
      class="mac-monitor-setting__form"
      data-testid="monitor-setting-form"
      @submit.prevent="submit"
    >
      <a-form-item :label="$t('views.monitor.setting.k20be2e')">
        <a-switch v-model:checked="monitorEnabled" data-testid="monitor-enabled" />
        <p class="mac-monitor-setting__hint">{{ $t('views.monitor.setting.monitorEnabledTip') }}</p>
      </a-form-item>
      <a-form-item :label="$t('views.monitor.setting.ka7f59c')">
        <a-switch v-model:checked="reqMetricsEnabled" data-testid="monitor-req-metrics-enabled" />
        <p class="mac-monitor-setting__hint">{{ $t('views.monitor.setting.reqMetricsEnabledTip') }}</p>
      </a-form-item>
      <a-form-item :label="$t('views.monitor.setting.k795bc8')">
        <a-input v-model:value="reqSampleRate" style="width: 160px" data-testid="monitor-req-sample-rate" />
        <p class="mac-monitor-setting__hint">{{ $t('views.monitor.setting.reqSampleRateTip') }}</p>
      </a-form-item>
      <a-form-item :label="$t('views.monitor.setting.k4f7678')">
        <a-input v-model:value="slowMs" style="width: 160px" data-testid="monitor-slow-ms" />
        <p class="mac-monitor-setting__hint">{{ $t('views.monitor.setting.slowMsTip') }}</p>
      </a-form-item>
      <a-form-item :label="$t('views.monitor.setting.retainMinDays')">
        <a-input v-model:value="retainMinDays" style="width: 160px" data-testid="monitor-retain-min-days" />
        <p class="mac-monitor-setting__hint">{{ $t('views.monitor.setting.retainMinDaysTip') }}</p>
      </a-form-item>
      <a-form-item :label="$t('views.monitor.setting.metricRetainDays')">
        <a-input
          v-model:value="retainDays"
          style="width: 160px"
          data-testid="monitor-metric-retain-days"
        />
        <p class="mac-monitor-setting__hint">{{ $t('views.monitor.setting.metricRetainDaysTip') }}</p>
      </a-form-item>
      <a-form-item :label="$t('views.monitor.setting.cronToken')">
        <a-input-password
          v-model:value="cronToken"
          autocomplete="new-password"
          style="width: 320px"
          :placeholder="$t('views.monitor.setting.cronTokenPlaceholder')"
          data-testid="monitor-cron-token"
        />
        <p class="mac-monitor-setting__hint">{{ $t('views.monitor.setting.cronTokenTip') }}</p>
      </a-form-item>
      <!-- v10 `setting.html:6-18`：定时采集配置，crontab 命令 + 一键重置令牌 -->
      <a-form-item :label="$t('views.monitor.v10.cronSetup')" data-testid="monitor-cron-setup">
        <p class="mac-monitor-setting__hint">{{ $t('views.monitor.v10.cronSetupHint') }}</p>
        <div class="mac-monitor-setting__cron">
          <a-input :value="cronUrl ? cronCommand(cronUrl) : ''" readonly data-testid="monitor-cron-command" />
          <a-button size="small" :disabled="!cronUrl" @click="copyCron">{{ $t('views.monitor.v10.copyCrontab') }}</a-button>
          <a-popconfirm :title="$t('views.monitor.v10.resetTokenWarn')" @confirm="resetToken">
            <a-button size="small" danger :loading="resetting" data-testid="monitor-cron-reset">{{ $t('views.monitor.v10.resetToken') }}</a-button>
          </a-popconfirm>
        </div>
        <p class="mac-monitor-setting__hint">{{ $t('views.monitor.v10.resetTokenWarn') }}</p>
      </a-form-item>
      <a-form-item
        :label="$t('views.monitor.setting.heartbeatUrl')"
        :validate-status="heartbeatUrlBlocked ? 'error' : undefined"
        :help="heartbeatUrlBlocked ? $t('views.monitor.setting.heartbeatUrlBlocked') : undefined"
      >
        <a-input
          v-model:value="heartbeatUrl"
          :maxlength="500"
          style="width: 480px; max-width: 100%"
          :placeholder="$t('views.monitor.setting.heartbeatUrlPlaceholder')"
          data-testid="monitor-heartbeat-url"
          @change="heartbeatUrlBlocked = false"
        />
        <p class="mac-monitor-setting__hint">{{ $t('views.monitor.setting.heartbeatUrlTip') }}</p>
      </a-form-item>
      <a-form-item :label="$t('views.monitor.setting.notifyUserIds')">
        <a-input
          v-model:value="notifyUserIds"
          :maxlength="255"
          style="width: 320px"
          placeholder="1,2"
          data-testid="monitor-notify-user-ids"
        />
        <p class="mac-monitor-setting__hint">{{ $t('views.monitor.setting.notifyUserIdsTip') }}</p>
      </a-form-item>
      <a-form-item :label="$t('views.monitor.setting.alertEmails')">
        <a-input
          v-model:value="alertEmails"
          :maxlength="255"
          style="width: 480px; max-width: 100%"
          placeholder="ops@example.com"
          data-testid="monitor-alert-emails"
        />
        <p class="mac-monitor-setting__hint">{{ $t('views.monitor.setting.alertEmailsTip') }}</p>
      </a-form-item>
      <a-form-item :label="$t('views.monitor.setting.webhookAllowPrivate')">
        <a-switch v-model:checked="webhookAllowPrivate" data-testid="monitor-webhook-allow-private" />
        <p class="mac-monitor-setting__hint">{{ $t('views.monitor.setting.webhookAllowPrivateTip') }}</p>
      </a-form-item>
      <a-divider orientation="left">{{ $t('views.monitor.setting.channelsTitle') }}</a-divider>
      <p class="mac-monitor-setting__hint mac-monitor-setting__channels-tip">{{ $t('views.monitor.setting.channelsTip') }}</p>
      <div v-for="group in CHANNEL_FIELDS" :key="group.channel" class="mac-monitor-setting__channel" :data-testid="`monitor-channel-${group.channel}`">
        <div class="mac-monitor-setting__channel-head">
          <strong>{{ $t(`views.monitor.rule.channelLabels.${group.channel}`) }}</strong>
          <a-button size="small" :loading="testingChannel === group.channel" :data-testid="`monitor-channel-test-${group.channel}`" @click="testChannel(group.channel)">
            {{ $t('views.monitor.setting.testSend') }}
          </a-button>
        </div>
        <template v-for="f in group.fields" :key="f.key">
          <a-form-item
            v-if="f.secret"
            :label="$t(`views.monitor.setting.${f.label}`)"
          >
            <a-input-password
              v-model:value="secretInput[f.key as SecretKey]"
              autocomplete="new-password"
              :maxlength="200"
              :disabled="secretClear[f.key as SecretKey]"
              style="width: 480px; max-width: 100%"
              :placeholder="secretSet[f.key as SecretKey] ? $t('views.monitor.setting.secretSet') : $t('views.monitor.setting.secretUnset')"
              :data-testid="`monitor-${f.key}`"
            />
            <a-button
              v-if="secretSet[f.key as SecretKey]"
              type="link"
              size="small"
              :data-testid="`monitor-${f.key}-clear`"
              @click="toggleSecretClear(f.key as SecretKey)"
            >
              {{ secretClear[f.key as SecretKey] ? $t('views.monitor.setting.secretUndoClear') : $t('views.monitor.setting.secretClear') }}
            </a-button>
            <p v-if="secretClear[f.key as SecretKey]" class="mac-monitor-setting__hint">{{ $t('views.monitor.setting.secretWillClear') }}</p>
          </a-form-item>
          <a-form-item
            v-else
            :label="$t(`views.monitor.setting.${f.label}`)"
            :validate-status="f.key === 'webhook_url' && webhookUrlBlocked ? 'error' : undefined"
            :help="f.key === 'webhook_url' && webhookUrlBlocked ? $t('views.monitor.setting.webhookUrlBlocked') : undefined"
          >
            <a-input
              v-model:value="plain[f.key as PlainKey]"
              :maxlength="f.key === 'webhook_url' ? 500 : 100"
              style="width: 480px; max-width: 100%"
              :data-testid="`monitor-${f.key}`"
              @change="f.key === 'webhook_url' && (webhookUrlBlocked = false)"
            />
          </a-form-item>
        </template>
      </div>
      <a-divider orientation="left">{{ $t('views.monitor.setting.accessTrackTitle') }}</a-divider>
      <a-form-item :label="$t('views.monitor.setting.accessTrackEnabled')">
        <a-switch v-model:checked="trackEnabled" data-testid="monitor-access-track-enabled" />
        <p class="mac-monitor-setting__hint">{{ $t('views.monitor.setting.accessTrackEnabledTip') }}</p>
      </a-form-item>
      <a-form-item :label="$t('views.monitor.setting.err4Threshold')">
        <a-input-number v-model:value="err4Threshold" :min="5" :max="100000" :precision="0" style="width: 160px" data-testid="monitor-err4-threshold" />
        <p class="mac-monitor-setting__hint">{{ $t('views.monitor.setting.err4ThresholdTip') }}</p>
      </a-form-item>
      <a-form-item :label="$t('views.monitor.setting.trackMaxIp')">
        <a-input-number v-model:value="trackMaxIp" :min="50" :max="2000" :precision="0" style="width: 160px" data-testid="monitor-track-max-ip" />
        <p class="mac-monitor-setting__hint">{{ $t('views.monitor.setting.trackMaxIpTip') }}</p>
      </a-form-item>
      <a-form-item :label="$t('views.monitor.setting.anomalyRetainDays')">
        <a-input-number v-model:value="anomalyRetainDays" :min="1" :max="365" :precision="0" style="width: 160px" data-testid="monitor-anomaly-retain-days" />
        <p class="mac-monitor-setting__hint">{{ $t('views.monitor.setting.anomalyRetainDaysTip') }}</p>
      </a-form-item>
      <a-form-item>
        <a-button type="primary" html-type="submit" :loading="saving" data-testid="monitor-setting-save">
          {{ $t('views.monitor.setting.saveSet') }}
        </a-button>
      </a-form-item>
    </a-form>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import { useRoute } from 'vue-router'
  import { message } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import { useI18n, transformI18n } from '@/hooks/useI18n'
  import { ApiError } from '@/adapters/http'
  import { fetchLegacyConfig, legacySecretPatch } from '@/api/legacyConfig'
  import {
    MONITOR_RETAIN_DAYS_MAX,
    MONITOR_RETAIN_DAYS_MIN,
    MONITOR_RETAIN_MIN_DAYS_MAX,
    MONITOR_RETAIN_MIN_DAYS_MIN,
    MONITOR_SAMPLE_RATE_MAX,
    MONITOR_SAMPLE_RATE_MIN,
    MONITOR_SLOW_MS_MAX,
    MONITOR_SLOW_MS_MIN,
    cronCommand,
    fetchMonitorConfig,
    fetchMonitorCronStatus,
    fetchMonitorHeartbeat,
    resetMonitorCronToken,
    saveMonitorConfig,
    type MonitorHeartbeat,
  } from '@/api/monitorConfig'
  import type { MonitorConfigUpdate } from '@/api/generated/models/monitorConfigUpdate'
  import type { SecurityConfig } from '@/api/generated/models/securityConfig'
  import { fetchAdminConfigScope, saveAdminConfigScope } from '@/api/adminScopedConfig'
  import { formatToDateTime } from '@/utils/dateUtil'
  import { V11_SECRET_MASK } from '@/api/collectConfig'
  import { ALERT_EXTERNAL_CHANNELS, testAlertChannel } from '@/api/alert'

  const { t } = useI18n()

  defineOptions({ name: 'MonitorSettingPage' })

  const route = useRoute()
  const loading = ref(false)
  const saving = ref(false)
  const retainDays = ref('90')
  const retainDaysLoaded = ref('90')
  const cronToken = ref('')
  const cronTokenLoaded = ref('')
  /** 外部心跳地址；保存前 trim，后端同样 trim */
  const heartbeatUrl = ref('')
  const heartbeatUrlLoaded = ref('')
  const heartbeatUrlBlocked = ref(false)
  /** 告警收件人与内网放行；字符串保存前 trim，后端同样 trim */
  const notifyUserIds = ref('')
  const notifyUserIdsLoaded = ref('')
  const alertEmails = ref('')
  const alertEmailsLoaded = ref('')
  const webhookAllowPrivate = ref(false)
  const webhookAllowPrivateLoaded = ref(false)
  const heartbeat = ref<MonitorHeartbeat | null>(null)
  /** 监控总开关、请求指标开关/采样率/慢请求阈值、分钟指标保留天数 */
  const monitorEnabled = ref(true)
  const monitorEnabledLoaded = ref(true)
  const reqMetricsEnabled = ref(true)
  const reqMetricsEnabledLoaded = ref(true)
  const reqSampleRate = ref('100')
  const reqSampleRateLoaded = ref('100')
  const slowMs = ref('1000')
  const slowMsLoaded = ref('1000')
  const retainMinDays = ref('3')
  const retainMinDaysLoaded = ref('3')
  /** 异常访问跟踪（#606，v10 `monitor.access_*`，v11 存在 `security` scope） */
  type TrackFields = Pick<SecurityConfig, 'anomaly_track_enabled' | 'anomaly_err4_threshold_count' | 'anomaly_track_max_ip' | 'anomaly_retain_days'>
  const trackEnabled = ref(false)
  const err4Threshold = ref<number>(20)
  const trackMaxIp = ref<number>(300)
  const anomalyRetainDays = ref<number>(30)
  const trackLoaded = ref<TrackFields>({ anomaly_track_enabled: false, anomaly_err4_threshold_count: 20, anomaly_track_max_ip: 300, anomaly_retain_days: 30 })

  /**
   * 五个外部告警渠道的凭据。
   * 密钥只写不读：后端回显 `********`，输入框始终从空开始；留空 = 不改，点「清除」才提交空串。
   */
  type PlainKey = 'webhook_url' | 'telegram_chat_id'
  type SecretKey = 'webhook_secret' | 'telegram_token' | 'dingtalk_token' | 'dingtalk_secret' | 'wecom_key' | 'serverchan_key'
  type ExternalChannel = (typeof ALERT_EXTERNAL_CHANNELS)[number]
  const CHANNEL_FIELD_MAP: Record<ExternalChannel, { key: PlainKey | SecretKey; secret: boolean; label: string }[]> = {
    webhook: [
      { key: 'webhook_url', secret: false, label: 'webhookUrl' },
      { key: 'webhook_secret', secret: true, label: 'webhookSecret' },
    ],
    telegram: [
      { key: 'telegram_token', secret: true, label: 'telegramToken' },
      { key: 'telegram_chat_id', secret: false, label: 'telegramChatId' },
    ],
    dingtalk: [
      { key: 'dingtalk_token', secret: true, label: 'dingtalkToken' },
      { key: 'dingtalk_secret', secret: true, label: 'dingtalkSecret' },
    ],
    wecom: [{ key: 'wecom_key', secret: true, label: 'wecomKey' }],
    serverchan: [{ key: 'serverchan_key', secret: true, label: 'serverchanKey' }],
  }
  const CHANNEL_FIELDS = ALERT_EXTERNAL_CHANNELS.map((channel) => ({ channel, fields: CHANNEL_FIELD_MAP[channel] }))
  const PLAIN_KEYS: PlainKey[] = ['webhook_url', 'telegram_chat_id']
  const SECRET_KEYS: SecretKey[] = ['webhook_secret', 'telegram_token', 'dingtalk_token', 'dingtalk_secret', 'wecom_key', 'serverchan_key']
  const emptyRecord = <K extends string, V>(keys: K[], v: V) => Object.fromEntries(keys.map((k) => [k, v])) as Record<K, V>
  const plain = reactive(emptyRecord(PLAIN_KEYS, ''))
  const plainLoaded = reactive(emptyRecord(PLAIN_KEYS, ''))
  const secretInput = reactive(emptyRecord(SECRET_KEYS, ''))
  const secretSet = reactive(emptyRecord(SECRET_KEYS, false))
  const secretClear = reactive(emptyRecord(SECRET_KEYS, false))
  const webhookUrlBlocked = ref(false)
  const testingChannel = ref<ExternalChannel | null>(null)

  const pageTitle = computed(() => transformI18n(route.meta?.title as string) || t('views.monitor.setting.monitorSettings'))

  /**
   * `alive` 是三态：`true` 正常 / `false` 读到心跳但已过期 / `null` 读不到
   * 心跳状态本身（Valkey 不可用）。后两者语义完全不同，不能合并成「异常」。
   */
  const heartbeatColor = computed(() => {
    const alive = heartbeat.value?.alive
    return alive === true ? 'green' : alive === false ? 'red' : 'default'
  })

  const heartbeatText = computed(() => {
    const alive = heartbeat.value?.alive
    if (alive === true) return t('views.monitor.setting.heartbeatOk')
    if (alive === false) return t('views.monitor.setting.heartbeatAbnormal')
    return t('views.monitor.setting.heartbeatUnknown')
  })

  const lastHeartbeatText = computed(() => heartbeatAtText(heartbeat.value?.last_heartbeat_at))

  function heartbeatAtText(at: string | null | undefined): string {
    return at ? formatToDateTime(at) : t('views.monitor.setting.heartbeatNever')
  }

  const cronUrl = ref('')
  const resetting = ref(false)

  /** cron 地址读失败只影响这一行，不影响表单（v10 设置页渲染时给的 `cron_url`）。 */
  async function loadCronUrl() {
    try {
      cronUrl.value = (await fetchMonitorCronStatus()).cron_url
    } catch {
      cronUrl.value = ''
    }
  }

  function copyCron() {
    navigator.clipboard?.writeText(cronCommand(cronUrl.value)).then(() => message.success(t('views.monitor.v10.copied')))
  }

  /**
   * v10 `cron_token_reset`：服务端生成新令牌并写回，页面把新命令写回输入框。令牌输入框同步成新值（掩码回显前的明文），
   * 这样紧接着点「保存」不会把旧值当成改动提交回去。
   */
  async function resetToken() {
    resetting.value = true
    try {
      const res = await resetMonitorCronToken()
      cronUrl.value = res.cron_url
      cronToken.value = res.token
      cronTokenLoaded.value = res.token
      message.success(t('views.common.saveSuccess'))
    } catch (e) {
      message.error(e instanceof ApiError ? e.message : t('views.common.saveFailed'))
    } finally {
      resetting.value = false
    }
  }

  async function load() {
    loadCronUrl()
    loading.value = true
    try {
      const [cfg, hb, legacy, security] = await Promise.all([
        fetchMonitorConfig(),
        fetchMonitorHeartbeat(),
        fetchLegacyConfig(),
        fetchAdminConfigScope<SecurityConfig>('security'),
      ])
      retainDays.value = String(cfg.metric_retain_days)
      retainDaysLoaded.value = retainDays.value
      heartbeat.value = hb
      cronToken.value = String(legacy.monitor_cron_token ?? '')
      cronTokenLoaded.value = cronToken.value
      heartbeatUrl.value = String(cfg.heartbeat_url ?? '')
      heartbeatUrlLoaded.value = heartbeatUrl.value
      notifyUserIds.value = String(cfg.notify_user_ids ?? '')
      notifyUserIdsLoaded.value = notifyUserIds.value
      alertEmails.value = String(cfg.alert_emails ?? '')
      alertEmailsLoaded.value = alertEmails.value
      webhookAllowPrivate.value = cfg.webhook_allow_private === true
      for (const k of PLAIN_KEYS) {
        plain[k] = String(cfg[k] ?? '')
        plainLoaded[k] = plain[k]
      }
      for (const k of SECRET_KEYS) {
        secretSet[k] = String(cfg[k] ?? '') !== ''
        secretInput[k] = ''
        secretClear[k] = false
      }
      webhookAllowPrivateLoaded.value = webhookAllowPrivate.value
      monitorEnabled.value = cfg.enabled !== false
      monitorEnabledLoaded.value = monitorEnabled.value
      reqMetricsEnabled.value = cfg.req_metrics_enabled !== false
      reqMetricsEnabledLoaded.value = reqMetricsEnabled.value
      reqSampleRate.value = String(cfg.req_sample_rate ?? 100)
      reqSampleRateLoaded.value = reqSampleRate.value
      slowMs.value = String(cfg.slow_ms ?? 1000)
      slowMsLoaded.value = slowMs.value
      retainMinDays.value = String(cfg.retain_min_days ?? 3)
      retainMinDaysLoaded.value = retainMinDays.value
      trackLoaded.value = {
        anomaly_track_enabled: security.anomaly_track_enabled === true,
        anomaly_err4_threshold_count: Number(security.anomaly_err4_threshold_count ?? 20),
        anomaly_track_max_ip: Number(security.anomaly_track_max_ip ?? 300),
        anomaly_retain_days: Number(security.anomaly_retain_days ?? 30),
      }
      trackEnabled.value = trackLoaded.value.anomaly_track_enabled
      err4Threshold.value = trackLoaded.value.anomaly_err4_threshold_count
      trackMaxIp.value = trackLoaded.value.anomaly_track_max_ip
      anomalyRetainDays.value = trackLoaded.value.anomaly_retain_days
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  async function submit() {
    const days = Number(retainDays.value)
    if (!Number.isInteger(days) || days < MONITOR_RETAIN_DAYS_MIN || days > MONITOR_RETAIN_DAYS_MAX) {
      message.warning(t('views.monitor.setting.metricRetainDaysInvalid', { min: MONITOR_RETAIN_DAYS_MIN, max: MONITOR_RETAIN_DAYS_MAX }))
      return
    }
    // #605：三个整数字段的范围同契约（v10 后台钳制），越界先提示，不提交。
    const ints: { value: string; loaded: string; min: number; max: number; key: 'req_sample_rate' | 'slow_ms' | 'retain_min_days' }[] = [
      { value: reqSampleRate.value, loaded: reqSampleRateLoaded.value, min: MONITOR_SAMPLE_RATE_MIN, max: MONITOR_SAMPLE_RATE_MAX, key: 'req_sample_rate' },
      { value: slowMs.value, loaded: slowMsLoaded.value, min: MONITOR_SLOW_MS_MIN, max: MONITOR_SLOW_MS_MAX, key: 'slow_ms' },
      { value: retainMinDays.value, loaded: retainMinDaysLoaded.value, min: MONITOR_RETAIN_MIN_DAYS_MIN, max: MONITOR_RETAIN_MIN_DAYS_MAX, key: 'retain_min_days' },
    ]
    for (const f of ints) {
      const n = Number(f.value)
      if (!Number.isInteger(n) || n < f.min || n > f.max) {
        message.warning(t('views.monitor.setting.metricRetainDaysInvalid', { min: f.min, max: f.max }))
        return
      }
    }
    // 各字段各自判断有没有改，只提交改了的（以前只看保留天数，只改 cron 令牌时会被当成「无变化」，#555 顺带修正）。
    const monitorPatch: MonitorConfigUpdate = {}
    if (retainDays.value !== retainDaysLoaded.value) monitorPatch.metric_retain_days = days
    const url = heartbeatUrl.value.trim()
    if (url !== heartbeatUrlLoaded.value.trim()) monitorPatch.heartbeat_url = url
    if (notifyUserIds.value.trim() !== notifyUserIdsLoaded.value.trim()) monitorPatch.notify_user_ids = notifyUserIds.value.trim()
    if (alertEmails.value.trim() !== alertEmailsLoaded.value.trim()) monitorPatch.alert_emails = alertEmails.value.trim()
    if (webhookAllowPrivate.value !== webhookAllowPrivateLoaded.value) monitorPatch.webhook_allow_private = webhookAllowPrivate.value
    for (const k of PLAIN_KEYS) {
      if (plain[k].trim() !== plainLoaded[k].trim()) monitorPatch[k] = plain[k].trim()
    }
    for (const k of SECRET_KEYS) {
      const v = secretPatchValue(k)
      if (v !== undefined) monitorPatch[k] = v
    }
    if (monitorEnabled.value !== monitorEnabledLoaded.value) monitorPatch.enabled = monitorEnabled.value
    if (reqMetricsEnabled.value !== reqMetricsEnabledLoaded.value) monitorPatch.req_metrics_enabled = reqMetricsEnabled.value
    for (const f of ints) {
      if (f.value !== f.loaded) monitorPatch[f.key] = Number(f.value)
    }
    const legacyPatchBody: Record<string, unknown> = {}
    legacySecretPatch('monitor_cron_token', cronToken.value, cronTokenLoaded.value, legacyPatchBody)
    const trackNow: TrackFields = {
      anomaly_track_enabled: trackEnabled.value,
      anomaly_err4_threshold_count: Number(err4Threshold.value),
      anomaly_track_max_ip: Number(trackMaxIp.value),
      anomaly_retain_days: Number(anomalyRetainDays.value),
    }
    const securityPatch: Partial<TrackFields> = {}
    for (const k of Object.keys(trackNow) as (keyof TrackFields)[]) {
      if (trackNow[k] !== trackLoaded.value[k]) Object.assign(securityPatch, { [k]: trackNow[k] })
    }
    if (!Object.keys(monitorPatch).length && !Object.keys(legacyPatchBody).length && !Object.keys(securityPatch).length) {
      message.info(t('views.system.configanalytics.noChange'))
      return
    }
    saving.value = true
    heartbeatUrlBlocked.value = false
    webhookUrlBlocked.value = false
    try {
      if (Object.keys(legacyPatchBody).length) {
        await import('@/api/legacyConfig').then(({ saveLegacyConfig }) => saveLegacyConfig(legacyPatchBody))
      }
      if (Object.keys(monitorPatch).length) {
        await saveMonitorConfig(monitorPatch)
      }
      if (Object.keys(securityPatch).length) {
        await saveAdminConfigScope<SecurityConfig>('security', securityPatch)
      }
      message.success(t('components.configFields.saveSuccess'))
      await load()
    } catch (e) {
      if (e instanceof ApiError && e.error === 'monitor_heartbeat_url_blocked') {
        heartbeatUrlBlocked.value = true
        message.error(t('views.monitor.setting.heartbeatUrlBlocked'))
        return
      }
      if (e instanceof ApiError && e.error === 'alert_webhook_url_blocked') {
        webhookUrlBlocked.value = true
        message.error(t('views.monitor.setting.webhookUrlBlocked'))
        return
      }
      message.error(e instanceof Error ? e.message : t('components.configFields.saveFailed'))
    } finally {
      saving.value = false
    }
  }

  /** 密钥的提交值：点了「清除」→ 空串；输入为空或等于掩码 → 不提交（保持原值）；否则提交新值 */
  function secretPatchValue(k: SecretKey): string | undefined {
    if (secretClear[k]) return ''
    const v = secretInput[k]
    if (v === '' || v === V11_SECRET_MASK) return undefined
    return v
  }

  function toggleSecretClear(k: SecretKey) {
    secretClear[k] = !secretClear[k]
    if (secretClear[k]) secretInput[k] = ''
  }

  /** 该渠道有没有未保存的修改（测试发送用的是已保存的凭据） */
  function channelDirty(channel: ExternalChannel): boolean {
    return CHANNEL_FIELD_MAP[channel].some((f) =>
      f.secret ? secretPatchValue(f.key as SecretKey) !== undefined : plain[f.key as PlainKey].trim() !== plainLoaded[f.key as PlainKey].trim(),
    )
  }

  /**
   * 测试发送：`POST /admin/alert-channels/{channel}/test`（v10 `Monitor::test_push()`），用已保存的凭据直接发，不需要先有规则；
   * 接口 200，成败在 ok 里，失败原因取 failed/skipped 的固定分类。
   */
  async function testChannel(channel: ExternalChannel) {
    if (channelDirty(channel)) {
      message.warning(t('views.monitor.setting.testNeedSave'))
      return
    }
    testingChannel.value = channel
    try {
      const result = await testAlertChannel(channel)
      if (result.ok) message.success(t('views.monitor.setting.testOk'))
      else message.error(t('views.monitor.setting.testFail', { reason: [...result.failed, ...result.skipped].join('; ') }))
    } catch (e) {
      message.error(e instanceof ApiError ? e.message : t('views.common.operateFailed'))
    } finally {
      testingChannel.value = null
    }
  }

  onMounted(load)
</script>

<style scoped>
  .mac-monitor-setting__card {
    margin-bottom: 16px;
  }

  .mac-monitor-setting__form {
    margin-top: 8px;
  }

  .mac-monitor-setting__channels-tip {
    margin-bottom: 12px;
  }

  .mac-monitor-setting__channel {
    margin-bottom: 8px;
    padding: 12px 16px 0;
    border: 1px solid #f0f0f0;
    border-radius: 6px;
  }

  .mac-monitor-setting__channel-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 8px;
  }

  .mac-monitor-setting__hint {
    margin: 6px 0 0;
    color: rgba(0, 0, 0, 0.45);
    font-size: 12px;
  }

  .mac-monitor-setting__cron {
    display: flex;
    gap: 8px;
    align-items: center;
    max-width: 760px;
    margin-top: 6px;
  }
</style>
