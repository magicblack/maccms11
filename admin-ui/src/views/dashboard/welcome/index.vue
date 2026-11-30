<template>
  <MacPageShell :loading="loading" :show-footer="false" :list="false" hide-title>
    <div class="mac-welcome" data-testid="welcome-dashboard">
      <a-row :gutter="[16, 16]" class="mac-welcome__stats">
        <a-col v-for="card in statCards" :key="card.key" :xs="24" :sm="12" :xl="6">
          <div class="mac-welcome__stat-card">
            <div class="mac-welcome__stat-icon" :style="{ color: card.color }">
              <component :is="card.icon" />
            </div>
            <div class="mac-welcome__stat-body">
              <div class="mac-welcome__stat-label">{{ card.label }}</div>
              <div
                class="mac-welcome__stat-value"
                :class="{ 'mac-welcome__stat-value--compact': card.compact }"
              >
                {{ card.value }}
              </div>
              <a-alert
                v-if="card.key === 'visit' && dashboard?.analytics_table_missing === 1"
                type="error"
                banner
                class="mac-welcome__stat-tip"
              >
                <template #message>
                  {{ $t('views.dashboard.welcome.k86c0d7') }}
                  <router-link to="/mac/10/database/index">{{ $t('views.dashboard.welcome.kc2a1bb') }}</router-link>
                </template>
              </a-alert>
              <a-alert
                v-else-if="card.key === 'visit' && dashboard?.analytics_enabled === 0"
                type="warning"
                banner
                class="mac-welcome__stat-tip"
              >
                <template #message>
                  {{ $t('views.dashboard.welcome.k914208') }}
                  <router-link to="/mac/2/system/configanalytics">{{ $t('views.dashboard.welcome.visitStatConfig') }}</router-link>
                </template>
              </a-alert>
            </div>
          </div>
        </a-col>
      </a-row>

      <a-card v-if="!summaryForbidden" size="small" class="mac-welcome__card mac-welcome__summary" :title="$t('views.dashboard.welcome.k4a92ae')" data-testid="welcome-summary">
        <template #extra>
          <span v-if="summaryTimeText" class="mac-welcome__summary-time">{{ summaryTimeText }}</span>
        </template>
        <a-alert
          v-if="summaryError"
          type="error"
          banner
          class="mac-welcome__summary-alert"
          :message="summaryError"
        />
        <a-alert
          v-else-if="summaryNotGenerated"
          type="info"
          banner
          class="mac-welcome__summary-alert"
          :message="$t('views.dashboard.welcome.k1ba466')"
        />
        <template v-else>
          <div class="mac-welcome__metrics">
            <div v-for="item in summaryMetrics" :key="item.key" class="mac-welcome__metric">
              <span class="mac-welcome__metric-icon" :style="{ color: item.color }">
                <component :is="item.icon" />
              </span>
              <div class="mac-welcome__metric-body">
                <div class="mac-welcome__metric-label">{{ item.label }}</div>
                <div
                  class="mac-welcome__metric-value"
                  :class="{ 'mac-welcome__metric-value--empty': item.value === null }"
                >
                  {{ item.value === null ? $t('views.dashboard.welcome.noData') : item.value }}
                </div>
              </div>
            </div>
          </div>

          <div class="mac-welcome__divider" />

          <div class="mac-welcome__metrics mac-welcome__metrics--runtime">
            <div v-for="item in runtimeMetrics" :key="item.key" class="mac-welcome__metric">
              <span class="mac-welcome__metric-icon" :style="{ color: item.color }">
                <component :is="item.icon" />
              </span>
              <div class="mac-welcome__metric-body">
                <div class="mac-welcome__metric-label">{{ item.label }}</div>
                <div
                  class="mac-welcome__metric-value mac-welcome__metric-value--text"
                  :class="{ 'mac-welcome__metric-value--empty': item.empty }"
                >
                  {{ item.value }}
                </div>
              </div>
            </div>
          </div>
        </template>
      </a-card>

      <a-row :gutter="[16, 16]" class="mac-welcome__panels">
        <a-col :xs="24" :xl="8">
          <a-card size="small" class="mac-welcome__card" :title="$t('views.dashboard.welcome.systemStatus')">
            <template #extra>
              <a-tag color="success">Good</a-tag>
            </template>
            <div class="mac-welcome__gauge-row">
              <div class="mac-welcome__gauge mac-welcome__gauge--cpu">
                <span class="mac-welcome__gauge-label">CPU</span>
                <span class="mac-welcome__gauge-value">{{ formatPercent(os?.cpu_usage) }}</span>
              </div>
              <div class="mac-welcome__gauge mac-welcome__gauge--ram">
                <span class="mac-welcome__gauge-label">RAM</span>
                <span class="mac-welcome__gauge-value">{{ formatPercent(os?.mem_usage) }}</span>
              </div>
            </div>
            <ul class="mac-welcome__meta-list">
              <li>
                <span>{{ $t('views.dashboard.welcome.kc6a821') }}</span>
                <span>{{ formatMemDetail(os?.mem_used, os?.mem_total) }}</span>
              </li>
              <li>
                <span>{{ $t('views.dashboard.welcome.actionSystem') }}</span>
                <span>{{ runtime?.php_os }} ({{ runtime?.server_software }})</span>
              </li>
              <li>
                <span>{{ $t('views.dashboard.welcome.k190980') }}</span>
                <span>{{ runtime?.http_host }}</span>
              </li>
              <li>
                <span>{{ $t('views.dashboard.welcome.kd07c12') }}</span>
                <span>{{ runtime?.max_upload }}</span>
              </li>
              <li>
                <span>{{ $t('views.dashboard.welcome.k2e4a18') }}</span>
                <span>{{ runtime?.server_date }}</span>
              </li>
              <li>
                <span>{{ $t('views.dashboard.welcome.phpVersion') }}</span>
                <span>{{ runtime?.php_version }}</span>
              </li>
              <li>
                <span>ThinkPHP</span>
                <span>{{ runtime?.thinkphp_version }}</span>
              </li>
              <li>
                <span>{{ $t('views.dashboard.welcome.k1237b3') }}</span>
                <span>{{ versionCode }}</span>
              </li>
            </ul>
          </a-card>
        </a-col>

        <a-col :xs="24" :xl="8">
          <a-card size="small" class="mac-welcome__card" :title="$t('views.dashboard.welcome.kf5d14e')">
            <template #extra>
              <a-tooltip :title="$t('views.dashboard.welcome.k36dcf3')">
                <QuestionCircleOutlined class="mac-welcome__hint" />
              </a-tooltip>
            </template>
            <ul v-if="diskEntries.length" class="mac-welcome__disk-list">
              <li v-for="(item, idx) in diskEntries" :key="item.name">
                <div class="mac-welcome__disk-head">
                  <span class="mac-welcome__disk-dot" :style="{ background: diskColors[idx % diskColors.length] }" />
                  <span class="mac-welcome__disk-name">
                    {{ item.name }}<template v-if="os?.os_name === 'WINDOWS'">:/</template>
                  </span>
                  <span class="mac-welcome__disk-pct">{{ item.percent }}%</span>
                </div>
                <a-tooltip :title="`${roundGb(item.free)} GB / ${roundGb(item.total)} GB`">
                  <a-progress
                    :percent="item.percent"
                    :show-info="false"
                    :stroke-color="diskColors[idx % diskColors.length]"
                    size="small"
                  />
                </a-tooltip>
              </li>
            </ul>
            <a-empty v-else :description="$t('views.dashboard.welcome.k394a82')" />
            <a-alert
              v-if="showOsGuide"
              type="info"
              show-icon
              class="mac-welcome__os-guide"
              :message="$t('views.dashboard.welcome.k265258')"
            />
          </a-card>
        </a-col>

        <a-col :xs="24" :xl="8">
          <a-card size="small" class="mac-welcome__card" :title="$t('views.dashboard.welcome.k65ebc6')">
            <div class="mac-welcome__reg-head">
              <div class="mac-welcome__reg-total">{{ regSum }}</div>
              <!-- 涨幅优先取趋势快照（口径=今日较昨日），快照未生成时回落 v10 payload，都拿不到不显示 -->
              <div
                v-if="regTrendPercent !== null"
                class="mac-welcome__reg-trend"
                :class="regTrendUp ? 'mac-welcome__reg-trend--up' : 'mac-welcome__reg-trend--down'"
              >
                <ArrowUpOutlined v-if="regTrendUp" />
                <ArrowDownOutlined v-else />
                <span>{{ $t('views.dashboard.welcome.k2c1186') }} {{ regTrendPercent.text }}%</span>
              </div>
            </div>
            <ul class="mac-welcome__reg-list">
              <li>
                <span><i class="mac-welcome__legend mac-welcome__legend--blue" />{{ $t('views.dashboard.welcome.ke85c4d') }}</span>
                <span>{{ trends?.users?.total ?? dashboard?.user_count ?? '0' }}</span>
              </li>
              <li>
                <span><i class="mac-welcome__legend mac-welcome__legend--purple" />{{ $t('views.dashboard.welcome.alreadyAuditUser') }}</span>
                <span>{{ trends?.users?.active ?? dashboard?.user_active_count ?? '0' }}</span>
              </li>
            </ul>
            <VChart class="mac-welcome__spark" :option="regChartOption" autoresize />
          </a-card>
        </a-col>
      </a-row>

      <a-card size="small" class="mac-welcome__card mac-welcome__visit-card" :title="$t('views.dashboard.welcome.kb9f1f1')">
        <template #extra>
          <div class="mac-flex-wrap mac-welcome__visit-extra">
            <a-range-picker
              v-model:value="visitRange"
              value-format="YYYY-MM-DD"
              size="small"
              :disabled-date="disableFutureDate"
              :allow-clear="false"
              style="width: 236px"
              @change="onVisitRangeChange"
            />
            <a-alert v-if="dashboard?.analytics_enabled === 0" type="warning" banner>
              <template #message>
                {{ $t('views.dashboard.welcome.k7a06c3') }}
                <router-link to="/mac/2/system/configanalytics">{{ $t('views.dashboard.welcome.ka532be') }}</router-link>
              </template>
            </a-alert>
          </div>
        </template>
        <div class="mac-welcome__visit-body">
          <div class="mac-welcome__visit-summary">
            <div class="mac-welcome__visit-sum">{{ visitSum }}</div>
            <div
              v-if="visitTrendPercent !== null"
              class="mac-welcome__visit-trend"
              :title="$t('views.dashboard.welcome.visitTrendTip')"
              :class="visitTrendUp ? 'mac-welcome__visit-trend--up' : 'mac-welcome__visit-trend--down'"
            >
              <ArrowUpOutlined v-if="visitTrendUp" />
              <ArrowDownOutlined v-else />
              <span>{{ visitTrendPercent.text }}%</span>
            </div>
            <div class="mac-welcome__visit-legend">
              <i class="mac-welcome__legend mac-welcome__legend--blue" />
              {{ $t('views.dashboard.welcome.k73bd3b') }}
            </div>
          </div>
          <VChart class="mac-welcome__chart" :option="visitChartOption" autoresize />
        </div>
      </a-card>

      <a-card size="small" class="mac-welcome__card" :title="$t('views.dashboard.welcome.kaf561b')">
        <template #extra>
          <a-select
            v-model:value="spiderType"
            size="small"
            style="width: 120px"
            :options="spiderOptions"
            @change="loadSpider"
          />
        </template>
        <VChart class="mac-welcome__chart mac-welcome__chart--spider" :option="spiderChartOption" autoresize />
      </a-card>

      <a-alert
        v-if="updateSql"
        type="warning"
        show-icon
        class="mac-welcome__db-alert"
        :message="$t('views.dashboard.welcome.k52e7ff')"
        :description="$t('views.dashboard.welcome.k162255')"
      />

      <!-- ：官方安全更新状态与操作。GET 只读；安装/策略按钮仅为便利，
           后端按 update.install / update.policy 二次校验，隐藏按钮不构成授权。 -->
      <a-card
        v-if="updateStatus"
        size="small"
        class="mac-welcome__card"
        data-testid="welcome-update-status"
        :title="$t('views.dashboard.welcome.update.title')"
      >
        <template #extra>
          <a-tag v-if="updateStatus.severity === 'security'" color="red">
            {{ $t('views.dashboard.welcome.update.security') }}
          </a-tag>
          <a-tag v-else-if="updateStatus.severity === 'normal'">{{ $t('views.dashboard.welcome.update.normal') }}</a-tag>
        </template>
        <a-space direction="vertical" style="width: 100%">
          <div>
            <strong>{{ updateStatus.current_version }}</strong>
            <span v-if="updateStatus.latest_version && updateStatus.latest_version !== updateStatus.current_version">
              → {{ updateStatus.latest_version }}
            </span>
          </div>
          <div class="mac-welcome__summary-time">
            {{ updateStateText }}
            <span v-if="updateStatus.last_checked_at"> · {{ $t('views.dashboard.welcome.update.lastChecked', { time: updateStatus.last_checked_at }) }}</span>
          </div>
          <a-alert
            v-if="updateErrorText"
            type="error"
            banner
            :message="updateErrorText"
          />
          <a-alert
            v-if="updateStatus.auto_install_security"
            type="info"
            show-icon
            data-testid="welcome-update-auto-on"
            :message="$t('views.dashboard.welcome.update.autoInstallHint')"
          />
          <div v-if="updateStatus.last_auto_install" class="mac-welcome__summary-time" data-testid="welcome-update-last-auto">
            {{ $t('views.dashboard.welcome.update.autoInstallLast', {
              version: updateStatus.last_auto_install.version,
              time: updateStatus.last_auto_install.installed_at ?? '',
            }) }}
          </div>
          <a-space wrap>
            <a-button
              v-if="hasPermission('update.check')"
              size="small"
              :loading="updateBusy"
              data-testid="welcome-update-check"
              @click="onRefreshUpdate"
            >
              {{ $t('views.dashboard.welcome.update.check') }}
            </a-button>
            <a-button
              v-if="hasPermission('update.install') && updateHasTarget"
              type="primary"
              size="small"
              :disabled="updateBusy"
              data-testid="welcome-update-install"
              @click="onInstallUpdate"
            >
              {{ $t('views.dashboard.welcome.update.install') }}
            </a-button>
            <a-button
              v-if="hasPermission('update.install') && updateStatus.install_task_id && updateCancelable"
              size="small"
              :disabled="updateBusy"
              @click="onCancelUpdate"
            >
              {{ $t('views.dashboard.welcome.update.cancel') }}
            </a-button>
            <span class="mac-welcome__update-policy">
              <a-switch
                v-if="hasPermission('update.policy')"
                size="small"
                :checked="updateStatus.auto_install_security"
                :disabled="updateBusy"
                data-testid="welcome-update-policy"
                @change="onPolicyChange"
              />
              <span class="mac-welcome__update-policy-label">{{ $t('views.dashboard.welcome.update.autoInstall') }}</span>
              <a-tag
                :color="updateStatus.auto_install_security ? 'green' : 'default'"
                data-testid="welcome-update-policy-state"
              >
                {{ $t(updateStatus.auto_install_security
                  ? 'views.dashboard.welcome.update.autoInstallOn'
                  : 'views.dashboard.welcome.update.autoInstallOff') }}
              </a-tag>
            </span>
          </a-space>
        </a-space>
      </a-card>

      <!-- ：有待执行的数据库迁移时提示并可一键执行（仅超级管理员能读到，其余 403 静默） -->
      <a-alert
        v-if="migration && (migration.pending > 0 || migrationBusy || migration.run?.status === 'failed')"
        :type="migration.run?.status === 'failed' ? 'error' : 'warning'"
        show-icon
        class="mac-welcome__db-alert"
        data-testid="welcome-migration-tip"
        :message="$t('views.dashboard.welcome.migrationPending', { n: migration.pending })"
      >
        <template #description>
          <a-space direction="vertical" style="width: 100%">
            <span v-if="migrationBusy">{{ $t('views.dashboard.welcome.migrationRunning') }}</span>
            <pre v-if="migration.run?.status === 'failed'" class="mac-welcome__migration-output">{{ migration.run.output }}</pre>
            <a-button
              v-if="migration.pending > 0"
              type="primary"
              size="small"
              :loading="migrationBusy"
              data-testid="welcome-migration-run"
              @click="runMigrations"
            >
              {{ $t('views.dashboard.welcome.migrationRun') }}
            </a-button>
          </a-space>
        </template>
      </a-alert>
      <a-alert
        v-else-if="migrationDoneTip"
        type="success"
        show-icon
        closable
        class="mac-welcome__db-alert"
        data-testid="welcome-migration-done"
        :message="$t('views.dashboard.welcome.migrationDone')"
      />
    </div>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
  import { Modal, message } from 'ant-design-vue'
  import VChart from 'vue-echarts'
  import { use } from 'echarts/core'
  import { CanvasRenderer } from 'echarts/renderers'
  import { LineChart } from 'echarts/charts'
  import {
    GridComponent,
    TooltipComponent,
  } from 'echarts/components'
  import {
    ArrowDownOutlined,
    ArrowUpOutlined,
    AppstoreOutlined,
    ClockCircleOutlined,
    CloudDownloadOutlined,
    CloudServerOutlined,
    EyeOutlined,
    FileTextOutlined,
    GlobalOutlined,
    PictureOutlined,
    QuestionCircleOutlined,
    SearchOutlined,
    TeamOutlined,
    UnorderedListOutlined,
    UserAddOutlined,
    UserOutlined,
    VideoCameraOutlined,
    WalletOutlined,
  } from '@ant-design/icons-vue'
  import dayjs, { type Dayjs } from 'dayjs'
  import { ApiError } from '@/adapters/http'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import {
    defaultAnalyticsRange,
    fetchAnalyticsEvents,
    rangeDays,
  } from '@/api/analytics'
  import {
    DASHBOARD_CONTENT_ITEMS,
    fetchDashboardSummary,
    fetchDashboardWelcome,
    type DashboardWelcome,
    fetchDashboardTrends,
    formatBytes,
    metricValue,
    sumQueueBacklog,
    type DashboardSummary,
    type DashboardTrends,
  } from '@/api/dashboard'
  import { useI18n } from '@/hooks/useI18n'
  import {
    fetchSystemAbout,
    fetchSystemMigrations,
    fetchSystemResources,
    fetchSystemUpdateCheck,
    fetchUpdateStatus,
    refreshUpdate,
    installUpdate,
    cancelUpdate,
    setUpdatePolicy,
    runSystemMigrations,
    type SystemMigrationStatus,
    type UpdateStatus,
  } from '@/api/system'
  import { hasPermission } from '@/permission'
  import { regChangePercent, visitChangePercent, type PercentChange } from './visitChange'
  import { bytesToMb, memDetailText } from './memDetail'

  const { t } = useI18n()

  use([CanvasRenderer, LineChart, GridComponent, TooltipComponent])

  defineOptions({ name: 'DashboardWelcome' })

  /* v10 欢迎页 payload 的本地形态：取数模块已随 v10 兼容层删除，v11 端点就绪后接回；
     当前只为让既有模板与计算属性的绑定可编译，取值停留在下列初始空值。 */
  type DiskTuple = [number, number, number]

  type WelcomeOsData = {
    os_name: string
    cpu_usage?: number
    mem_usage?: number
    mem_used?: number
    mem_total?: number
    disk_datas: Record<string, DiskTuple>
  }

  type WelcomeDashboardMetrics = {
    today_visit_count: string
    today_money_get: string
    analytics_enabled: number
    analytics_table_missing: number
    raise_visit_user_today: string
    user_count: string
    user_active_count: string
    raise_reg_user_today: string
  }

  type WelcomeRuntimeInfo = {
    php_os: string
    server_software: string
    http_host: string
    max_upload: string
    server_date: string
    php_version: string
    thinkphp_version: string
  }

  /** 欢迎页端点：本日入金、访问 UV（逐日零填充）、蜘蛛趋势、上次登录 */
  const welcome = ref<DashboardWelcome | null>(null)

  type WelcomeSpiderType = string

  const loading = ref(false)
  const dashboard = ref<WelcomeDashboardMetrics | null>(null)
  const trends = ref<DashboardTrends | null>(null)
  const os = ref<WelcomeOsData | null>(null)
  const runtime = ref<WelcomeRuntimeInfo | null>(null)
  const showOsGuide = ref(false)
  const versionCode = ref('—')
  const updateSql = ref(false)
  const lastLoginTime = ref('—')
  const lastLoginIp = ref('—')
  const summary = ref<DashboardSummary | null>(null)
  const summaryError = ref('')
  const summaryForbidden = ref(false)

  const regDays = ref<string[]>([])
  const regCounts = ref<number[]>([])
  const regSum = ref<string>('0')
  const visitDays = ref<string[]>([])
  const visitCounts = ref<number[]>([])
  const visitSum = ref('0')
  const visitRange = ref<[string, string]>(defaultVisitRange())

  const spiderType = ref<WelcomeSpiderType>('Google')
  const spiderDays = ref<string[]>([])
  const spiderValues = ref<number[]>([])

  const diskColors = ['#2563eb', '#14b8a6', '#ea580c', '#fde047', '#22c55e', '#8b5cf6']
  let statusTimer: ReturnType<typeof setInterval> | null = null

  /* 蜘蛛类型下拉：引擎列表由后端下发（v10 botlist() 的 11 个） */
  const spiderOptions = computed(() => Object.keys(welcome.value?.spiders.series ?? {}).map((v) => ({ label: v, value: v })))

  const statCards = computed(() => [
    {
      key: 'visit',
      label: t('views.dashboard.welcome.k0b99d2'),
      value: String(welcome.value?.visits.find((v) => v.date === dayjs().format('YYYY-MM-DD'))?.uv ?? dashboard.value?.today_visit_count ?? '0'),
      icon: EyeOutlined,
      color: '#3b82f6',
    },
    {
      key: 'money',
      label: t('views.dashboard.welcome.k4c6091'),
      value: welcome.value?.today_income ?? dashboard.value?.today_money_get ?? '0.00',
      icon: WalletOutlined,
      color: '#40cc92',
    },
    {
      key: 'login_time',
      label: t('views.dashboard.welcome.k7d3f01'),
      value: lastLoginTime.value,
      icon: ClockCircleOutlined,
      color: '#8b5cf6',
      compact: true,
    },
    {
      key: 'login_ip',
      label: t('views.dashboard.welcome.k0d7304'),
      value: lastLoginIp.value,
      icon: GlobalOutlined,
      color: '#f59e0b',
    },
  ])

  const diskEntries = computed(() => {
    const map = os.value?.disk_datas || {}
    return Object.entries(map).map(([name, tuple]) => {
      const used = tuple[0] || 0
      const total = tuple[1] || 0
      const percent = tuple[2] || 0
      return { name, used, total, percent, free: Math.max(total - used, 0) }
    })
  })

  const regTrendUp = computed(() => (regTrendPercent.value?.value ?? 0) > 0)
  const visitTrendUp = computed(() => (visitTrendPercent.value?.value ?? 0) > 0)

  const regChartOption = computed(() =>
    sparklineOption(regDays.value, regCounts.value, '#9333ea'),
  )

  const visitChartOption = computed(() =>
    areaChartOption(visitDays.value, visitCounts.value, '#2563eb'),
  )

  const spiderChartOption = computed(() =>
    areaChartOption(spiderDays.value, spiderValues.value, '#16a34a', true),
  )

  /** 指标「没统计成功」与「确实是 0」要分开显示，不能一律渲染成 0；用函数取词以跟随当前语言 */
  function noDataText() {
    return t('views.dashboard.welcome.noData')
  }

  const summaryTimeText = computed(() =>
    summary.value?.generated_at ? t('views.dashboard.welcome.updatedAt', { time: summary.value.generated_at }) : '',
  )

  const summaryNotGenerated = computed(() => !!summary.value && !summary.value.generated_at)

  function toMetricText(value: number | null) {
    return value === null ? noDataText() : value.toLocaleString()
  }

  /** 内容与会员合成一排：7 个指标等分铺满，不留半行空档 */
  const CONTENT_ICONS = {
    vod: VideoCameraOutlined,
    art: FileTextOutlined,
    manga: PictureOutlined,
    actor: UserOutlined,
    topic: AppstoreOutlined,
  } as const

  const CONTENT_LABEL_KEYS: Record<string, string> = {
    vod: 'views.dashboard.welcome.contentVod',
    art: 'views.dashboard.welcome.contentArt',
    manga: 'views.dashboard.welcome.contentManga',
    actor: 'views.dashboard.welcome.contentActor',
    topic: 'views.dashboard.welcome.contentTopic',
  }

  /** 内容指标名取自 api 层常量（后端契约），文案在本组件按当前语言渲染 */
  function contentLabel(key: string, fallback: string): string {
    const k = CONTENT_LABEL_KEYS[key]
    return k ? t(k) : fallback
  }

  const summaryMetrics = computed(() => {
    const snap = summary.value
    return [
      ...DASHBOARD_CONTENT_ITEMS.map((def) => ({
        key: def.key,
        label: contentLabel(def.key, def.label),
        icon: CONTENT_ICONS[def.key],
        color: '#40cc92',
        value: metricValue(snap?.content_counts?.[def.key]),
      })),
      {
        key: 'member_total',
        label: t('views.dashboard.welcome.k21f28f'),
        icon: TeamOutlined,
        color: '#3b82f6',
        value: metricValue(snap?.member?.total),
      },
      {
        key: 'member_new_today',
        label: t('views.dashboard.welcome.k7439d7'),
        icon: UserAddOutlined,
        color: '#3b82f6',
        value: metricValue(snap?.member?.new_today),
      },
    ]
  })

  /** 运行状态是文字型指标（可能带「·」），单独一排，与上面用分隔线分开 */
  const runtimeMetrics = computed(() =>
    [
      { key: 'queue', label: t('views.dashboard.welcome.k52cd51'), icon: UnorderedListOutlined, color: '#f59e0b', value: queueBacklogText.value },
      { key: 'collect', label: t('views.dashboard.welcome.k7ebcc1'), icon: CloudDownloadOutlined, color: '#8b5cf6', value: collectRunningText.value },
      { key: 'meili', label: t('views.dashboard.welcome.ke32e47'), icon: SearchOutlined, color: '#2563eb', value: meiliText.value },
      { key: 'storage', label: t('views.dashboard.welcome.k74cef1'), icon: CloudServerOutlined, color: '#14b8a6', value: objectStorageText.value },
    ].map((item) => ({ ...item, empty: item.value === noDataText() })),
  )

  const queueBacklogText = computed(() => toMetricText(sumQueueBacklog(summary.value?.queue_backlog)))
  const collectRunningText = computed(() => toMetricText(metricValue(summary.value?.collect_running)))

  const meiliText = computed(() => {
    const meili = summary.value?.meili
    if (!meili || !meili.available) return noDataText()
    if (!meili.enabled) return t('views.dashboard.welcome.unEnable')
    if (meili.reindexing) return t('views.dashboard.welcome.k2a7001')
    if (meili.health && meili.health.ok === false) return t('views.dashboard.welcome.exception')
    const docs = meili.stats?.number_of_documents
    return typeof docs === 'number'
      ? t('views.dashboard.welcome.normalDocs', { docs: docs.toLocaleString() })
      : t('views.dashboard.welcome.kfd6e80')
  })

  const objectStorageText = computed(() => {
    const storage = summary.value?.object_storage
    if (!storage || !storage.available) return noDataText()
    const size = formatBytes(storage.bytes)
    const parts: string[] = []
    if (typeof storage.object_count === 'number') {
      parts.push(t('views.dashboard.welcome.objectCount', { count: storage.object_count.toLocaleString() }))
    }
    if (size) {
      parts.push(storage.approximate ? t('views.dashboard.welcome.approxSize', { size }) : size)
    }
    return parts.length ? parts.join(' · ') : noDataText()
  })

  function defaultVisitRange(): [string, string] {
    const end = dayjs()
    const start = end.subtract(6, 'day')
    return [start.format('YYYY-MM-DD'), end.format('YYYY-MM-DD')]
  }

  function disableFutureDate(current: Dayjs) {
    return current && current > dayjs().endOf('day')
  }

  function formatPercent(val?: number) {
    if (val === undefined || val === null || Number.isNaN(val)) return '—'
    return `${val}%`
  }

  function formatMemDetail(used?: number, total?: number) {
    return memDetailText(used, total, t('views.dashboard.welcome.memNoLimit'))
  }

  function roundGb(n: number) {
    return (Math.round((n + Number.EPSILON) * 100) / 100).toFixed(2)
  }

  function sparklineOption(categories: string[], data: number[], color: string) {
    return {
      grid: { left: 0, right: 0, top: 4, bottom: 0 },
      xAxis: { type: 'category', data: categories, show: false },
      yAxis: { type: 'value', show: false },
      tooltip: { trigger: 'axis' },
      series: [{ type: 'line', data, smooth: true, showSymbol: false, lineStyle: { width: 2, color } }],
    }
  }

  function areaChartOption(categories: string[], data: number[], color: string, smooth = false) {
    return {
      tooltip: { trigger: 'axis' },
      grid: { left: 48, right: 16, top: 24, bottom: 32 },
      xAxis: {
        type: 'category',
        data: categories,
        boundaryGap: false,
        axisLabel: { color: '#94a3b8', fontSize: 12 },
      },
      yAxis: {
        type: 'value',
        axisLabel: {
          color: '#94a3b8',
          fontSize: 12,
          formatter: (v: number) => (v >= 1000 ? `${v / 1000}k` : String(v)),
        },
      },
      series: [
        {
          type: 'line',
          data,
          smooth,
          showSymbol: false,
          lineStyle: { width: 2, color },
          areaStyle: {
            color: {
              type: 'linear',
              x: 0,
              y: 0,
              x2: 0,
              y2: 1,
              colorStops: [
                { offset: 0, color: `${color}33` },
                { offset: 1, color: `${color}08` },
              ],
            },
          },
        },
      ],
    }
  }

  /** 趋势快照：与 summary 同一命令产出，读取失败静默（各卡有回落路径） */
  async function loadTrends() {
    try {
      trends.value = await fetchDashboardTrends(7)
    } catch {
      trends.value = null
    }
  }

  /** 仪表板聚合失败不挡页面其余部分，单独记错误状态 */
  async function loadSummary() {
    summaryError.value = ''
    summaryForbidden.value = false
    try {
      summary.value = await fetchDashboardSummary()
    } catch (e) {
      // ：站点概览是 v11 新增（v10 欢迎页没有），仍要 dashboard.read；没权限的管理员不渲染这张卡，不显示报错
      if (e instanceof ApiError && e.error === 'forbidden') {
        summaryForbidden.value = true
        return
      }
      summaryError.value = (e as Error).message || t('views.dashboard.welcome.summaryLoadFailed')
    }
  }

  /**
   * 访问趋势：v11 数据分析的「按天 UV」序列（v10 `cachedDailyUv`，`Index.php:922`，欢迎页「日访问量」「本日访问」都取它）。
   * 默认七日窗口与自定义区间**同一个字段 `uv_count`、同一个端点**，同一张卡不混口径。
   * 不用趋势快照的 `traffic.http_request`：那是全局中间件对每个 HTTP 请求的计数（含后台自己的接口调用），
   * 不是访客数，契约 `admin-dashboard.md` 也写明 v10 无此口径。
   * v10 payload 在 v11 下 404，所以单独走 v11 聚合，即使 v10 payload 挂了也能出图（见对照计划 D2）。
   */
  async function loadVisitTrend(range?: [string, string]) {
    // ：改读欢迎页端点——v10 `cachedDailyUv()` 口径，汇总表没有的日子（含今天）实时计数、逐日零填充
    const span = range?.[0] && range?.[1] ? { from: range[0], to: range[1] } : defaultAnalyticsRange()
    const data = await fetchDashboardWelcome(span)
    if (!range) {
      welcome.value = data
      applyWelcomeExtras(data)
    }
    const items = data.visits
    visitDays.value = items.map((i) => i.date)
    visitCounts.value = items.map((i) => i.uv)
    visitSum.value = String(items.reduce((sum, i) => sum + Number(i.uv || 0), 0))
    // 按日期取今天、昨天（缺行按 0），见 `visitChange.ts`
    visitTrendPercent.value = visitChangePercent(
      items.map((i) => ({ bucket: i.date, uv: i.uv })),
      dayjs().format('YYYY-MM-DD'),
      span.to,
    )
  }

  /** 上次登录（v10 欢迎页卡片）与蜘蛛图 */
  function applyWelcomeExtras(data: DashboardWelcome) {
    lastLoginTime.value = data.last_login.at || '—'
    lastLoginIp.value = data.last_login.ip || '—'
    if (!data.spiders.series[spiderType.value]) spiderType.value = Object.keys(data.spiders.series)[0] ?? 'Google'
    loadSpider()
  }

  /**
   * 注册趋势：优先用趋势快照（`dashboard/trends`，与 summary 同一调度口径）；
   * 快照未生成（available=false）时回落到数据分析的事件计数。
   */
  async function loadRegTrend() {
    const reg = trends.value?.registrations
    if (reg?.available) {
      regDays.value = reg.daily.map((d) => d.date)
      regCounts.value = reg.daily.map((d) => d.count)
      regSum.value = String(regCounts.value.reduce((sum, n) => sum + n, 0))
      return
    }
    // ：回落要数据分析权限，没权限时显示「—」，不把取不到画成 0
    const items = await fetchAnalyticsEvents(defaultAnalyticsRange(), 'day', 'user_register').catch((e: unknown) => {
      regSum.value = '—'
      throw e
    })
    regDays.value = items.map((i) => i.bucket)
    regCounts.value = items.map((i) => Number((i.event_counts || {}).user_register ?? 0))
    regSum.value = String(regCounts.value.reduce((sum, n) => sum + n, 0))
  }

  /**
   * 注册涨幅（%）：用快照自带的 today_change_percent，按 v10 两位小数格式化（`daily` 倒数第二项是昨天，
   * 快照按天补 0）；拿不到返回 null（不显示）。v10 payload 的 `raise_reg_user_today` 已是 v10 格式化好的字符串，原样显示。
   */
  const regTrendPercent = computed<PercentChange | null>(() => {
    const reg = trends.value?.registrations
    if (reg?.available && reg.today_change_percent !== null && reg.today_change_percent !== undefined) {
      return regChangePercent(Number(reg.today_change_percent), reg.daily)
    }
    if (!dashboard.value) return null
    const text = String(dashboard.value.raise_reg_user_today || 0)
    return { value: Number(text.replace(/,/g, '')) || 0, text }
  })
  /** 访问涨幅（%）：由 loadVisitTrend 按当前窗口的 UV 序列算出；区间不含今天为 null（不显示） */
  const visitTrendPercent = ref<PercentChange | null>(null)

  async function loadPage() {
    loading.value = true
    try {
      await loadTrends().catch(() => {})
      await Promise.all([
        loadSummary(),
        /* 两条趋势与 v10 payload 解耦：各自失败不拖累其它部分 */
        loadVisitTrend().catch(() => {}),
        loadRegTrend().catch(() => {}),
      ])
      /* v10 欢迎页 payload（os / runtime / 登录信息 / 更新提示）随 v10 兼容层删除，
         v11 端点就绪后在这里接回并回填上方各卡片。 */
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.dashboard.welcome.k6bb5a3'))
    } finally {
      loading.value = false
    }
  }

  /**
   * 系统状态：`about`（程序/运行环境）+ `resources`（CPU/内存/磁盘，按节点）+ `update-check`（版本提示）。
   * 三处各自 try/catch，缺一块不影响其它块；取不到的值保持占位符（不画成 0）。
   */
  const hasUpdate = ref(false)
  const updateTip = ref<{ version: string; url: string } | null>(null)

  /* ：官方安全更新状态（共享存储，所有节点一致） */
  const updateStatus = ref<UpdateStatus | null>(null)
  const updateBusy = ref(false)
  const updateHasTarget = computed(() => {
    const status = updateStatus.value
    return !!status && !!status.latest_version && status.latest_version !== status.current_version
      && !status.install_task_id && ['available', 'staged'].includes(status.state)
  })
  const updateCancelable = computed(() => ['install_queued', 'installing', 'cancel_requested'].includes(String(updateStatus.value?.state ?? '')))
  const UPDATE_STATE_KEYS: Record<string, string> = {
    idle: 'stateIdle',
    checking: 'stateChecking',
    up_to_date: 'stateUpToDate',
    check_failed: 'stateCheckFailed',
    available: 'stateAvailable',
    staging: 'stateAvailable',
    staged: 'stateAvailable',
    stage_failed: 'stateAvailable',
    install_queued: 'stateInstalling',
    installing: 'stateInstalling',
    cancel_requested: 'stateCancelled',
    cancelled: 'stateCancelled',
    installed: 'stateInstalled',
    install_failed: 'stateFailed',
    rolled_back: 'stateFailed',
  }
  const updateStateText = computed(() => {
    const state = String(updateStatus.value?.state ?? 'idle')
    return t(`views.dashboard.welcome.update.${UPDATE_STATE_KEYS[state] ?? 'stateIdle'}`)
  })
  const updateErrorText = computed(() => {
    const code = String(updateStatus.value?.error ?? '')
    if (!code) return ''
    let key = 'errFailed'
    if (/trust|source_not_official/.test(code)) key = 'errUntrusted'
    else if (/signature|envelope|manifest|channel|clock|artifact|runtime|compat|version_not/.test(code)) key = 'errSignature'
    else if (/unreachable|blocked|invalid_response|schema|too_large/.test(code)) key = 'errNetwork'
    else if (/rate_limited/.test(code)) key = 'errRateLimited'
    else if (/busy|transition/.test(code)) key = 'errBusy'
    else if (/not_authorized/.test(code)) key = 'errUnauthorized'
    return t(`views.dashboard.welcome.update.${key}`)
  })

  async function loadUpdateStatus() {
    try {
      updateStatus.value = await fetchUpdateStatus()
      hasUpdate.value = !!updateStatus.value?.latest_version && updateStatus.value.latest_version !== updateStatus.value.current_version
      updateTip.value = updateStatus.value?.latest_version
        ? { version: updateStatus.value.latest_version, url: '' }
        : null
    } catch {
      /* 只读状态取不到不阻塞首页；按钮仍可手动检查 */
    }
  }

  async function onRefreshUpdate() {
    updateBusy.value = true
    try {
      updateStatus.value = (await refreshUpdate()) as unknown as UpdateStatus
      message.success(t('views.dashboard.welcome.update.checkDone'))
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.dashboard.welcome.update.failed'))
    } finally {
      updateBusy.value = false
    }
  }

  function onInstallUpdate() {
    const version = updateStatus.value?.latest_version
    if (!version) return
    Modal.confirm({
      title: t('views.dashboard.welcome.update.confirmTitle'),
      content: t('views.dashboard.welcome.update.confirmContent', { version }),
      okText: t('views.dashboard.welcome.update.confirmOk'),
      cancelText: t('views.dashboard.welcome.update.cancel'),
      onOk: async () => {
        updateBusy.value = true
        try {
          updateStatus.value = (await installUpdate(version, version)) as unknown as UpdateStatus
          message.success(t('views.dashboard.welcome.update.queued'))
        } catch (e) {
          message.error(e instanceof Error ? e.message : t('views.dashboard.welcome.update.failed'))
        } finally {
          updateBusy.value = false
        }
      },
    })
  }

  async function onCancelUpdate() {
    const taskId = updateStatus.value?.install_task_id
    if (!taskId) return
    updateBusy.value = true
    try {
      updateStatus.value = (await cancelUpdate(taskId)) as unknown as UpdateStatus
      message.success(t('views.dashboard.welcome.update.cancelled'))
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.dashboard.welcome.update.failed'))
    } finally {
      updateBusy.value = false
    }
  }

  async function onPolicyChange(checked: boolean | string | number) {
    updateBusy.value = true
    try {
      updateStatus.value = (await setUpdatePolicy(checked === true)) as unknown as UpdateStatus
      message.success(t('views.dashboard.welcome.update.policySaved'))
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.dashboard.welcome.update.failed'))
    } finally {
      updateBusy.value = false
    }
  }

  /* 待执行的数据库迁移：入队后轮询到 done/failed */
  const migration = ref<SystemMigrationStatus | null>(null)
  const migrationDoneTip = ref(false)
  let migrationTimer: ReturnType<typeof setTimeout> | undefined
  const migrationBusy = computed(() => ['queued', 'running'].includes(String(migration.value?.run?.status ?? '')))

  async function loadMigrations() {
    try {
      migration.value = await fetchSystemMigrations()
    } catch {
      migration.value = null
      return
    }
    if (migrationBusy.value) {
      migrationTimer = setTimeout(loadMigrations, 3000)
    } else if (migration.value?.run?.status === 'done' && migration.value.pending === 0) {
      migrationDoneTip.value = true
    }
  }

  async function runMigrations() {
    try {
      migration.value = await runSystemMigrations()
      migrationTimer = setTimeout(loadMigrations, 1500)
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
    }
  }

  async function refreshSystemStatus() {
    await Promise.all([
      fetchSystemAbout()
        .then((about) => {
          const rt = about?.runtime
          if (rt) {
            runtime.value = {
              php_os: rt.php_os || '—',
              server_software: rt.server_software || '—',
              http_host: rt.http_host || '—',
              max_upload: String(rt.max_upload ?? '—'),
              server_date: rt.server_date || '—',
              php_version: rt.php_version || '—',
              thinkphp_version: rt.thinkphp_version || '—',
            }
            showOsGuide.value = !rt.php_os
          }
          versionCode.value = about?.app?.version || '—'
        })
        .catch(() => {}),
      fetchSystemResources()
        .then((snap) => {
          /* 多节点：以第一个节点为准渲染（单节点部署是常态） */
          const node = snap?.nodes?.[0]
          if (!node) return
          const toGb = (v: unknown) => (typeof v === 'number' ? v / 1073741824 : 0)
          const disks: Record<string, DiskTuple> = {}
          ;(node.disks || []).forEach((d) => {
            /* 采集不到的行（macOS 等非 Linux 环境 environment=unsupported）返回 null——
               整行跳过，交给页面的「暂无磁盘数据」空态，不把「没有」画成 0.00 */
            if (!d?.path || typeof d.total_bytes !== 'number') return
            disks[d.path] = [toGb(d.used_bytes), toGb(d.total_bytes), Number(d.percent) || 0]
          })
          os.value = {
            os_name: node.node || '',
            cpu_usage: typeof node.cpu?.percent === 'number' ? node.cpu.percent : undefined,
            mem_usage: typeof node.memory?.percent === 'number' ? node.memory.percent : undefined,
            /* ：limit_bytes 为 null（容器无上限）时保持 undefined，不落成 0，交给 formatMemDetail 显示「无上限」 */
            mem_used: bytesToMb(node.memory?.used_bytes),
            mem_total: bytesToMb(node.memory?.limit_bytes),
            disk_datas: disks,
          }
        })
        .catch(() => {}),
      loadMigrations(),
      loadUpdateStatus(),
      fetchSystemUpdateCheck()
        .then((res) => {
          hasUpdate.value = !!res?.has_update
          if (res?.has_update && res.latest_version) {
            updateTip.value = { version: String(res.latest_version), url: String(res.url || '') }
          }
        })
        .catch(() => {}),
    ])
  }

  async function onVisitRangeChange() {
    const range = visitRange.value
    if (!range?.[0] || !range?.[1]) return
    // 照 v10 `rangeDateDailyVisit`：最多 31 天（后端超出 422）
    if (rangeDays({ from: range[0], to: range[1] }) > 31) {
      message.warning(t('views.dashboard.welcome.visitRangeTooLong'))
      return
    }
    try {
      // 与默认的七日趋势同一端点同一口径，只是区间换成用户选的
      await loadVisitTrend([range[0], range[1]])
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.dashboard.welcome.kc0ee96'))
    }
  }

  /** 蜘蛛趋势：近 7 天，选中引擎的每日次数 */
  function loadSpider() {
    const spiders = welcome.value?.spiders
    spiderDays.value = spiders?.days ?? []
    spiderValues.value = spiders?.series[spiderType.value] ?? []
  }

  watch(spiderType, () => {
    loadSpider()
  })

  onMounted(() => {
    loadPage()
    refreshSystemStatus()
    statusTimer = setInterval(refreshSystemStatus, 30000)
  })

  onUnmounted(() => {
    if (statusTimer) clearInterval(statusTimer)
    if (migrationTimer) clearTimeout(migrationTimer)
  })
</script>

<style lang="less" scoped>
  .mac-welcome {
    display: flex;
    flex-direction: column;
    gap: 16px;
    min-width: 0;
  }

  .mac-welcome :deep(.ant-col) {
    min-width: 0;
  }

  .mac-welcome__stat-card {
    display: flex;
    gap: 14px;
    align-items: flex-start;
    min-height: 108px;
    padding: 18px 16px;
    background: var(--mac-admin-header);
    border: 1px solid var(--mac-admin-line);
    border-radius: 12px;
  }

  .mac-welcome__stat-icon {
    display: flex;
    align-items: center;
    justify-content: center;
    width: 44px;
    height: 44px;
    font-size: 22px;
    background: var(--mac-admin-bg);
    border-radius: 10px;
  }

  .mac-welcome__stat-body {
    flex: 1;
    min-width: 0;
  }

  .mac-welcome__stat-label {
    color: var(--mac-admin-muted);
    font-size: var(--mac-admin-font-size-sm);
  }

  .mac-welcome__stat-value {
    margin-top: 6px;
    color: var(--mac-admin-ink);
    font-size: 24px;
    font-weight: 600;
    line-height: 1.2;
    word-break: break-all;
  }

  .mac-welcome__stat-value--compact {
    font-size: 15px;
    font-weight: 600;
    line-height: 1.35;
    white-space: nowrap;
    word-break: normal;
  }

  .mac-welcome__stat-tip {
    margin-top: 8px;
  }

  .mac-welcome__summary-time {
    margin-right: 8px;
    color: var(--mac-admin-muted);
    font-size: var(--mac-admin-font-size-sm);
  }

  .mac-welcome__summary-alert {
    margin-bottom: 4px;
  }

  /* 等分铺满整宽：auto-fit 让 7 个指标在宽屏一行排开，窄屏自动折行 */
  .mac-welcome__metrics {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(132px, 1fr));
    gap: 20px 16px;
  }

  .mac-welcome__metrics--runtime {
    grid-template-columns: repeat(auto-fit, minmax(176px, 1fr));
    gap: 16px 16px;
  }

  .mac-welcome__divider {
    height: 1px;
    margin: 20px 0;
    background: var(--mac-admin-line);
  }

  .mac-welcome__metric {
    display: flex;
    gap: 10px;
    align-items: center;
    min-width: 0;
  }

  /* 与顶部统计卡同一种语言：浅底圆角 + 彩色字形 */
  .mac-welcome__metric-icon {
    display: flex;
    flex: none;
    align-items: center;
    justify-content: center;
    width: 28px;
    height: 28px;
    background: var(--mac-admin-bg);
    border-radius: 8px;
    font-size: 15px;
  }

  .mac-welcome__metric-body {
    min-width: 0;
  }

  .mac-welcome__metric-label {
    color: var(--mac-admin-muted);
    font-size: var(--mac-admin-font-size-sm);
  }

  .mac-welcome__metric-value {
    margin-top: 4px;
    color: var(--mac-admin-ink);
    font-size: 24px;
    font-weight: 600;
    line-height: 1.2;
  }

  /* 文字型指标（搜索索引、对象存储）用小一号字号 */
  .mac-welcome__metric-value--text {
    font-size: 14px;
    font-weight: 500;
    line-height: 1.5;
  }

  /* 没统计成功 ≠ 数值是 0，字号调小以区别于真实数值 */
  .mac-welcome__metric-value--empty {
    color: var(--mac-admin-muted);
    font-size: 13px;
    font-weight: 400;
  }

  .mac-welcome__card {
    height: 100%;
  }

  .mac-welcome__gauge-row {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 12px;
    margin-bottom: 16px;
  }

  .mac-welcome__gauge {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 12px 14px;
    border-radius: 10px;
    color: #fff;
  }

  .mac-welcome__gauge--cpu {
    background: #3c82f6;
  }

  .mac-welcome__gauge--ram {
    background: #40cc92;
  }

  .mac-welcome__gauge-label {
    font-size: var(--mac-admin-font-size-sm);
  }

  .mac-welcome__gauge-value {
    font-size: 18px;
    font-weight: 600;
  }

  .mac-welcome__meta-list {
    margin: 0;
    padding: 0;
    list-style: none;

    li {
      display: flex;
      gap: 12px;
      align-items: flex-start;
      justify-content: space-between;
      padding: 8px 0;
      border-bottom: 1px solid var(--mac-admin-line);
      font-size: var(--mac-admin-font-size-sm);

      span:first-child {
        flex-shrink: 0;
        color: var(--mac-admin-muted);
        text-transform: uppercase;
      }

      span:last-child {
        color: var(--mac-admin-ink);
        text-align: right;
        word-break: break-all;
      }
    }
  }

  .mac-welcome__hint {
    color: var(--mac-admin-muted);
  }

  .mac-welcome__disk-list {
    margin: 0;
    padding: 0;
    list-style: none;

    li {
      padding: 12px 0;
      border-bottom: 1px solid var(--mac-admin-line);
    }

    :deep(.ant-progress) {
      margin-inline-end: 0;
    }
  }

  .mac-welcome__disk-head {
    display: flex;
    gap: 8px;
    align-items: center;
    margin-bottom: 8px;
  }

  .mac-welcome__disk-dot {
    width: 10px;
    height: 10px;
    border-radius: 2px;
  }

  .mac-welcome__disk-name {
    flex: 1;
    color: var(--mac-admin-ink);
    font-size: var(--mac-admin-font-size-xs);
  }

  .mac-welcome__disk-pct {
    color: var(--mac-admin-ink);
    font-size: 20px;
    font-weight: 600;
  }

  .mac-welcome__os-guide {
    margin-top: 12px;
  }

  .mac-welcome__reg-head {
    margin-bottom: 12px;
  }

  .mac-welcome__reg-total {
    color: var(--mac-admin-ink);
    font-size: 32px;
    font-weight: 600;
    line-height: 1.1;
  }

  .mac-welcome__reg-trend,
  .mac-welcome__visit-trend {
    display: inline-flex;
    gap: 6px;
    align-items: center;
    margin-top: 6px;
    font-size: var(--mac-admin-font-size-sm);
  }

  .mac-welcome__reg-trend--up,
  .mac-welcome__visit-trend--up {
    color: #16a34a;
  }

  .mac-welcome__reg-trend--down,
  .mac-welcome__visit-trend--down {
    color: #ef4444;
  }

  .mac-welcome__reg-list {
    margin: 0 0 8px;
    padding: 0;
    list-style: none;

    li {
      display: flex;
      align-items: center;
      justify-content: space-between;
      padding: 8px 0;
      border-bottom: 1px solid var(--mac-admin-line);
      color: var(--mac-admin-muted);
      font-size: var(--mac-admin-font-size-sm);
    }
  }

  .mac-welcome__legend {
    display: inline-block;
    width: 10px;
    height: 10px;
    margin-right: 8px;
    border-radius: 2px;
    vertical-align: middle;
  }

  .mac-welcome__legend--blue {
    background: #2563eb;
  }

  .mac-welcome__legend--purple {
    background: #9333ea;
  }

  .mac-welcome__spark {
    width: 100%;
    height: 100px;
  }

  /* 卡片头部的筛选控件是标题的次级元素：与标题同一行、垂直居中，尺寸统一走 small */
  .mac-welcome :deep(.ant-card-head-wrapper) {
    align-items: center;
  }

  .mac-welcome :deep(.ant-card-extra) {
    display: flex;
    align-items: center;
    min-width: 0;
  }

  .mac-welcome__visit-extra {
    align-items: center;
  }

  /* 区间控件内部分隔符收紧一点，省下的宽度留给日期 */
  .mac-welcome__visit-extra :deep(.ant-picker-range-separator) {
    padding: 0 4px;
  }

  .mac-welcome__visit-body {
    display: flex;
    gap: 16px;
    align-items: stretch;
    min-height: 280px;
  }

  .mac-welcome__visit-summary {
    flex-shrink: 0;
    width: 180px;
    padding-top: 8px;
  }

  .mac-welcome__visit-sum {
    color: var(--mac-admin-ink);
    font-size: 28px;
    font-weight: 600;
  }

  .mac-welcome__visit-legend {
    margin-top: 16px;
    color: var(--mac-admin-muted);
    font-size: var(--mac-admin-font-size-sm);
  }

  .mac-welcome__chart {
    flex: 1;
    min-width: 0;
    height: 280px;
  }

  .mac-welcome__chart--spider {
    width: 100%;
    height: 320px;
  }

  .mac-welcome__db-alert {
    margin-top: 4px;
  }

  .mac-welcome__migration-output {
    max-height: 200px;
    margin: 0;
    overflow: auto;
    white-space: pre-wrap;
  }

  @media (max-width: 768px) {
    .mac-welcome__visit-body {
      flex-direction: column;
      min-height: 0;
    }

    .mac-welcome__visit-summary {
      width: 100%;
    }

    .mac-welcome__chart {
      height: 240px;
    }
  }
</style>
