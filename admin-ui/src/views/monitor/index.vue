<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <a-alert
      v-if="cronStatus && !cronStatus.heartbeat.alive"
      type="error"
      show-icon
      class="mac-monitor__alert"
      data-testid="monitor-cron-dead"
      :message="$t('views.monitor.v10.cronDeadTitle')"
    >
      <template #description>
        <div class="mac-monitor__alert-text">
          {{
            cronStatus.heartbeat.last === 0
              ? $t('views.monitor.v10.cronNeverRan')
              : `${$t('views.monitor.v10.cronLastSeen')}: ${cronStatus.heartbeat.age}s`
          }}
          {{ $t('views.monitor.v10.cronDeadHint') }}
        </div>
        <div class="mac-monitor__cron">
          <a-input :value="cronCommand(cronStatus.cron_url)" readonly data-testid="monitor-cron-command" />
          <a-button size="small" @click="copyCron">{{ $t('views.monitor.v10.copyCrontab') }}</a-button>
        </div>
      </template>
    </a-alert>

    <div class="mac-monitor__toolbar">
      <a-radio-group v-model:value="range" button-style="solid" data-testid="monitor-range">
        <a-radio-button v-for="r in RANGES" :key="r" :value="r">{{ r }}</a-radio-button>
      </a-radio-group>
      <a-tag v-if="series" data-testid="monitor-granularity">{{ series.granularity }}</a-tag>
    </div>

    <div class="mac-monitor__grid">
      <a-row :gutter="[16, 16]">
        <a-col v-for="g in visibleGroups" :key="g.id" :xs="24" :lg="12">
          <a-card :title="$t(g.title)" size="small" :data-testid="`monitor-chart-${g.id}`">
            <div v-if="loadError || !hasData(g)" class="mac-monitor__empty">
              {{ loadError ? $t('views.monitor.v10.chartLoadFailed') : $t('views.monitor.v10.chartNoData') }}
            </div>
            <VChart v-else class="mac-monitor__chart" :option="chartOption(g)" autoresize />
          </a-card>
        </a-col>
        <a-col :xs="24" :lg="12">
          <a-card :title="$t('views.monitor.v10.capabilities')" size="small" data-testid="monitor-capabilities">
            <a-table :columns="capColumns" :data-source="capRows" :pagination="false" size="small" row-key="key" :show-header="false">
              <template #bodyCell="{ column, record }">
                <span v-if="column.key === 'key'" :class="record.ok ? 'mac-monitor__ok' : 'mac-monitor__bad'">
                  {{ record.ok ? '✓' : '✗' }} {{ record.key }}
                </span>
                <template v-else>{{ record.reason }}</template>
              </template>
            </a-table>
            <p class="mac-monitor__hint">{{ $t('views.monitor.v10.capabilitiesHint') }}</p>
          </a-card>
        </a-col>
      </a-row>
    </div>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, ref, watch } from 'vue'
  import { useRoute } from 'vue-router'
  import { message } from 'ant-design-vue'
  import dayjs from 'dayjs'
  import {
    cronCommand,
    fetchMetricSeries,
    fetchMonitorCapabilities,
    fetchMonitorCronStatus,
    type AdminMetricSeriesRange,
    type MetricSeries,
    type MonitorCronStatus,
  } from '@/api/monitorConfig'
  import VChart from 'vue-echarts'
  import { use } from 'echarts/core'
  import { CanvasRenderer } from 'echarts/renderers'
  import { LineChart } from 'echarts/charts'
  import { GridComponent, LegendComponent, TooltipComponent } from 'echarts/components'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import { useI18n, transformI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  use([CanvasRenderer, LineChart, GridComponent, TooltipComponent, LegendComponent])

  defineOptions({ name: 'MonitorIndexPage' })

  /** v10 `monitor/index.html` 的六档区间；粒度由后端按分钟数据保留期决定（v10 `pickGranularity()`）。 */
  const RANGES: AdminMetricSeriesRange[] = ['1h', '6h', '24h', '72h', '7d', '30d']

  type Group = { id: string; title: string; keys: string[]; labels: string[]; stacked?: boolean; skipPrefix?: string }

  /** v10 `monitor/index.html` 的 7 组曲线（键、图例、堆叠与「能力表里拿不到就整块隐藏」的前缀逐个照抄）。 */
  const GROUPS: Group[] = [
    { id: 'cpu', title: 'views.monitor.v10.chartCpuLoad', keys: ['sys.cpu.pct', 'sys.load1', 'sys.load5', 'sys.load15'], labels: ['views.monitor.v10.mCpu', 'Load1', 'Load5', 'Load15'] },
    { id: 'mem', title: 'views.monitor.v10.chartMemory', keys: ['sys.mem.used_pct', 'sys.swap.used_pct'], labels: ['views.monitor.v10.mMem', 'views.monitor.v10.mSwap'] },
    { id: 'http', title: 'views.monitor.v10.chartQpsLatency', keys: ['http.req', 'http.slow'], labels: ['views.monitor.v10.mReq', 'views.monitor.v10.mSlow'] },
    { id: 'code', title: 'views.monitor.v10.chartStatusCodes', keys: ['http.2xx', 'http.3xx', 'http.4xx', 'http.5xx'], labels: ['2xx', '3xx', '4xx', '5xx'], stacked: true },
    { id: 'disk', title: 'views.monitor.v10.chartDisk', keys: ['sys.disk.used_pct|/'], labels: ['views.monitor.v10.mDisk'], skipPrefix: 'sys.disk' },
    { id: 'db', title: 'views.monitor.v10.chartMysql', keys: ['db.threads_connected', 'db.threads_running', 'db.slow_queries'], labels: ['views.monitor.v10.mDbConn', 'views.monitor.v10.mDbRunning', 'views.monitor.v10.mDbSlowq'], skipPrefix: 'db' },
    { id: 'fpm', title: 'views.monitor.v10.chartFpm', keys: ['php.fpm.active', 'php.fpm.queue'], labels: ['views.monitor.v10.mFpmActive', 'views.monitor.v10.mFpmQueue'], skipPrefix: 'php.fpm' },
  ]

  const route = useRoute()
  const loading = ref(false)
  const range = ref<AdminMetricSeriesRange>('6h')
  const series = ref<MetricSeries | null>(null)
  const loadError = ref(false)
  const skipped = ref<Record<string, string>>({})
  const cronStatus = ref<MonitorCronStatus | null>(null)

  const pageTitle = computed(() => transformI18n(route.meta?.title as string) || t('views.monitor.serverPerformance'))

  /** 拿不到的指标整块隐藏，不画一条恒为 0 的假曲线（v10 `hideIfSkipped()`）。 */
  const visibleGroups = computed(() =>
    GROUPS.filter((g) => !g.skipPrefix || !Object.keys(skipped.value).some((k) => k.startsWith(g.skipPrefix as string))),
  )

  const capColumns = [
    { dataIndex: 'key', key: 'key', width: 200 },
    { dataIndex: 'reason', key: 'reason' },
  ]

  const capRows = computed(() => {
    const rows = Object.entries(skipped.value).map(([key, reason]) => ({ key, reason, ok: false }))
    return rows.length ? rows : [{ key: t('views.monitor.v10.allMetricsOk'), reason: '', ok: true }]
  })

  function seriesColumn(key: string): (number | null)[] {
    const s = series.value
    if (!s) return []
    const i = s.keys.indexOf(key)
    return i < 0 ? [] : ((s.data[i + 1] ?? []) as (number | null)[])
  }

  function hasData(g: Group): boolean {
    return g.keys.some((k) => seriesColumn(k).some((v) => v !== null))
  }

  function label(l: string): string {
    return l.startsWith('views.') ? t(l) : l
  }

  function chartOption(g: Group) {
    const s = series.value as MetricSeries
    const fmt = s.granularity === 'hour' ? 'MM-DD HH:mm' : 'HH:mm'
    const axis = (s.data[0] as number[]).map((ts) => dayjs(ts * 1000).format(fmt))
    return {
      tooltip: { trigger: 'axis' },
      legend: g.keys.length > 1 ? { top: 0 } : undefined,
      grid: { left: 48, right: 16, top: g.keys.length > 1 ? 32 : 24, bottom: 28 },
      xAxis: { type: 'category', data: axis, boundaryGap: false },
      yAxis: { type: 'value', scale: !g.stacked },
      // 缺点留空断线（v10：cron 漏跑的那几分钟应该看得出来是断的，而不是被插值连成平滑的假线）。
      series: g.keys.map((k, i) => ({
        name: label(g.labels[i]),
        type: 'line',
        showSymbol: false,
        connectNulls: false,
        data: seriesColumn(k),
        ...(g.stacked ? { stack: 'total', areaStyle: {} } : {}),
      })),
    }
  }

  async function load() {
    loading.value = true
    try {
      series.value = await fetchMetricSeries(
        GROUPS.flatMap((g) => g.keys),
        range.value,
      )
      loadError.value = false
    } catch (e) {
      // 加载失败必须说出来，不能留一个空坐标框（v10 注释）。
      loadError.value = true
      message.error(e instanceof Error ? e.message : t('views.monitor.v10.chartLoadFailed'))
    } finally {
      loading.value = false
    }
  }

  /** 能力表与 cron 状态读失败不影响曲线。 */
  async function loadCapabilities() {
    try {
      skipped.value = (await fetchMonitorCapabilities()).skipped
    } catch {
      skipped.value = {}
    }
  }

  async function loadCronStatus() {
    try {
      cronStatus.value = await fetchMonitorCronStatus()
    } catch {
      cronStatus.value = null
    }
  }

  watch(range, () => load())
  onMounted(() => {
    load()
    loadCapabilities()
    loadCronStatus()
  })

  function copyCron() {
    if (!cronStatus.value) return
    navigator.clipboard?.writeText(cronCommand(cronStatus.value.cron_url)).then(() => message.success(t('views.monitor.v10.copied')))
  }
</script>

<style scoped>
  .mac-monitor__alert {
    margin-bottom: 16px;
  }

  .mac-monitor__alert-text {
    margin-bottom: 8px;
  }

  .mac-monitor__cron {
    display: flex;
    gap: 8px;
    align-items: center;
    max-width: 760px;
  }

  .mac-monitor__toolbar {
    display: flex;
    align-items: center;
    gap: 12px;
    margin-bottom: 16px;
    flex-wrap: wrap;
  }

  .mac-monitor__chart {
    height: 240px;
  }

  .mac-monitor__empty {
    height: 240px;
    display: flex;
    align-items: center;
    justify-content: center;
    color: rgba(0, 0, 0, 0.45);
  }

  .mac-monitor__ok {
    color: #5fb878;
  }

  .mac-monitor__bad {
    color: #ff5722;
  }

  .mac-monitor__hint {
    margin: 8px 0 0;
    color: rgba(0, 0, 0, 0.45);
    font-size: 12px;
  }

  .mac-monitor__grid :deep(.ant-row) {
    margin-left: 0;
    margin-right: 0;
  }
</style>
