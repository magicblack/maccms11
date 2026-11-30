<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <div class="mac-monitor-event__toolbar">
      <div class="mac-flex-wrap mac-flex-wrap--8">
        <a-select
          v-model:value="filters.status"
          allow-clear
          :placeholder="$t('views.monitor.event.filterStatus')"
          style="width: 140px"
          :options="statusOptions"
          data-testid="monitor-event-filter-status"
          @change="search"
        />
        <a-input
          v-model:value="filters.ruleId"
          allow-clear
          :placeholder="$t('views.monitor.event.filterRuleId')"
          style="width: 160px"
          data-testid="monitor-event-filter-rule"
          @press-enter="search"
        />
        <a-button type="primary" data-testid="monitor-event-search" @click="search">
          {{ $t('views.common.search') }}
        </a-button>
      </div>
    </div>

    <a-table
      data-testid="monitor-event-table"
      :columns="columns"
      :data-source="rows"
      :pagination="pagination"
      row-key="id"
      size="small"
      :scroll="{ x: 1400 }"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'status'">
          <a-tag :color="statusColor((record as AlertEvent).status)">
            {{ statusLabel((record as AlertEvent).status) }}
          </a-tag>
        </template>
        <template v-else-if="column.key === 'rule_name'">
          <div>{{ (record as AlertEvent).rule_name || `#${(record as AlertEvent).alert_rule_id}` }}</div>
          <a-tag :color="severityColor((record as AlertEvent).severity)">{{ $t(`views.monitor.rule.severityOptions.${(record as AlertEvent).severity}`) }}</a-tag>
        </template>
        <template v-else-if="column.key === 'value'">
          <div>{{ (record as AlertEvent).value }} / {{ (record as AlertEvent).threshold }}</div>
          <div v-if="Number((record as AlertEvent).baseline) !== 0" class="mac-monitor-event__sub">
            {{ $t('views.monitor.event.baseline') }} {{ (record as AlertEvent).baseline }}
          </div>
          <div v-if="(record as AlertEvent).summary" class="mac-monitor-event__sub">{{ (record as AlertEvent).summary }}</div>
        </template>
        <template v-else-if="column.key === 'start_ts'">
          {{ formatTs((record as AlertEvent).start_ts) }}
        </template>
        <template v-else-if="column.key === 'end_ts'">
          <span v-if="(record as AlertEvent).end_ts">{{ formatTs((record as AlertEvent).end_ts) }}</span>
          <span v-else class="mac-monitor-event__sub">—</span>
        </template>
        <template v-else-if="column.key === 'notify'">
          <div>{{ (record as AlertEvent).notify_result || '—' }}</div>
          <div v-if="(record as AlertEvent).notify_cnt > 0" class="mac-monitor-event__sub">
            {{ $t('views.monitor.event.notifyCount', { n: (record as AlertEvent).notify_cnt }) }} · {{ formatTs((record as AlertEvent).notify_ts) }}
          </div>
        </template>
        <template v-else-if="column.key === 'action'">
          <a-button
            v-if="(record as AlertEvent).status === 'triggered'"
            size="small"
            data-testid="monitor-event-ack"
            @click="doAcknowledge(record as AlertEvent)"
          >
            {{ $t('views.monitor.event.confirm') }}
          </a-button>
        </template>
      </template>
    </a-table>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import dayjs from 'dayjs'
  import { useRoute } from 'vue-router'
  import { message } from 'ant-design-vue'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import { ApiError } from '@/adapters/http'
  import { acknowledgeAlertEvent, ALERT_EVENT_STATUSES, fetchAlertEventList, type AlertEvent } from '@/api/alert'
  import { useI18n, transformI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'MonitorEventPage' })

  const route = useRoute()
  const loading = ref(false)
  const rows = ref<AlertEvent[]>([])
  const filters = reactive({
    status: undefined as AlertEvent['status'] | undefined,
    ruleId: '',
  })
  const pager = reactive({ page: 1, limit: 20, total: 0 })

  const pageTitle = computed(() => transformI18n(route.meta?.title as string) || t('views.monitor.event.alertRecords'))

  const statusOptions = computed(() =>
    ALERT_EVENT_STATUSES.map((value) => ({
      value,
      label: statusLabel(value),
    })),
  )

  const columns = computed(() => [
    { title: t('views.monitor.event.status'), key: 'status', width: 100 },
    { title: t('views.monitor.event.kb0fae0'), key: 'rule_name', width: 180 },
    { title: t('views.monitor.event.k7e6875'), dataIndex: 'metric', key: 'metric', width: 170, ellipsis: true },
    { title: t('views.monitor.event.k3f39f7'), key: 'value', width: 260 },
    { title: t('views.monitor.event.start'), key: 'start_ts', width: 170 },
    { title: t('views.monitor.event.kc7db6d'), key: 'end_ts', width: 170 },
    { title: t('views.monitor.event.notifyReason'), key: 'notify', width: 260 },
    { title: t('views.common.action'), key: 'action', width: 90, fixed: 'right' as const },
  ])

  const pagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.limit,
    total: pager.total,
    showSizeChanger: true,
    showTotal: (n) => t('views.monitor.event.totalCount', { n }),
  }))

  /** UNIX 秒 → 本地时间 `YYYY-MM-DD HH:mm:ss`；0 显示占位 */
  function formatTs(ts: number) {
    return ts > 0 ? dayjs.unix(ts).format('YYYY-MM-DD HH:mm:ss') : '—'
  }

  function severityColor(value: number) {
    if (value === 3) return 'red'
    if (value === 2) return 'orange'
    return 'default'
  }

  function statusLabel(value: string) {
    if (value === 'recovered') return t('views.monitor.event.statusRecovered')
    if (value === 'acknowledged') return t('views.monitor.event.alreadyConfirm')
    return t('views.monitor.event.statusTriggered')
  }

  function statusColor(value: string) {
    if (value === 'recovered') return 'green'
    if (value === 'acknowledged') return 'blue'
    return 'red'
  }

  async function doAcknowledge(record: AlertEvent) {
    try {
      await acknowledgeAlertEvent(Number(record.id))
      message.success(t('views.monitor.event.alreadyConfirm'))
      await load()
    } catch (e) {
      message.error(e instanceof ApiError ? e.message : t('views.common.loadFailed'))
    }
  }

  async function load() {
    loading.value = true
    try {
      const page = await fetchAlertEventList({
        page: pager.page,
        limit: pager.limit,
        status: filters.status,
        ruleId: filters.ruleId,
      })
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

  function search() {
    pager.page = 1
    load()
  }

  function onTableChange(pag: TablePaginationConfig) {
    pager.page = pag.current || 1
    pager.limit = pag.pageSize || pager.limit
    load()
  }

  onMounted(() => {
    load()
  })
</script>

<style scoped>
  .mac-monitor-event__toolbar {
    margin-bottom: 16px;
  }

  .mac-monitor-event__sub {
    margin-top: 4px;
    color: rgba(0, 0, 0, 0.45);
    font-size: 12px;
  }
</style>
