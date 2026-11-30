<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <div class="mac-monitor-rule__toolbar">
      <div class="mac-flex-wrap mac-flex-wrap--8">
        <a-button type="primary" data-testid="monitor-rule-add" @click="openCreate">{{ $t('views.monitor.rule.k49818f') }}</a-button>
        <a-button data-testid="monitor-rule-test-mail" @click="openMailTest">
          <template #icon><MailOutlined /></template>
          {{ $t('views.monitor.rule.mailTestTitle') }}
        </a-button>
        <a-button data-testid="monitor-rule-enable-recommended" :loading="enablingRecommended" @click="doEnableRecommended">
          {{ $t('views.monitor.rule.enableRecommendedBtn') }}
        </a-button>
      </div>
    </div>

    <a-modal
      v-model:open="mailTestOpen"
      :title="$t('views.monitor.rule.mailTestTitle')"
      :confirm-loading="mailTesting"
      :ok-text="$t('views.monitor.rule.mailTestSend')"
      @ok="doMailTest"
    >
      <div data-testid="monitor-rule-mail-test-modal">
        <a-form layout="vertical">
          <a-form-item :label="$t('views.monitor.rule.channelTarget')">
            <a-input
              v-model:value="mailTestTo"
              :placeholder="$t('views.system.configemail.testToPlaceholder')"
              data-testid="monitor-rule-mail-test-to"
            />
          </a-form-item>
        </a-form>
      </div>
    </a-modal>

    <a-alert type="info" show-icon :message="$t('views.monitor.rule.defaultOffHint')" class="mac-monitor-rule__alert" />

    <a-table
      data-testid="monitor-rule-table"
      :columns="columns"
      :data-source="rows"
      :pagination="pagination"
      row-key="id"
      size="small"
      :scroll="{ x: 1450 }"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'metric'">
          <div>{{ metricLabel((record as AlertRule).metric) }}<span v-if="(record as AlertRule).tag" class="mac-monitor-rule__sub"> | {{ (record as AlertRule).tag }}</span></div>
          <a-tag v-if="(record as AlertRule).source === 'analytics'" color="purple">{{ $t('views.monitor.rule.sourceOptions.analytics') }}</a-tag>
        </template>
        <template v-else-if="column.key === 'condition'">
          {{ conditionText(record as AlertRule) }}
        </template>
        <template v-else-if="column.key === 'for_minutes'">
          {{ (record as AlertRule).source === 'analytics' ? '—' : `${(record as AlertRule).for_minutes}m` }}
        </template>
        <template v-else-if="column.key === 'severity'">
          <a-tag :color="severityColor((record as AlertRule).severity)">{{ severityLabel((record as AlertRule).severity) }}</a-tag>
        </template>
        <template v-else-if="column.key === 'channels'">
          <template v-if="(record as AlertRule).channels.length">
            <a-tag v-for="c in (record as AlertRule).channels" :key="c">{{ $t(`views.monitor.rule.channelLabels.${c}`) }}</a-tag>
          </template>
          <span v-else class="mac-monitor-rule__muted">{{ $t('views.monitor.rule.noChannel') }}</span>
          <div v-if="(record as AlertRule).channel_target" class="mac-monitor-rule__sub">{{ (record as AlertRule).channel_target }}</div>
        </template>
        <template v-else-if="column.key === 'last_value'">
          <span v-if="(record as AlertRule).last_value !== null">{{ (record as AlertRule).last_value }}</span>
          <span v-else class="mac-monitor-rule__muted">—</span>
        </template>
        <template v-else-if="column.key === 'enabled'">
          <a-switch
            :checked="Number((record as AlertRule).enabled) === 1"
            size="small"
            data-testid="monitor-rule-switch"
            @change="(checked: boolean) => toggleEnabled(record as AlertRule, checked)"
          />
        </template>
        <template v-else-if="column.key === 'action'">
          <a-space size="small">
            <a data-testid="monitor-rule-edit" @click="openEdit(record as AlertRule)">{{ $t('views.common.edit') }}</a>
            <a class="mac-monitor-rule__danger" data-testid="monitor-rule-delete" @click="removeRule(record as AlertRule)">
              {{ $t('views.common.delete') }}
            </a>
          </a-space>
        </template>
      </template>
    </a-table>

    <a-drawer
      v-model:open="drawerOpen"
      :title="form.id ? $t('views.monitor.rule.editRule') : $t('views.monitor.rule.k49818f')"
      width="600"
      destroy-on-close
    >
      <a-form layout="vertical" :model="form" data-testid="monitor-rule-form">
        <a-form-item :label="$t('views.monitor.rule.k870802')" required>
          <a-input v-model:value="form.name" data-testid="monitor-rule-name" />
        </a-form-item>
        <a-form-item :label="$t('views.monitor.rule.source')">
          <a-radio-group v-model:value="form.source" data-testid="monitor-rule-source" @change="onSourceChange">
            <a-radio v-for="v in ALERT_SOURCES" :key="v" :value="v">{{ $t(`views.monitor.rule.sourceOptions.${v}`) }}</a-radio>
          </a-radio-group>
          <div class="mac-monitor-rule__hint">{{ $t('views.monitor.rule.sourceHint') }}</div>
        </a-form-item>
        <a-form-item :label="$t('views.monitor.rule.k7e6875')" required>
          <a-select
            v-if="isAnalytics"
            v-model:value="form.metric"
            :options="analyticsMetricOptions"
            data-testid="monitor-rule-metric"
          />
          <a-auto-complete
            v-else
            v-model:value="form.metric"
            :options="metricOptions"
            :filter-option="filterMetric"
            placeholder="sys.cpu.pct / http.5xx / http.lat"
            data-testid="monitor-rule-metric"
            @change="onMetricChange"
          />
          <div v-if="!isAnalytics" class="mac-monitor-rule__hint">{{ $t('views.monitor.rule.metricHint') }}</div>
        </a-form-item>

        <template v-if="isAnalytics">
          <a-form-item :label="$t('views.monitor.rule.detectMode')">
            <a-select v-model:value="form.detect_mode" :options="detectModeOptions" data-testid="monitor-rule-detect-mode" />
            <div class="mac-monitor-rule__hint">{{ $t('views.monitor.rule.detectModeHint') }}</div>
          </a-form-item>
          <a-form-item :label="$t('views.monitor.rule.detectParam')">
            <a-input
              v-model:value="form.detect_param"
              :placeholder="DETECT_PARAM_SAMPLE"
              data-testid="monitor-rule-detect-param"
            />
            <div class="mac-monitor-rule__hint">{{ $t('views.monitor.rule.detectParamHint') }}</div>
          </a-form-item>
          <a-form-item v-if="needDeviation" :label="$t('views.monitor.rule.deviation')">
            <a-input-number v-model:value="form.threshold" :min="0" :step="0.01" style="width: 100%" data-testid="monitor-rule-deviation" />
            <div class="mac-monitor-rule__hint">{{ $t('views.monitor.rule.deviationHint') }}</div>
          </a-form-item>
          <a-form-item :label="$t('views.monitor.rule.direction')">
            <a-select v-model:value="form.comparator" :options="directionOptions" data-testid="monitor-rule-direction" />
            <div class="mac-monitor-rule__hint">{{ $t('views.monitor.rule.directionHint') }}</div>
          </a-form-item>
        </template>

        <template v-else>
          <a-form-item :label="$t('views.monitor.rule.tagLabel')">
            <a-input v-model:value="form.tag" :placeholder="$t('views.monitor.rule.tagPlaceholder')" data-testid="monitor-rule-tag" />
          </a-form-item>
          <a-form-item :label="$t('views.monitor.rule.item')">
            <a-input-group compact>
              <a-select v-model:value="form.aggregate" :options="aggregateOptions" style="width: 34%" data-testid="monitor-rule-aggregate" />
              <a-select v-model:value="form.comparator" :options="comparatorOptions" style="width: 30%" data-testid="monitor-rule-comparator" />
              <a-input-number v-model:value="form.threshold" :step="0.0001" style="width: 36%" data-testid="monitor-rule-threshold" />
            </a-input-group>
            <div v-if="form.aggregate === 'p95'" class="mac-monitor-rule__warn">{{ $t('views.monitor.rule.p95Hint') }}</div>
          </a-form-item>
          <a-form-item :label="$t('views.monitor.rule.windowMinutes')">
            <a-input-number
              v-model:value="form.window_minutes"
              :min="ALERT_LIMITS.window_minutes.min"
              :max="ALERT_LIMITS.window_minutes.max"
              style="width: 100%"
              data-testid="monitor-rule-window"
            />
            <div class="mac-monitor-rule__hint">{{ $t('views.monitor.rule.windowHint') }}</div>
          </a-form-item>
          <a-form-item :label="$t('views.monitor.rule.forMinutes')">
            <a-input-number v-model:value="form.for_minutes" :min="0" :max="1440" style="width: 100%" data-testid="monitor-rule-for" />
            <div class="mac-monitor-rule__hint">{{ $t('views.monitor.rule.forMinutesHint') }}</div>
          </a-form-item>
        </template>

        <a-form-item :label="$t('views.monitor.rule.k0c690b')">
          <a-select v-model:value="form.severity" :options="severityOptions" data-testid="monitor-rule-severity" />
        </a-form-item>
        <a-form-item :label="$t('views.monitor.rule.silence')">
          <a-input-number v-model:value="form.silence_minutes" :min="0" :max="1440" style="width: 100%" data-testid="monitor-rule-silence" />
          <div class="mac-monitor-rule__hint">{{ $t('views.monitor.rule.silenceHint') }}</div>
        </a-form-item>
        <a-form-item :label="$t('views.monitor.rule.recover')">
          <a-input-number v-model:value="form.recover_minutes" :min="0" :max="1440" style="width: 100%" data-testid="monitor-rule-recover" />
          <div class="mac-monitor-rule__hint">{{ $t('views.monitor.rule.recoverHint') }}</div>
        </a-form-item>
        <a-form-item :label="$t('views.monitor.rule.k9f0fb5')">
          <a-checkbox-group v-model:value="form.channels" :options="channelOptions" data-testid="monitor-rule-channels" />
          <div class="mac-monitor-rule__hint">{{ $t('views.monitor.rule.externalChannelTip') }}</div>
        </a-form-item>
        <a-form-item v-if="form.channels.includes('mail')" :label="$t('views.monitor.rule.channelTarget')">
          <a-input v-model:value="form.channel_target" data-testid="monitor-rule-channel-target" />
          <div class="mac-monitor-rule__hint">{{ $t('views.monitor.rule.mailTargetTip') }}</div>
        </a-form-item>
        <div v-if="form.channels.includes('notify')" class="mac-monitor-rule__hint">{{ $t('views.monitor.rule.notifyChannelTip') }}</div>
        <a-form-item :label="$t('views.common.enable')">
          <a-switch v-model:checked="form.enabled" data-testid="monitor-rule-enabled" />
        </a-form-item>
      </a-form>
      <template #footer>
        <a-space>
          <a-button @click="drawerOpen = false">{{ $t('views.common.cancel') }}</a-button>
          <a-button type="primary" :loading="saving" data-testid="monitor-rule-save" @click="submitDrawer">
            {{ $t('views.common.save') }}
          </a-button>
        </a-space>
      </template>
    </a-drawer>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import { useRoute } from 'vue-router'
  import { Modal, message } from 'ant-design-vue'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import { ApiError } from '@/adapters/http'
  import {
    ALERT_ANALYTICS_METRICS,
    ALERT_CHANNELS,
    ALERT_COMPARATORS,
    ALERT_DETECT_MODES,
    ALERT_LIMITS,
    ALERT_METRICS,
    ALERT_SEVERITIES,
    ALERT_SOURCES,
    ALERT_V10_METRIC_SAMPLES,
    alertAggregatesFor,
    alertDefaultAggregate,
    isAlertNativeMetric,
    createAlertRule,
    deleteAlertRule,
    fetchAlertRule,
    enableRecommendedAlertRules,
    fetchAlertRuleList,
    setAlertRuleEnabled,
    updateAlertRule,
    type AlertChannel,
    type AlertRule,
    type AlertRuleWriteRequest,
  } from '@/api/alert'
  import { MAIL_TEST_REASON_LABEL, testMail } from '@/api/mail'
  import { useI18n, transformI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'MonitorRulePage' })

  type RuleForm = {
    id: number
    name: string
    source: AlertRule['source']
    metric: string
    tag: string
    aggregate: AlertRule['aggregate']
    window_minutes: number | undefined
    comparator: AlertRule['comparator']
    threshold: number | undefined
    for_minutes: number | undefined
    severity: AlertRule['severity']
    silence_minutes: number | undefined
    recover_minutes: number | undefined
    channels: AlertChannel[]
    channel_target: string
    detect_mode: AlertRule['detect_mode']
    detect_param: string
    enabled: boolean
  }

  /** 邮箱粗校验：非空 + 大致邮箱格式；后端仍是权威 */
  const EMAIL_RE = /^[^\s@]+@[^\s@]+\.[^\s@]+$/
  /** v10 `rule_info.html` 的检测参数示例 */
  const DETECT_PARAM_SAMPLE = '{"k":3,"baseline_days":14,"min_sample":7,"min_abs":50}'
  /** v10 指标键字符集（`Monitor.php:420`） */
  const METRIC_RE = /^[A-Za-z0-9_.\-|/]+$/

  const route = useRoute()
  const loading = ref(false)
  const saving = ref(false)
  const rows = ref<AlertRule[]>([])
  const drawerOpen = ref(false)
  const pager = reactive({ page: 1, limit: 20, total: 0 })

  /** 邮件通道连通性测试（`POST /admin/config/mail/test`）：只验证 SMTP 通道本身 */
  const mailTestOpen = ref(false)
  const mailTesting = ref(false)
  const mailTestTo = ref('')

  /** 一键启用推荐规则（照 v10 只启用停用的 metric 规则，返回条数） */
  const enablingRecommended = ref(false)
  async function doEnableRecommended() {
    enablingRecommended.value = true
    try {
      const enabled = await enableRecommendedAlertRules()
      message.success(t('views.monitor.rule.k6e7159') + (enabled > 0 ? ` (${enabled})` : ''))
      await load()
    } catch (e) {
      message.error(e instanceof ApiError ? e.message : t('views.common.loadFailed'))
    } finally {
      enablingRecommended.value = false
    }
  }

  /** v10 新建表单的默认值（`Monitor.php:390-395`） */
  function blankForm(): RuleForm {
    return {
      id: 0,
      name: '',
      source: 'metric',
      metric: '',
      tag: '',
      aggregate: 'avg',
      window_minutes: 5,
      comparator: 'gt',
      threshold: 0,
      for_minutes: 3,
      severity: 2,
      silence_minutes: 30,
      recover_minutes: 3,
      channels: ['notify'],
      channel_target: '',
      detect_mode: 'threshold',
      detect_param: '',
      enabled: true,
    }
  }

  const form = reactive<RuleForm>(blankForm())

  const isAnalytics = computed(() => form.source === 'analytics')
  /** 偏差阈值只有同比/环比用得上（v10 `toggleDetectMode`） */
  const needDeviation = computed(() => isAnalytics.value && (form.detect_mode === 'yoy' || form.detect_mode === 'mom'))

  const pageTitle = computed(() => transformI18n(route.meta?.title as string) || t('views.monitor.rule.alertRules'))

  const metricOptions = computed(() => [
    ...ALERT_METRICS.map((value) => ({ value, label: `${t(`views.monitor.rule.metricOptions.${value}`)} (${value})` })),
    ...ALERT_V10_METRIC_SAMPLES.map((value) => ({ value, label: value })),
  ])
  const analyticsMetricOptions = computed(() => ALERT_ANALYTICS_METRICS.map((value) => ({ value, label: value })))
  const aggregateOptions = computed(() =>
    alertAggregatesFor(form.metric).map((value) => ({ value, label: aggregateLabel(value) })),
  )
  const comparatorOptions = computed(() =>
    ALERT_COMPARATORS.map((value) => ({ value, label: t(`views.monitor.rule.comparatorOptions.${value}`) })),
  )
  const directionOptions = computed(() =>
    (['lt', 'gt'] as const).map((value) => ({ value, label: t(`views.monitor.rule.directionOptions.${value}`) })),
  )
  const detectModeOptions = computed(() =>
    ALERT_DETECT_MODES.map((value) => ({ value, label: t(`views.monitor.rule.detectModeOptions.${value}`) })),
  )
  const severityOptions = computed(() => ALERT_SEVERITIES.map((value) => ({ value, label: severityLabel(value) })))
  const channelOptions = computed(() =>
    ALERT_CHANNELS.map((value) => ({ value, label: t(`views.monitor.rule.channelLabels.${value}`) })),
  )

  const columns = computed(() => [
    { title: t('views.monitor.rule.k870802'), dataIndex: 'name', key: 'name', width: 170 },
    { title: t('views.monitor.rule.k7e6875'), key: 'metric', width: 200 },
    { title: t('views.monitor.rule.item'), key: 'condition', width: 220 },
    { title: t('views.monitor.rule.forMinutes'), key: 'for_minutes', width: 90 },
    { title: t('views.monitor.rule.k0c690b'), key: 'severity', width: 90 },
    { title: t('views.monitor.rule.k9f0fb5'), key: 'channels', width: 200 },
    { title: t('views.monitor.rule.lastValue'), key: 'last_value', width: 100 },
    { title: t('views.common.enable'), key: 'enabled', width: 80 },
    { title: t('views.common.action'), key: 'action', width: 120, fixed: 'right' as const },
  ])

  const pagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.limit,
    total: pager.total,
    showSizeChanger: true,
  }))

  function filterMetric(input: string, option: { value: string; label: string }) {
    const q = input.toLowerCase()
    return option.value.toLowerCase().includes(q) || option.label.toLowerCase().includes(q)
  }

  /** 原生指标显示译名，v10 指标键与运营指标原样显示 */
  function metricLabel(value: string) {
    return (ALERT_METRICS as readonly string[]).includes(value) ? t(`views.monitor.rule.metricOptions.${value}`) : value
  }

  function comparatorLabel(value: string) {
    return t(`views.monitor.rule.comparatorOptions.${value}`)
  }

  /** 原生指标的 count/sum 有译名（观测次数/耗时总和）；v10 六种照 v10 原样显示 */
  function aggregateLabel(value: string) {
    if (value === 'count') return t('views.monitor.rule.aggregateCount')
    if (value === 'sum' && isAlertNativeMetric(form.metric)) return t('views.monitor.rule.aggregateSum')
    return value
  }

  function severityLabel(value: number) {
    return t(`views.monitor.rule.severityOptions.${value}`)
  }

  function severityColor(value: number) {
    if (value === 3) return 'red'
    if (value === 2) return 'orange'
    return 'default'
  }

  /** 条件列：metric 规则 `avg(5m) > 80`；analytics 规则 `检测方式 · 方向` */
  function conditionText(rule: AlertRule) {
    if (rule.source === 'analytics') {
      const mode = t(`views.monitor.rule.detectModeOptions.${rule.detect_mode}`)
      const dir = t(`views.monitor.rule.directionOptions.${rule.comparator === 'gt' || rule.comparator === 'gte' ? 'gt' : 'lt'}`)
      return `${mode} · ${dir}`
    }
    const agg = isAlertNativeMetric(rule.metric) ? (rule.aggregate === 'sum' ? t('views.monitor.rule.aggregateSum') : t('views.monitor.rule.aggregateCount')) : rule.aggregate
    return `${agg}(${rule.window_minutes}m) ${comparatorLabel(rule.comparator)} ${rule.threshold}`
  }

  function isInRange(value: unknown, min: number, max: number): value is number {
    return typeof value === 'number' && Number.isFinite(value) && value >= min && value <= max
  }

  async function load() {
    loading.value = true
    try {
      const page = await fetchAlertRuleList({ page: pager.page, limit: pager.limit })
      rows.value = page.list
      pager.total = page.total
      pager.page = page.page
      pager.limit = page.limit
    } catch (e) {
      message.error(e instanceof ApiError ? e.message : t('views.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  function onTableChange(pag: TablePaginationConfig) {
    pager.page = pag.current || 1
    pager.limit = pag.pageSize || pager.limit
    load()
  }

  function resetForm() {
    Object.assign(form, blankForm())
  }

  function fillForm(rule: AlertRule) {
    Object.assign(form, {
      id: rule.id,
      name: rule.name ?? '',
      source: rule.source,
      metric: rule.metric ?? '',
      tag: rule.tag ?? '',
      aggregate: rule.aggregate,
      window_minutes: rule.window_minutes,
      comparator: rule.comparator,
      threshold: rule.threshold,
      for_minutes: rule.for_minutes,
      severity: rule.severity,
      silence_minutes: rule.silence_minutes,
      recover_minutes: rule.recover_minutes,
      channels: [...rule.channels],
      channel_target: rule.channel_target ?? '',
      detect_mode: rule.detect_mode,
      detect_param: rule.detect_param ?? '',
      enabled: Number(rule.enabled) === 1,
    })
  }

  /** 指标联动：当前聚合不在该指标可选范围内时换成缺省聚合 */
  function onMetricChange() {
    if (!alertAggregatesFor(form.metric).includes(form.aggregate)) {
      form.aggregate = alertDefaultAggregate(form.metric) as RuleForm['aggregate']
    }
  }

  /** 数据源切换：analytics 缺省 zscore / 暴跌；切回 metric 时检测模式恒为 threshold */
  function onSourceChange() {
    form.metric = ''
    if (isAnalytics.value) {
      form.detect_mode = 'zscore'
      form.comparator = 'lt'
      form.window_minutes = 60
    } else {
      form.detect_mode = 'threshold'
      form.detect_param = ''
      form.comparator = 'gt'
      form.window_minutes = 5
      form.aggregate = 'avg'
    }
  }

  function openCreate() {
    resetForm()
    drawerOpen.value = true
  }

  async function openEdit(record: AlertRule) {
    resetForm()
    try {
      fillForm(await fetchAlertRule(record.id))
    } catch {
      fillForm(record)
    }
    drawerOpen.value = true
  }

  /** `invalidRange` 词条：`{field} 需在 {min}-{max} 之间` */
  function invalidRange(field: string, min: number, max: number) {
    return t('views.monitor.rule.invalidRange', { field, min, max })
  }

  /**
   * 提交前自检：只拦本地就能判定的非法值，后端仍是权威。命中第一条即返回提示文案，调用方警告后不发请求。
   */
  function validateForm(): string | null {
    const name = form.name.trim()
    const metric = form.metric.trim()
    const target = form.channel_target.trim()
    const nameLabel = t('views.monitor.rule.k870802')
    const metricLabelText = t('views.monitor.rule.k7e6875')

    if (!name) return t('views.monitor.rule.required', { field: nameLabel })
    if (!metric) return t('views.monitor.rule.required', { field: metricLabelText })
    if (name.length > ALERT_LIMITS.name.maxLength) return invalidRange(nameLabel, 1, ALERT_LIMITS.name.maxLength)
    if (metric.length > ALERT_LIMITS.metric.maxLength || !METRIC_RE.test(metric)) return t('views.monitor.rule.invalidMetric')
    if (form.tag.trim().length > ALERT_LIMITS.tag.maxLength) return invalidRange(t('views.monitor.rule.tagLabel'), 0, ALERT_LIMITS.tag.maxLength)

    const minutes = ALERT_LIMITS.minutes
    const checks: Array<[unknown, string, number, number]> = [
      [form.silence_minutes, t('views.monitor.rule.silence'), minutes.min, minutes.max],
      [form.recover_minutes, t('views.monitor.rule.recover'), minutes.min, minutes.max],
      [form.threshold, t(isAnalytics.value ? 'views.monitor.rule.deviation' : 'views.monitor.event.threshold'), ALERT_LIMITS.threshold.min, ALERT_LIMITS.threshold.max],
    ]
    if (!isAnalytics.value) {
      checks.push(
        [form.window_minutes, t('views.monitor.rule.windowMinutes'), ALERT_LIMITS.window_minutes.min, ALERT_LIMITS.window_minutes.max],
        [form.for_minutes, t('views.monitor.rule.forMinutes'), minutes.min, minutes.max],
      )
    }
    for (const [value, label, min, max] of checks) {
      if (!isInRange(value, min, max)) return invalidRange(label, min, max)
    }
    if (isAnalytics.value && form.detect_param.trim() !== '') {
      let parsed: unknown = null
      try {
        parsed = JSON.parse(form.detect_param)
      } catch {
        parsed = null
      }
      if (parsed === null || typeof parsed !== 'object' || Array.isArray(parsed)) return t('views.monitor.rule.invalidDetectParam')
    }
    // mail 收件人可留空；填了就必须是邮箱。
    if (form.channels.includes('mail') && target !== '' && (target.length > ALERT_LIMITS.channel_target.maxLength || !EMAIL_RE.test(target))) {
      return t('views.monitor.rule.invalidEmail')
    }
    return null
  }

  function buildPayload(): AlertRuleWriteRequest {
    const common: AlertRuleWriteRequest = {
      name: form.name.trim(),
      source: form.source,
      metric: form.metric.trim(),
      comparator: form.comparator,
      severity: form.severity,
      silence_minutes: Number(form.silence_minutes),
      recover_minutes: Number(form.recover_minutes),
      channels: [...form.channels],
      channel_target: form.channels.includes('mail') ? form.channel_target.trim() : '',
      enabled: form.enabled ? 1 : 0,
    }
    if (isAnalytics.value) {
      // 持续恒为 0、聚合恒为 last 由后端写死；阈值只有同比/环比当「偏差」用。
      return {
        ...common,
        detect_mode: form.detect_mode === 'threshold' ? 'zscore' : form.detect_mode,
        detect_param: form.detect_param.trim(),
        threshold: needDeviation.value ? Number(form.threshold) : 0,
      }
    }
    return {
      ...common,
      tag: form.tag.trim(),
      aggregate: form.aggregate,
      window_minutes: Number(form.window_minutes),
      threshold: Number(form.threshold),
      for_minutes: Number(form.for_minutes),
    }
  }

  async function submitDrawer() {
    const warning = validateForm()
    if (warning) {
      message.warning(warning)
      return
    }
    saving.value = true
    try {
      const payload = buildPayload()
      if (form.id) await updateAlertRule(form.id, payload)
      else await createAlertRule(payload)
      message.success(t('views.monitor.rule.saveOk'))
      drawerOpen.value = false
      await load()
    } catch (e) {
      message.error(e instanceof ApiError ? e.message : t('views.common.saveFailed'))
    } finally {
      saving.value = false
    }
  }

  async function toggleEnabled(record: AlertRule, checked: boolean) {
    const previous = Number(record.enabled) === 1 ? 1 : 0
    record.enabled = checked ? 1 : 0
    try {
      await setAlertRuleEnabled(record.id, checked)
    } catch (e) {
      record.enabled = previous
      message.error(e instanceof ApiError ? e.message : t('views.common.operateFailed'))
    }
  }

  function removeRule(record: AlertRule) {
    Modal.confirm({
      title: t('views.monitor.rule.k3ffe10'),
      okType: 'danger',
      async onOk() {
        try {
          await deleteAlertRule(record.id)
          message.success(t('views.common.deleteSuccess'))
          await load()
        } catch (e) {
          message.error(e instanceof ApiError ? e.message : t('views.common.deleteFailed'))
          throw e
        }
      },
    })
  }

  /** 打开时带出已有规则里的收件邮箱，省得每次手打 */
  function openMailTest() {
    if (!mailTestTo.value) {
      const first = rows.value.find((r) => r.channel_target)
      if (first) mailTestTo.value = String(first.channel_target)
    }
    mailTestOpen.value = true
  }

  async function doMailTest() {
    const to = mailTestTo.value.trim()
    if (!to) {
      message.warning(t('views.monitor.rule.required', { field: t('views.monitor.rule.channelTarget') }))
      return
    }
    if (!EMAIL_RE.test(to)) {
      message.warning(t('views.monitor.rule.invalidEmail'))
      return
    }
    mailTesting.value = true
    try {
      const res = await testMail(to)
      const label = MAIL_TEST_REASON_LABEL[res.reason] || res.reason
      if (res.ok) message.success(t('views.system.configemail.testSent', { reason: label }))
      else message.error(t('views.system.configemail.testFailReason', { reason: label }))
      mailTestOpen.value = false
    } catch (e) {
      message.error(e instanceof ApiError ? e.message : t('views.system.configemail.testFailed'))
    } finally {
      mailTesting.value = false
    }
  }

  onMounted(() => {
    load()
  })
</script>

<style scoped>
  .mac-monitor-rule__toolbar {
    display: flex;
    flex-direction: column;
    gap: 12px;
    margin-bottom: 16px;
  }

  .mac-monitor-rule__hint {
    margin: 6px 0 0;
    color: rgba(0, 0, 0, 0.45);
    font-size: 12px;
  }

  .mac-monitor-rule__danger {
    color: #ff4d4f;
  }

  .mac-monitor-rule__hint {
    margin-top: 8px;
    color: rgba(0, 0, 0, 0.45);
    font-size: 12px;
  }

  .mac-monitor-rule__sub {
    color: rgba(0, 0, 0, 0.45);
    font-size: 12px;
  }

  .mac-monitor-rule__warn {
    margin-top: 8px;
    color: #ff5722;
    font-size: 12px;
  }

  .mac-monitor-rule__alert {
    margin-bottom: 12px;
  }

  .mac-monitor-rule__muted {
    color: rgba(0, 0, 0, 0.25);
  }
</style>
