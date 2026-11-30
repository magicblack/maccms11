<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <div class="mac-analytics__toolbar">
      <div class="mac-flex-wrap">
        <!-- testid 挂 span 上：a-range-picker 不透传 data-testid（同内容质量页的处理） -->
        <span data-testid="analytics-filter-range">
          <a-range-picker
            v-model:value="filters.range"
            value-format="YYYY-MM-DD"
            :allow-clear="false"
            style="width: 240px"
          />
        </span>
        <a-select
          v-model:value="filters.granularity"
          style="width: 120px"
          :options="granularityOptions"
          data-testid="analytics-filter-granularity"
        />
        <a-button type="primary" data-testid="analytics-search-btn" @click="search">
          {{ $t('views.common.query') }}
        </a-button>
        <a-button data-testid="analytics-refresh-btn" :loading="loading" @click="load">
          {{ $t('views.common.refresh') }}
        </a-button>
        <a-select
          v-model:value="filters.dimType"
          style="width: 140px"
          :options="dimTypeOptions"
          data-testid="analytics-filter-dim"
          @change="loadReport"
        />
        <a-button :disabled="!hasExportable" :loading="exporting === 'xlsx'" data-testid="analytics-export-btn" @click="exportReport('xlsx')">
          {{ $t('views.analytics.exportExcel') }}
        </a-button>
        <a-button :disabled="!hasExportable" :loading="exporting === 'pdf'" data-testid="analytics-export-pdf-btn" @click="exportReport('pdf')">
          {{ $t('views.analytics.exportPdf') }}
        </a-button>
      </div>
      <div class="mac-analytics__hint">{{ $t('views.analytics.hint') }}</div>
      <a-alert type="info" show-icon data-testid="analytics-precision-hint" :message="$t('views.analytics.precisionHint')" />
    </div>

    <!-- testid 供自动化定位：页面里另有一层应用页签栏也是 .ant-tabs，不限定容器会点错 -->
    <a-tabs v-model:activeKey="activeTab" data-testid="analytics-tabs" @change="onTabChange">
      <a-tab-pane key="overview" :tab="$t('views.analytics.tabOverview')">
        <a-row :gutter="[12, 12]" class="mac-analytics__stats" data-testid="analytics-stats">
          <a-col :xs="12" :sm="8" :md="4">
            <a-card size="small"><a-statistic title="PV" :value="overview?.pv_count ?? 0" /></a-card>
          </a-col>
          <a-col :xs="12" :sm="8" :md="4">
            <a-card size="small"><a-statistic title="UV" :value="overview?.uv_count ?? 0" /></a-card>
          </a-col>
          <a-col :xs="12" :sm="8" :md="4">
            <a-card size="small">
              <a-statistic :title="$t('views.analytics.sessionCount')" :value="overview?.session_count ?? 0" />
            </a-card>
          </a-col>
          <a-col :xs="12" :sm="8" :md="4">
            <a-card size="small">
              <a-statistic
                :title="$t('views.analytics.bounceRate')"
                :value="bounceRatePercent"
                :precision="1"
                suffix="%"
              />
            </a-card>
          </a-col>
          <a-col :xs="12" :sm="8" :md="4">
            <a-card size="small">
              <a-statistic :title="$t('views.analytics.bounceSessions')" :value="overview?.bounce_session_count ?? 0" />
            </a-card>
          </a-col>
        </a-row>

        <a-card size="small" class="mac-analytics__chart-card" :title="$t('views.analytics.trendTitle')">
          <template #extra>
            <span class="mac-analytics__muted">{{ rangeText }}</span>
          </template>
          <template v-if="trendItems.length">
            <VChart class="mac-analytics__chart" :option="trendOption" autoresize />
          </template>
          <div v-else class="mac-analytics__empty" data-testid="analytics-trend-empty">
            {{ $t('views.analytics.empty') }}
          </div>
        </a-card>

        <a-card size="small" class="mac-analytics__events-card" :title="$t('views.analytics.eventsTitle')">
          <a-table
            v-if="eventRows.length"
            data-testid="analytics-events-table"
            :columns="eventColumns"
            :data-source="eventRows"
            :pagination="false"
            row-key="bucket"
            size="small"
            :scroll="{ x: Math.max(600, 140 + eventNames.length * 120) }"
          />
          <div v-else class="mac-analytics__empty" data-testid="analytics-events-empty">
            {{ $t('views.analytics.empty') }}
          </div>
        </a-card>
      </a-tab-pane>

      <a-tab-pane key="report" :tab="$t('views.analytics.tabReport')">
        <a-spin :spinning="reportLoading">
          <a-row :gutter="[12, 12]" class="mac-analytics__stats" data-testid="analytics-report-stats">
            <a-col v-for="card in reportCards" :key="card.key" :xs="12" :sm="8" :md="4">
              <a-card size="small">
                <a-statistic :title="card.title" :value="card.value" :precision="card.precision" :suffix="card.suffix" />
              </a-card>
            </a-col>
          </a-row>

          <a-card size="small" class="mac-analytics__chart-card" :title="$t('views.analytics.reportTrendTitle')">
            <template v-if="report?.overview.trend_days.length">
              <VChart class="mac-analytics__chart" :option="reportTrendOption" autoresize />
            </template>
            <div v-else class="mac-analytics__empty">{{ $t('views.analytics.empty') }}</div>
          </a-card>

          <a-card size="small" class="mac-analytics__events-card" :title="$t('views.analytics.reportIdentityTitle')">
            <a-table
              v-if="reportIdentityRows.length"
              data-testid="analytics-identity-table"
              :columns="identityColumns"
              :data-source="reportIdentityRows"
              :pagination="false"
              row-key="date"
              size="small"
              :scroll="{ x: 1000 }"
            />
            <div v-else class="mac-analytics__empty">{{ $t('views.analytics.empty') }}</div>
            <div class="mac-analytics__hint">{{ $t('views.analytics.reportIdentityHint') }}</div>
          </a-card>

          <a-card size="small" class="mac-analytics__events-card" :title="$t('views.analytics.reportRetentionTitle')">
            <template #extra>
              <a-select
                v-model:value="reportRetentionInterval"
                style="width: 150px"
                :options="reportRetentionIntervalOptions"
                data-testid="analytics-report-retention-interval"
                @change="loadReportRetention"
              />
            </template>
            <a-spin :spinning="reportRetentionLoading">
              <a-table
                v-if="reportRetentionRows.length"
                data-testid="analytics-report-retention-table"
                :columns="reportRetentionColumns"
                :data-source="reportRetentionRows"
                :pagination="{ pageSize: 20, showSizeChanger: false }"
                :row-key="retentionRowKey"
                size="small"
                :scroll="{ x: 720 }"
              />
              <div v-else class="mac-analytics__empty" data-testid="analytics-report-retention-empty">
                {{ $t('views.analytics.empty') }}
              </div>
            </a-spin>
            <div class="mac-analytics__hint">{{ $t('views.analytics.reportRetentionHint') }}</div>
          </a-card>

          <a-row :gutter="[12, 12]">
            <a-col :xs="24" :lg="12">
              <a-card size="small" class="mac-analytics__events-card" :title="$t('views.analytics.dimensionTitle', { dim: dimLabel(filters.dimType) })">
                <a-table
                  data-testid="analytics-dimension-table"
                  :columns="dimensionColumns"
                  :data-source="report?.dimension ?? []"
                  :pagination="false"
                  row-key="key"
                  size="small"
                  :locale="{ emptyText: $t('views.analytics.empty') }"
                />
              </a-card>
            </a-col>
            <a-col :xs="24" :lg="12">
              <a-card size="small" class="mac-analytics__events-card" :title="$t('views.analytics.behaviorTitle')">
                <template #extra>
                  <span class="mac-analytics__muted">
                    {{ $t('views.analytics.avgStay') }} {{ report?.behavior.avg_stay_sec ?? 0 }}s ·
                    {{ $t('views.analytics.bounceRate') }} {{ report?.behavior.bounce_rate ?? 0 }}%
                  </span>
                </template>
                <a-table
                  data-testid="analytics-flows-table"
                  :columns="flowColumns"
                  :data-source="report?.behavior.top_flows ?? []"
                  :pagination="false"
                  :row-key="(r: FlowRow) => `${r.from}>${r.to}`"
                  size="small"
                  :locale="{ emptyText: $t('views.analytics.empty') }"
                />
              </a-card>
            </a-col>
            <a-col :xs="24" :lg="12">
              <a-card size="small" class="mac-analytics__events-card" :title="$t('views.analytics.topPathsTitle')">
                <a-table
                  data-testid="analytics-paths-table"
                  :columns="pathColumns"
                  :data-source="report?.behavior.top_paths ?? []"
                  :pagination="false"
                  row-key="path"
                  size="small"
                  :locale="{ emptyText: $t('views.analytics.empty') }"
                />
              </a-card>
            </a-col>
            <a-col :xs="24" :lg="12">
              <a-card size="small" class="mac-analytics__events-card" :title="$t('views.analytics.hotTitle')">
                <a-table
                  data-testid="analytics-hot-table"
                  :columns="contentColumns"
                  :data-source="report?.content.hot ?? []"
                  :pagination="false"
                  row-key="content_key"
                  size="small"
                  :locale="{ emptyText: $t('views.analytics.empty') }"
                />
              </a-card>
            </a-col>
            <a-col :span="24">
              <a-card size="small" class="mac-analytics__events-card" :title="$t('views.analytics.coldTitle')">
                <a-table
                  data-testid="analytics-cold-table"
                  :columns="coldColumns"
                  :data-source="report?.content.cold ?? []"
                  :pagination="false"
                  :row-key="(r: AnalyticsContentItem) => `${r.content_key}-${r.exposure}`"
                  size="small"
                  :locale="{ emptyText: $t('views.analytics.empty') }"
                />
              </a-card>
            </a-col>
          </a-row>
        </a-spin>
      </a-tab-pane>

      <a-tab-pane key="retention" :tab="$t('views.analytics.tabRetention')">
        <div class="mac-analytics__toolbar">
          <div class="mac-flex-wrap">
            <a-select
              v-model:value="retentionCohortType"
              style="width: 150px"
              :options="cohortTypeOptions"
              data-testid="analytics-retention-cohort"
              @change="onCohortTypeChange"
            />
            <a-select
              v-model:value="retentionInterval"
              style="width: 150px"
              :options="retentionIntervalOptions"
              data-testid="analytics-retention-interval"
              @change="loadRetention"
            />
            <a-button :loading="retentionLoading" data-testid="analytics-retention-refresh" @click="loadRetention">
              {{ $t('views.common.refresh') }}
            </a-button>
          </div>
          <div class="mac-analytics__hint">
            {{ retentionCohortType === 'register' ? $t('views.analytics.retentionRegisterHint') : $t('views.analytics.retentionHint') }}
          </div>
        </div>

        <a-table
          v-if="retentionRows.length"
          data-testid="analytics-retention-table"
          :columns="retentionColumns"
          :data-source="retentionRows"
          :pagination="{ pageSize: 20, showSizeChanger: false }"
          :row-key="retentionRowKey"
          size="small"
          :scroll="{ x: 720 }"
        />
        <div v-else class="mac-analytics__empty" data-testid="analytics-retention-empty">
          {{ $t('views.analytics.empty') }}
        </div>
      </a-tab-pane>
    </a-tabs>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import { message } from 'ant-design-vue'
  import { saveAs } from 'file-saver'
  import { http } from '@/adapters/http'
  import { getAdminAnalyticsExportUrl } from '@/api/generated/endpoints/admin-analytics'
  import VChart from 'vue-echarts'
  import { use } from 'echarts/core'
  import { CanvasRenderer } from 'echarts/renderers'
  import { BarChart, LineChart } from 'echarts/charts'
  import { GridComponent, LegendComponent, TooltipComponent } from 'echarts/components'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import {
    ANALYTICS_COHORT_TYPES,
    ANALYTICS_DIM_TYPES,
    ANALYTICS_GRANULARITIES,
    ANALYTICS_REGISTER_INTERVALS,
    ANALYTICS_RETENTION_INTERVALS,
    defaultAnalyticsRange,
    maxRangeDays,
    fetchAnalyticsEvents,
    fetchAnalyticsOverview,
    fetchAnalyticsReport,
    fetchAnalyticsRetention,
    fetchAnalyticsTimeseries,
    rangeDays,
    type AnalyticsCohortType,
    type AnalyticsContentItem,
    type AnalyticsDimType,
    type AnalyticsEventsItem,
    type AnalyticsReportWithIdentity,
    type AnalyticsOverview,
    type AnalyticsRetentionItem,
    type AnalyticsTimeseriesItem,
  } from '@/api/analytics'
  import { useI18n } from '@/hooks/useI18n'

  use([CanvasRenderer, LineChart, BarChart, GridComponent, LegendComponent, TooltipComponent])

  const { t } = useI18n()

  defineOptions({ name: 'AnalyticsIndexPage' })

  const pageTitle = computed(() => t('views.analytics.pageTitle'))
  const activeTab = ref('overview')
  const loading = ref(false)
  const retentionLoading = ref(false)

  const initialRange = defaultAnalyticsRange()

  const filters = reactive({
    range: [initialRange.from, initialRange.to] as [string, string],
    granularity: 'day' as string,
    dimType: 'device' as AnalyticsDimType,
  })

  /** 趋势卡右上角显示的是**最后一次成功加载**的范围：查询失败时不能显示一个与数据不同源的范围 */
  const loadedRange = ref<[string, string]>([initialRange.from, initialRange.to])

  const overview = ref<AnalyticsOverview | null>(null)
  const trendItems = ref<AnalyticsTimeseriesItem[]>([])
  const eventItems = ref<AnalyticsEventsItem[]>([])
  const retentionRows = ref<AnalyticsRetentionItem[]>([])
  const retentionInterval = ref<number>(7)
  const retentionCohortType = ref<AnalyticsCohortType>('visitor')
  const registerCohort = computed(() => retentionCohortType.value === 'register')
  const retentionLoaded = ref(false)

  const report = ref<AnalyticsReportWithIdentity | null>(null)
  const reportLoading = ref(false)
  const reportLoaded = ref(false)
  const reportRetentionRows = ref<AnalyticsRetentionItem[]>([])
  const reportRetentionInterval = ref<number>(7)
  const reportRetentionLoaded = ref(false)
  const reportRetentionLoading = ref(false)
  type FlowRow = { from: string; to: string; flow_cnt: number }

  const dimLabel = (dim: string) => t(`views.analytics.dim.${dim}`)
  const dimTypeOptions = computed(() => ANALYTICS_DIM_TYPES.map((value) => ({ label: dimLabel(value), value })))
  const cohortTypeOptions = computed(() =>
    ANALYTICS_COHORT_TYPES.map((value) => ({ label: t(`views.analytics.cohortType.${value}`), value })),
  )

  /** 报表概览卡片（v10 运营统计页顶部六项） */
  const reportCards = computed(() => {
    const o = report.value?.overview
    return [
      { key: 'pv', title: 'PV', value: o?.total_pv ?? 0, precision: 0, suffix: '' },
      { key: 'uv', title: 'UV', value: o?.total_uv ?? 0, precision: 0, suffix: '' },
      { key: 'sessions', title: t('views.analytics.sessionCount'), value: o?.total_session_cnt ?? 0, precision: 0, suffix: '' },
      { key: 'amount', title: t('views.analytics.orderAmount'), value: o?.total_order_amount ?? 0, precision: 2, suffix: '' },
      { key: 'bounce', title: t('views.analytics.avgBounceRate'), value: o?.avg_bounce_rate ?? 0, precision: 2, suffix: '%' },
      { key: 'stay', title: t('views.analytics.avgStay'), value: o?.avg_session_duration_sec ?? 0, precision: 0, suffix: 's' },
    ]
  })

  const reportTrendOption = computed(() => {
    const o = report.value?.overview
    return {
      tooltip: { trigger: 'axis' },
      legend: { data: ['PV', 'UV', t('views.analytics.orderAmount')], right: 0, top: 0, textStyle: { color: '#94a3b8', fontSize: 12 } },
      grid: { left: 48, right: 48, top: 32, bottom: 32 },
      xAxis: { type: 'category', data: o?.trend_days ?? [], axisLabel: { color: '#94a3b8', fontSize: 12 } },
      yAxis: [
        { type: 'value', minInterval: 1, splitLine: { lineStyle: { color: '#f1f5f9' } }, axisLabel: { color: '#94a3b8', fontSize: 12 } },
        { type: 'value', splitLine: { show: false }, axisLabel: { color: '#94a3b8', fontSize: 12 } },
      ],
      series: [
        { name: 'PV', type: 'line', smooth: true, showSymbol: false, data: o?.trend_pv ?? [], lineStyle: { width: 2, color: '#2563eb' } },
        { name: 'UV', type: 'line', smooth: true, showSymbol: false, data: o?.trend_uv ?? [], lineStyle: { width: 2, color: '#16a34a' } },
        { name: t('views.analytics.orderAmount'), type: 'bar', yAxisIndex: 1, data: o?.trend_order_amount ?? [], itemStyle: { color: '#f59e0b' } },
      ],
    }
  })

  const dimensionColumns = computed(() => [
    { title: t('views.analytics.dimValue'), dataIndex: 'name', key: 'name', ellipsis: true },
    { title: 'PV', dataIndex: 'pv', key: 'pv', width: 90 },
    { title: 'UV', dataIndex: 'uv', key: 'uv', width: 90 },
    { title: t('views.analytics.sessionCount'), dataIndex: 'session_cnt', key: 'session_cnt', width: 100 },
  ])
  const flowColumns = computed(() => [
    { title: t('views.analytics.flowFrom'), dataIndex: 'from', key: 'from', ellipsis: true },
    { title: t('views.analytics.flowTo'), dataIndex: 'to', key: 'to', ellipsis: true },
    { title: t('views.analytics.flowCount'), dataIndex: 'flow_cnt', key: 'flow_cnt', width: 100 },
  ])
  const pathColumns = computed(() => [
    { title: t('views.analytics.path'), dataIndex: 'path', key: 'path', ellipsis: true },
    { title: 'PV', dataIndex: 'pv', key: 'pv', width: 90 },
    { title: t('views.analytics.avgStayMs'), dataIndex: 'avg_stay_ms', key: 'avg_stay_ms', width: 140 },
  ])
  const contentColumns = computed(() => [
    {
      title: t('views.analytics.content'),
      dataIndex: 'content_key',
      key: 'content_key',
      ellipsis: true,
      customRender: ({ record }: { record: AnalyticsContentItem }) =>
        record.content_name ? `${record.content_key} ${record.content_name}` : record.content_key,
    },
    { title: 'PV', dataIndex: 'view_pv', key: 'view_pv', width: 80 },
    { title: 'UV', dataIndex: 'view_uv', key: 'view_uv', width: 80 },
    { title: t('views.analytics.orderCount'), dataIndex: 'order_cnt', key: 'order_cnt', width: 90 },
    {
      title: t('views.analytics.conversionRate'),
      dataIndex: 'conversion_rate',
      key: 'conversion_rate',
      width: 100,
      customRender: ({ text }: { text: number }) => `${text}%`,
    },
  ])
  const coldColumns = computed(() => [
    ...contentColumns.value,
    {
      title: t('views.analytics.exposure'),
      dataIndex: 'exposure',
      key: 'exposure',
      width: 110,
      customRender: ({ text }: { text: number }) => (text === 0 ? t('views.analytics.zeroExposure') : t('views.analytics.lowExposure')),
    },
  ])

  const granularityOptions = computed(() =>
    ANALYTICS_GRANULARITIES.map((value) => ({
      label: value === 'day' ? t('views.analytics.granularityDay') : t('views.analytics.granularityHour'),
      value,
    })),
  )

  const retentionIntervalOptions = computed(() =>
    (retentionCohortType.value === 'register' ? ANALYTICS_REGISTER_INTERVALS : ANALYTICS_RETENTION_INTERVALS).map((value) => ({
      label: t('views.analytics.intervalOption', { n: value }),
      value,
    })),
  )

  const rangeText = computed(() => `${loadedRange.value[0]} ~ ${loadedRange.value[1]}`)

  /** 跳出率契约给的是 0-1 小数，展示成百分比 */
  const bounceRatePercent = computed(() => Number(overview.value?.bounce_rate ?? 0) * 100)

  const eventNames = computed(() => {
    const names = new Set<string>()
    eventItems.value.forEach((item) => Object.keys(item.event_counts || {}).forEach((n) => names.add(n)))
    return [...names]
  })

  /** 事件表：一桶一行，事件名做动态列（契约返回的就是「桶 → 事件计数」） */
  const eventRows = computed(() =>
    eventItems.value.map((item) => {
      const row: Record<string, string | number> = { bucket: item.bucket }
      eventNames.value.forEach((name) => {
        row[name] = Number((item.event_counts || {})[name] ?? 0)
      })
      return row
    }),
  )

  const eventColumns = computed(() => [
    { title: t('views.analytics.bucket'), dataIndex: 'bucket', key: 'bucket', width: 140, fixed: 'left' as const },
    ...eventNames.value.map((name) => ({ title: name, dataIndex: name, key: name, width: 120 })),
  ])

  function retentionColumnsFor(register: boolean) {
    return [
      { title: t(register ? 'views.analytics.registerDate' : 'views.analytics.cohortDate'), dataIndex: 'cohort_date', key: 'cohort_date', width: 140 },
      {
        title: t('views.analytics.intervalShort'),
        dataIndex: 'interval_days',
        key: 'interval_days',
        width: 100,
        customRender: ({ text }: { text: number }) => t('views.analytics.intervalDays', { n: text }),
      },
      { title: t(register ? 'views.analytics.registerSize' : 'views.analytics.cohortSize'), dataIndex: 'cohort_size', key: 'cohort_size', width: 120 },
      { title: t(register ? 'views.analytics.registerReturned' : 'views.analytics.returnedCount'), dataIndex: 'returned_count', key: 'returned_count', width: 120 },
      {
        title: t('views.analytics.retentionRate'),
        dataIndex: 'retention_rate',
        key: 'retention_rate',
        width: 140,
        customRender: ({ text }: { text: number }) => `${(Number(text ?? 0) * 100).toFixed(1)}%`,
      },
    ]
  }

  const retentionColumns = computed(() => retentionColumnsFor(registerCohort.value))
  const reportRetentionColumns = computed(() => retentionColumnsFor(false))
  const reportRetentionIntervalOptions = computed(() =>
    ANALYTICS_RETENTION_INTERVALS.map((value) => ({ label: t('views.analytics.intervalOption', { n: value }), value })),
  )

  const retentionRowKey = (row: AnalyticsRetentionItem) => `${row.cohort_date}-${row.interval_days}`

  type IdentityField = 'pv_member' | 'pv_visitor' | 'pv_empty' | 'uv_member' | 'uv_visitor' | 'uv_empty'
  type ReportIdentityRow = {
    date: string
    counted: boolean
    pv_member: number | null
    pv_visitor: number | null
    pv_empty: number | null
    uv_member: number | null
    uv_visitor: number | null
    uv_empty: number | null
  }

  function identityCell(row: ReportIdentityRow, field: IdentityField): number | string {
    if (!row.counted) return t('views.analytics.notCounted')
    if (field === 'uv_empty') return t('views.analytics.unknownIdentity')
    return row[field] ?? 0
  }

  const reportIdentityRows = computed<ReportIdentityRow[]>(() => {
    const o = report.value?.overview
    if (!o) return []
    return o.trend_days.map((date, index) => ({
      date,
      counted: o.trend_identity_counted?.[index] ?? false,
      pv_member: o.trend_pv_member?.[index] ?? null,
      pv_visitor: o.trend_pv_visitor?.[index] ?? null,
      pv_empty: o.trend_pv_empty?.[index] ?? null,
      uv_member: o.trend_uv_member?.[index] ?? null,
      uv_visitor: o.trend_uv_visitor?.[index] ?? null,
      uv_empty: o.trend_uv_empty?.[index] ?? null,
    }))
  })

  const identityColumns = computed(() => {
    const fields: Array<[IdentityField, string]> = [
      ['pv_member', 'pvMember'],
      ['pv_visitor', 'pvVisitor'],
      ['pv_empty', 'pvEmpty'],
      ['uv_member', 'uvMember'],
      ['uv_visitor', 'uvVisitor'],
      ['uv_empty', 'uvEmpty'],
    ]
    return [
      { title: t('views.analytics.date'), dataIndex: 'date', key: 'date', width: 120, fixed: 'left' as const },
      ...fields.map(([field, key]) => ({
        title: t(`views.analytics.${key}`),
        dataIndex: field,
        key: field,
        width: 100,
        customRender: ({ record }: { record: ReportIdentityRow }) => identityCell(record, field),
      })),
    ]
  })

  /** 趋势：PV 面积 + UV 线，与欢迎页的图表口径一致（同一套配色与提示方式） */
  const trendOption = computed(() => {
    const buckets = trendItems.value.map((i) => i.bucket)
    return {
      tooltip: { trigger: 'axis' },
      legend: { data: ['PV', 'UV'], right: 0, top: 0, textStyle: { color: '#94a3b8', fontSize: 12 } },
      grid: { left: 48, right: 16, top: 32, bottom: 32 },
      xAxis: { type: 'category', data: buckets, boundaryGap: false, axisLabel: { color: '#94a3b8', fontSize: 12 } },
      yAxis: { type: 'value', minInterval: 1, splitLine: { lineStyle: { color: '#f1f5f9' } }, axisLabel: { color: '#94a3b8', fontSize: 12 } },
      series: [
        {
          name: 'PV',
          type: 'line',
          smooth: true,
          showSymbol: false,
          data: trendItems.value.map((i) => i.pv_count),
          lineStyle: { width: 2, color: '#2563eb' },
          areaStyle: {
            color: {
              type: 'linear',
              x: 0, y: 0, x2: 0, y2: 1,
              colorStops: [
                { offset: 0, color: '#2563eb33' },
                { offset: 1, color: '#2563eb08' },
              ],
            },
          },
        },
        {
          name: 'UV',
          type: 'line',
          smooth: true,
          showSymbol: false,
          data: trendItems.value.map((i) => i.uv_count),
          lineStyle: { width: 2, color: '#16a34a' },
        },
      ],
    }
  })

  /** 有东西可导才让点：概览/趋势/事件任一加载出来即可（留存是懒加载，没加载就不导那一张） */
  const hasExportable = computed(() => trendItems.value.length > 0 || overview.value !== null || eventItems.value.length > 0)

  /**
   * 导出报表：走后端 `GET /admin/analytics/export`——
   * xlsx 行照 v10 `buildExcelRows()`（报表参数 → 基础统计 → 维度 → 行为 → 路径 → 内容热冷榜），pdf 为 v10 同款单字体 PDF；
   * 维度取工具栏所选，分段名随后台语言，并写一条不含数据的审计。
   */
  const exporting = ref<'' | 'xlsx' | 'pdf'>('')
  async function exportReport(format: 'xlsx' | 'pdf') {
    if (!validateRange()) return
    const range = currentRange()
    exporting.value = format
    try {
      const blob = await http.get<Blob>(
        getAdminAnalyticsExportUrl({ from: range.from, to: range.to, dim_type: filters.dimType, format }),
        { asBlob: true },
      )
      if (!blob || blob.size === 0) {
        message.warning(t('views.analytics.exportEmpty'))
        return
      }
      const stamp = new Date()
      const pad = (n: number) => String(n).padStart(2, '0')
      const name = `analytics_${stamp.getFullYear()}${pad(stamp.getMonth() + 1)}${pad(stamp.getDate())}_${pad(stamp.getHours())}${pad(stamp.getMinutes())}${pad(stamp.getSeconds())}.${format}`
      saveAs(blob, name)
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.analytics.exportFailed'))
    } finally {
      exporting.value = ''
    }
  }

  function currentRange() {
    return { from: String(filters.range?.[0] || ''), to: String(filters.range?.[1] || '') }
  }

  /**
   * 契约对**跨度上限按粒度区分**：`day` 366 天、`hour` 只有 31 天（744 个桶），
   * 超了后端直接 422。前端先自检，不拿 422 当默认校验。
   */
  function validateRange(): boolean {
    const range = currentRange()
    if (!range.from || !range.to) {
      message.warning(t('views.analytics.rangeRequired'))
      return false
    }
    const days = rangeDays(range)
    if (days <= 0) {
      message.warning(t('views.analytics.rangeInvalid'))
      return false
    }
    const cap = maxRangeDays(filters.granularity as 'hour' | 'day')
    if (days > cap) {
      message.warning(t('views.analytics.rangeTooLong', { n: cap }))
      return false
    }
    return true
  }

  async function load() {
    if (!validateRange()) return
    const range = currentRange()
    const granularity = filters.granularity as 'hour' | 'day'
    loading.value = true
    try {
      const [o, ts, ev] = await Promise.all([
        fetchAnalyticsOverview(range),
        fetchAnalyticsTimeseries(range, granularity),
        fetchAnalyticsEvents(range, granularity),
      ])
      overview.value = o
      trendItems.value = ts
      eventItems.value = ev
      loadedRange.value = [range.from, range.to]
      retentionLoaded.value = false
      reportLoaded.value = false
      reportRetentionLoaded.value = false
      // 范围/粒度变了，留存那张表已不对应：清掉重来；若用户正停在留存/报表 tab，立刻按新范围重查
      retentionRows.value = []
      reportRetentionRows.value = []
      report.value = null
      if (activeTab.value === 'retention') await loadRetention()
      if (activeTab.value === 'report') {
        await loadReport()
        await loadReportRetention()
      }
    } catch (e) {
      /* 失败时不留旧数据：否则会出现「趋势卡显示新范围、图还是旧数据」的错配 */
      overview.value = null
      trendItems.value = []
      eventItems.value = []
      retentionRows.value = []
      retentionLoaded.value = false
      report.value = null
      reportRetentionRows.value = []
      reportRetentionLoaded.value = false
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  async function loadRetention() {
    if (!validateRange()) return
    retentionLoading.value = true
    try {
      retentionRows.value = await fetchAnalyticsRetention(currentRange(), Number(retentionInterval.value), retentionCohortType.value)
      retentionLoaded.value = true
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      retentionLoading.value = false
    }
  }

  async function loadReportRetention() {
    if (!validateRange()) return
    reportRetentionLoading.value = true
    try {
      reportRetentionRows.value = await fetchAnalyticsRetention(currentRange(), Number(reportRetentionInterval.value), 'visitor')
      reportRetentionLoaded.value = true
    } catch (e) {
      reportRetentionRows.value = []
      reportRetentionLoaded.value = false
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      reportRetentionLoading.value = false
    }
  }

  async function loadReport() {
    if (!validateRange()) return
    reportLoading.value = true
    try {
      report.value = await fetchAnalyticsReport(currentRange(), filters.dimType)
      reportLoaded.value = true
    } catch (e) {
      report.value = null
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      reportLoading.value = false
    }
  }

  /** 注册会员留存只有 1/7/30 天三档：切过去时间隔不在其中就改成 1 */
  function onCohortTypeChange() {
    const allowed: readonly number[] = retentionCohortType.value === 'register' ? ANALYTICS_REGISTER_INTERVALS : ANALYTICS_RETENTION_INTERVALS
    if (!allowed.includes(Number(retentionInterval.value))) retentionInterval.value = allowed[0]
    loadRetention()
  }

  function onTabChange(key: string) {
    // 留存与报表懒加载：只有真的切过去才请求，避免每次查询都多发几条
    if (key === 'retention' && !retentionLoaded.value) loadRetention()
    if (key === 'report' && !reportLoaded.value) loadReport()
    if (key === 'report' && !reportRetentionLoaded.value) loadReportRetention()
  }

  function search() {
    load()
  }

  onMounted(load)
</script>

<style lang="less" scoped>
  .mac-analytics__toolbar {
    margin-bottom: 12px;
  }

  .mac-analytics__hint {
    margin-top: 8px;
    color: rgb(0 0 0 / 45%);
    font-size: 12px;
    line-height: 1.5;
  }

  .mac-analytics__stats {
    margin-bottom: 12px;
  }

  .mac-analytics__chart-card,
  .mac-analytics__events-card {
    margin-bottom: 12px;
  }

  .mac-analytics__chart {
    height: 260px;
  }

  .mac-analytics__empty {
    height: 120px;
    display: flex;
    align-items: center;
    justify-content: center;
    color: rgb(0 0 0 / 45%);
    font-size: 13px;
  }

  .mac-analytics__muted {
    color: rgb(0 0 0 / 45%);
  }
</style>
