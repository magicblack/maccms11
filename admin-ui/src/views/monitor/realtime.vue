<template>
  <MacPageShell :title="pageTitle" :loading="false" :show-footer="false">
    <div class="mac-monitor-rt__toolbar">
      <!-- 状态不只靠颜色：圆点旁边永远跟着文字（v10 `realtime.html` 的无障碍约定） -->
      <span class="mac-monitor-rt__state" role="status" aria-live="polite" data-testid="monitor-rt-state">
        <span class="mac-monitor-rt__dot" :style="{ background: STATE_COLOR[state] }" aria-hidden="true" />
        <span>{{ $t(STATE_TEXT[state]) }}</span>
      </span>
      <a-button size="small" :aria-pressed="paused" data-testid="monitor-rt-pause" @click="togglePause">
        {{ paused ? $t('views.monitor.v10.resume') : $t('views.monitor.v10.pause') }}
      </a-button>
      <span class="mac-monitor-rt__muted" data-testid="monitor-rt-ts">{{ lastTs }}</span>
      <!-- ：采样时刻单独展示；请求刷新不改采样时刻，过期/无点不显示旧数 -->
      <span v-if="sampleHint" class="mac-monitor-rt__muted" data-testid="monitor-rt-sample">{{ sampleHint }}</span>
      <span class="mac-monitor-rt__muted">{{ $t('views.monitor.v10.liveHint') }}</span>
    </div>

    <div class="mac-monitor-rt__grid">
      <a-row :gutter="[16, 16]" data-testid="monitor-rt-kpis" aria-live="polite" aria-atomic="false">
        <a-col v-for="item in kpiCards" :key="item.key" :xs="12" :md="8" :lg="6">
          <a-card size="small" :data-testid="`monitor-rt-kpi-${item.key}`">
            <template #title>
              {{ $t(item.title) }}
              <a-tag v-if="item.key === 'online' && live?.online_est" class="mac-monitor-rt__est">{{ $t('views.monitor.v10.estimated') }}</a-tag>
            </template>
            <div class="mac-monitor-rt__kpi">{{ item.value }}</div>
            <VChart v-if="item.spark" class="mac-monitor-rt__spark" :option="sparkOption(item.spark, item.color)" autoresize />
          </a-card>
        </a-col>
      </a-row>
      <!-- ：在线/PV 由采样器按 stat_pv 写入；server_track 关闭只表示页面不自动采集，0 与 `--` 含义不同。数据缺口的原因要写在页面上，不能只留 `--` 让人猜。 -->
      <p class="mac-monitor-rt__muted mac-monitor-rt__source" data-testid="monitor-rt-pv-source">
        {{ $t('views.monitor.realtime.pvSourceHint') }}
      </p>
    </div>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
  import { useRoute } from 'vue-router'
  import dayjs from 'dayjs'
  import VChart from 'vue-echarts'
  import { use } from 'echarts/core'
  import { CanvasRenderer } from 'echarts/renderers'
  import { LineChart } from 'echarts/charts'
  import { GridComponent } from 'echarts/components'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import { fetchMonitorLive, type MonitorLive } from '@/api/monitorConfig'
  import { useI18n, transformI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  use([CanvasRenderer, LineChart, GridComponent])

  defineOptions({ name: 'MonitorRealtimePage' })

  /** v10 `realtime.html`：每 5 秒轮询一次 `live`（后端同样缓存 5 秒）。 */
  const POLL_MS = 5000

  type State = 'running' | 'paused' | 'offline'
  const STATE_COLOR: Record<State, string> = { running: '#5FB878', paused: '#FFB800', offline: '#FF5722' }
  const STATE_TEXT: Record<State, string> = {
    running: 'views.monitor.v10.liveRunning',
    paused: 'views.monitor.v10.livePaused',
    offline: 'views.monitor.v10.liveOffline',
  }
  const PALETTE = ['#5470c6', '#91cc75', '#fac858', '#ee6666']

  const route = useRoute()
  const live = ref<MonitorLive | null>(null)
  const paused = ref(false)
  const failed = ref(false)
  let timer: ReturnType<typeof setInterval> | null = null

  const pageTitle = computed(() => transformI18n(route.meta?.title as string) || t('views.monitor.realtime.realtimeDashboard'))

  /** 轮询失败或采集心跳不新鲜都显示「连接不上」：数字凝固在那里却显示正常，是最危险的误导（v10 注释）。 */
  const state = computed<State>(() => {
    if (paused.value) return 'paused'
    if (failed.value || (live.value && !live.value.heartbeat.alive)) return 'offline'
    return 'running'
  })

  const lastTs = computed(() => (live.value ? dayjs(live.value.ts * 1000).format('HH:mm:ss') : ''))

  /**
   * ：在线/PV 的采样时刻与有效性。`online` 为 null 时卡片已经显示 `--`（`v()`），这里补口径提示：
   * 过期的旧数绝不冒充当前值，同时把「近 5 分钟活跃访客 ≠ 并发连接数」写清楚。
   */
  const sampleHint = computed(() => {
    const d = live.value
    if (!d) return ''
    if (d.online_at === null) return t('views.monitor.v10.sampleNone')
    const at = dayjs(d.online_at * 1000).format('HH:mm')
    return d.online_stale ? t('views.monitor.v10.sampleStale', { time: at }) : t('views.monitor.v10.sampleAt', { time: at })
  })

  type Spark = (number | null)[][]

  const kpiCards = computed(() => {
    const d = live.value
    const v = (x: number | null | undefined, unit = '') => (x === null || x === undefined ? '--' : `${x}${unit}`)
    return [
      { key: 'online', title: 'views.monitor.v10.kpiOnline', value: v(d?.online) },
      { key: 'pv5m', title: 'views.monitor.v10.kpiPv5m', value: v(d?.pv5m) },
      { key: 'qps', title: 'views.monitor.v10.kpiQps', value: v(d?.qps), spark: d?.spark.req as Spark | undefined, color: PALETTE[0] },
      // p95 落在最后一桶（> 8000ms）时无法估上界，前缀「≥」（v10）。
      { key: 'p95', title: 'views.monitor.v10.kpiP95', value: d && d.p95_ms !== null ? `${d.p95_clamped ? '≥' : ''}${d.p95_ms} ms` : '--' },
      { key: 'err', title: 'views.monitor.v10.kpiErrRate', value: v(d?.err_rate, ' %') },
      { key: 'cpu', title: 'views.monitor.v10.kpiCpu', value: v(d?.cpu_pct, ' %'), spark: d?.spark.cpu as Spark | undefined, color: PALETTE[1] },
      { key: 'load', title: 'views.monitor.v10.kpiLoad1', value: v(d?.load1), spark: d?.spark.load as Spark | undefined, color: PALETTE[2] },
      { key: 'mem', title: 'views.monitor.v10.kpiMem', value: v(d?.mem_pct, ' %'), spark: d?.spark.mem as Spark | undefined, color: PALETTE[3] },
    ]
  })

  function sparkOption(spark: Spark, color: string) {
    return {
      animation: false,
      grid: { left: 0, right: 0, top: 4, bottom: 0 },
      xAxis: { type: 'category', show: false, data: spark[0], boundaryGap: false },
      yAxis: { type: 'value', show: false, scale: true },
      series: [{ type: 'line', data: spark[1], showSymbol: false, connectNulls: false, lineStyle: { width: 1.5, color }, areaStyle: { color, opacity: 0.12 } }],
    }
  }

  async function tick() {
    if (paused.value) return
    try {
      live.value = await fetchMonitorLive()
      failed.value = false
    } catch {
      failed.value = true
    }
  }

  function start() {
    stop()
    timer = setInterval(tick, POLL_MS)
  }

  function stop() {
    if (timer) {
      clearInterval(timer)
      timer = null
    }
  }

  /** 实时刷新必须可暂停：要复制一个数值、要截图时不能被 5 秒一次的刷新抢走（v10）。 */
  function togglePause() {
    paused.value = !paused.value
    if (paused.value) {
      stop()
    } else {
      start()
      tick()
    }
  }

  /** 切到后台标签页时停止轮询：没人在看，不必每 5 秒打一次服务器（v10）。 */
  function onVisibility() {
    if (document.hidden) stop()
    else if (!paused.value) {
      start()
      tick()
    }
  }

  onMounted(() => {
    document.addEventListener('visibilitychange', onVisibility)
    tick()
    // 系统开了「减弱动态效果」时默认不自动刷新，由用户手动继续（v10）。
    if (window.matchMedia?.('(prefers-reduced-motion: reduce)').matches) {
      paused.value = true
    } else {
      start()
    }
  })

  onBeforeUnmount(() => {
    stop()
    document.removeEventListener('visibilitychange', onVisibility)
  })
</script>

<style scoped>
  .mac-monitor-rt__toolbar {
    display: flex;
    align-items: center;
    gap: 12px;
    margin-bottom: 16px;
    flex-wrap: wrap;
  }

  .mac-monitor-rt__state {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    font-weight: 500;
  }

  .mac-monitor-rt__dot {
    width: 10px;
    height: 10px;
    border-radius: 50%;
    display: inline-block;
  }

  .mac-monitor-rt__muted {
    color: rgba(0, 0, 0, 0.45);
    font-size: 12px;
  }

  .mac-monitor-rt__est {
    margin-left: 6px;
  }

  .mac-monitor-rt__source {
    margin: 12px 0 0;
    line-height: 1.6;
  }

  /* 数据列用等宽数字：每 5 秒刷新，比例数字会让读数一跳一跳地抖（v10） */
  .mac-monitor-rt__kpi {
    font-size: 26px;
    font-weight: 600;
    font-variant-numeric: tabular-nums;
  }

  .mac-monitor-rt__spark {
    height: 40px;
  }

  @media (prefers-reduced-motion: reduce) {
    .mac-monitor-rt__kpi {
      transition: none !important;
    }
  }

  .mac-monitor-rt__grid :deep(.ant-row) {
    margin-left: 0;
    margin-right: 0;
  }
</style>
