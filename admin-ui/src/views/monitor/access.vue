<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <a-tabs v-model:activeKey="activeTab" data-testid="monitor-access-tabs" @change="onTabChange">
      <a-tab-pane key="abnormal" :tab="$t('views.monitor.access.tabAbnormal')">
        <a-alert
          v-if="!abnormalTrackEnabled"
          type="warning"
          show-icon
          class="mac-monitor-access__toolbar"
          data-testid="monitor-access-track-disabled"
          :message="$t('views.monitor.access.trackDisabledHint')"
        >
          <template v-if="settingPath" #action>
            <router-link :to="settingPath">{{ $t('views.monitor.access.goSetting') }}</router-link>
          </template>
        </a-alert>
        <div class="mac-monitor-access__toolbar">
          <div class="mac-flex-wrap mac-flex-wrap--8">
            <a-radio-group
              v-model:value="abnormalFilters.hours"
              button-style="solid"
              data-testid="monitor-access-hours"
              @change="searchAbnormal"
            >
              <a-radio-button v-for="h in ABNORMAL_ACCESS_HOURS" :key="h" :value="h">
                {{ hoursLabel(h) }}
              </a-radio-button>
            </a-radio-group>
            <a-radio-group
              v-model:value="abnormalFilters.level"
              button-style="solid"
              data-testid="monitor-access-level"
              @change="searchAbnormal"
            >
              <a-radio-button :value="-1">{{ $t('views.monitor.access.levelAll') }}</a-radio-button>
              <a-radio-button :value="2">{{ $t('views.monitor.access.level.2') }}</a-radio-button>
              <a-radio-button :value="1">{{ $t('views.monitor.access.level.1') }}</a-radio-button>
            </a-radio-group>
            <span class="mac-monitor-access__banned" data-testid="monitor-access-banned-count">
              {{ $t('views.monitor.access.bannedCount') }}: <b>{{ abnormalBannedCount }}</b>
            </span>
          </div>
          <div class="mac-monitor-access__hint">{{ $t('views.monitor.access.abnormalHint') }}</div>
        </div>

        <a-table
          data-testid="monitor-access-abnormal-table"
          :columns="abnormalColumns"
          :data-source="abnormalRows"
          :pagination="abnormalPagination"
          row-key="access_ip"
          size="small"
          :scroll="{ x: 1200 }"
          @change="onAbnormalTableChange"
        >
          <template #bodyCell="{ column, record }">
            <template v-if="column.key === 'access_level'">
              <a-tag :color="levelColor(record.access_level)">{{ $t(`views.monitor.access.level.${record.access_level}`) }}</a-tag>
            </template>
            <template v-else-if="column.key === 'access_ip'">
              <code>{{ record.access_ip }}</code>
              <a-tag v-if="record.is_banned" color="black" class="mac-monitor-access__tag">
                {{ $t('views.monitor.access.bannedTag') }}
              </a-tag>
            </template>
            <template v-else-if="column.key === 'last_path'">
              <a-tooltip :title="record.last_ua || $t('views.monitor.access.emptyUa')">
                <span class="mac-monitor-access__path">{{ record.last_path || '—' }}</span>
              </a-tooltip>
            </template>
            <template v-else-if="column.key === 'action'">
              <span v-if="record.access_ip === ABNORMAL_ACCESS_OVERFLOW_IP" class="mac-monitor-access__muted">
                {{ $t('views.monitor.access.overflowHint') }}
              </span>
              <a-button
                v-else-if="record.is_banned"
                size="small"
                :loading="abnormalBusyIp === record.access_ip"
                data-testid="monitor-access-abnormal-unban"
                @click="unbanAbnormal(record as MonitorAbnormalAccessItem)"
              >
                {{ $t('views.monitor.access.kbcd3b2') }}
              </a-button>
              <a-button
                v-else
                type="link"
                danger
                size="small"
                :loading="abnormalBusyIp === record.access_ip"
                data-testid="monitor-access-abnormal-ban"
                @click="banAbnormal(record as MonitorAbnormalAccessItem)"
              >
                {{ $t('views.monitor.access.banThis') }}
              </a-button>
            </template>
          </template>
        </a-table>
      </a-tab-pane>

      <a-tab-pane key="anomalies" :tab="$t('views.monitor.access.tabAnomalies')">
        <div class="mac-monitor-access__toolbar">
          <div class="mac-flex-wrap mac-flex-wrap--8">
            <a-select
              v-model:value="anomalyFilters.type"
              allow-clear
              :placeholder="$t('views.monitor.access.detectType')"
              style="width: 160px"
              :options="typeOptions"
              data-testid="monitor-access-filter-type"
              @change="searchAnomalies"
            />
            <a-select
              v-model:value="anomalyFilters.disposition"
              allow-clear
              :placeholder="$t('views.monitor.access.dispositionLabel')"
              style="width: 120px"
              :options="dispositionOptions"
              data-testid="monitor-access-filter-disposition"
              @change="searchAnomalies"
            />
            <a-input
              v-model:value="anomalyFilters.ipOrSegment"
              allow-clear
              :placeholder="$t('views.monitor.access.filterIpSegment')"
              style="width: 180px"
              data-testid="monitor-access-filter-ip"
              @press-enter="searchAnomalies"
            />
            <span data-testid="monitor-access-filter-range">
              <a-range-picker
                v-model:value="anomalyFilters.range"
                value-format="YYYY-MM-DD"
                :placeholder="[$t('views.monitor.access.from'), $t('views.monitor.access.to')]"
                @change="searchAnomalies"
              />
            </span>
            <a-button type="primary" data-testid="monitor-access-search" @click="searchAnomalies">
              {{ $t('views.common.search') }}
            </a-button>
            <a-button data-testid="monitor-access-reset" @click="resetAnomalyFilters">
              {{ $t('views.common.reset') }}
            </a-button>
          </div>
          <div class="mac-monitor-access__hint">{{ $t('views.monitor.access.ipSegmentHint') }}</div>
        </div>

        <a-table
          data-testid="monitor-access-anomaly-table"
          :columns="anomalyColumns"
          :data-source="anomalyRows"
          :pagination="anomalyPagination"
          row-key="id"
          size="small"
          :scroll="{ x: 1200 }"
          @change="onAnomalyTableChange"
        >
          <template #bodyCell="{ column, record }">
            <template v-if="column.key === 'type'">
              <a-tag>{{ anomalyTypeLabel(record.type) }}</a-tag>
            </template>
            <template v-else-if="column.key === 'ip_or_segment'">
              <code>{{ record.ip_or_segment }}</code>
            </template>
            <template v-else-if="column.key === 'disposition'">
              <a-tag :color="dispositionColor(record.disposition)">{{ dispositionLabel(record.disposition) }}</a-tag>
            </template>
            <template v-else-if="column.key === 'time'">
              <div>{{ formatTime(record.first_seen_at) }}</div>
              <div class="mac-monitor-access__sub">{{ formatTime(record.last_seen_at) }}</div>
            </template>
            <template v-else-if="column.key === 'action'">
              <a-button
                type="link"
                danger
                size="small"
                data-testid="monitor-access-anomaly-ban"
                @click="banFromAnomaly(record as AccessAnomaly)"
              >
                {{ $t('views.monitor.access.banThis') }}
              </a-button>
            </template>
          </template>
        </a-table>
      </a-tab-pane>

      <a-tab-pane key="blocks" :tab="$t('views.monitor.access.tabBlocks')">
        <div class="mac-monitor-access__toolbar">
          <div class="mac-flex-wrap mac-flex-wrap--8">
            <a-select
              v-model:value="blockFilters.source"
              allow-clear
              :placeholder="$t('views.monitor.access.filterSource')"
              style="width: 120px"
              :options="sourceOptions"
              data-testid="monitor-access-filter-source"
              @change="searchBlocks"
            />
            <a-select
              v-model:value="blockFilters.active"
              allow-clear
              :placeholder="$t('views.monitor.access.filterActive')"
              style="width: 120px"
              :options="activeOptions"
              data-testid="monitor-access-filter-active"
              @change="searchBlocks"
            />
            <a-button type="primary" data-testid="monitor-access-search-blocks" @click="searchBlocks">
              {{ $t('views.common.search') }}
            </a-button>
            <a-button data-testid="monitor-access-reset-blocks" @click="resetBlockFilters">
              {{ $t('views.common.reset') }}
            </a-button>
            <a-button type="primary" danger data-testid="monitor-access-manual-ban" @click="openBanModal">
              {{ $t('views.monitor.access.manualBan') }}
            </a-button>
          </div>
        </div>

        <a-table
          data-testid="monitor-access-block-table"
          :columns="blockColumns"
          :data-source="blockRows"
          :pagination="blockPagination"
          row-key="id"
          size="small"
          :scroll="{ x: 1100 }"
          @change="onBlockTableChange"
        >
          <template #bodyCell="{ column, record }">
            <template v-if="column.key === 'ip_or_cidr'">
              <code>{{ record.ip_or_cidr }}</code>
            </template>
            <template v-else-if="column.key === 'source'">
              {{ sourceLabel(record.source) }}
            </template>
            <template v-else-if="column.key === 'status'">
              <a-tag :color="blockStatusColor(record as IpBlock)">{{ blockStatusLabel(record as IpBlock) }}</a-tag>
            </template>
            <template v-else-if="column.key === 'expires_at'">{{ formatTime(record.expires_at) }}</template>
            <template v-else-if="column.key === 'created_at'">{{ formatTime(record.created_at) }}</template>
            <template v-else-if="column.key === 'action'">
              <a-button
                v-if="isIpBlockActive(record as IpBlock)"
                size="small"
                data-testid="monitor-access-unban"
                @click="unban(record as IpBlock)"
              >
                {{ $t('views.monitor.access.kbcd3b2') }}
              </a-button>
              <span v-else class="mac-monitor-access__muted">—</span>
            </template>
          </template>
        </a-table>
      </a-tab-pane>
    </a-tabs>

    <a-modal
      v-model:open="banModalOpen"
      :title="$t('views.monitor.access.banModalTitle')"
      :confirm-loading="banSaving"
      destroy-on-close
      data-testid="monitor-access-ban-modal"
      @ok="submitBan"
    >
      <a-form layout="vertical">
        <a-form-item :label="$t('views.monitor.access.banIpLabel')" required>
          <a-input v-model:value="banForm.ipOrCidr" data-testid="monitor-access-ban-ip" />
        </a-form-item>
        <a-form-item :label="$t('views.monitor.access.banReasonLabel')" required>
          <a-textarea v-model:value="banForm.reason" :rows="3" data-testid="monitor-access-ban-reason" />
        </a-form-item>
        <a-form-item :label="$t('views.monitor.access.banDurationLabel')">
          <a-input-number
            v-model:value="banForm.durationSeconds"
            :min="IP_BLOCK_DURATION_MIN"
            :max="IP_BLOCK_DURATION_MAX"
            style="width: 100%"
            data-testid="monitor-access-ban-duration"
          />
          <div class="mac-monitor-access__hint">{{ $t('views.monitor.access.banDurationHint') }}</div>
        </a-form-item>
      </a-form>
    </a-modal>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import { useRoute, useRouter } from 'vue-router'
  import { Modal, message } from 'ant-design-vue'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import { ApiError } from '@/adapters/http'
  import {
    ABNORMAL_ACCESS_HOURS,
    ABNORMAL_ACCESS_OVERFLOW_IP,
    ABNORMAL_ACCESS_PER_PAGE,
    ANOMALY_DISPOSITIONS,
    ANOMALY_TYPES,
    IP_BLOCK_DURATION_MAX,
    IP_BLOCK_DURATION_MIN,
    IP_BLOCK_SOURCES,
    createIpBlock,
    fetchAbnormalAccess,
    fetchAccessAnomalyList,
    fetchIpBlockList,
    isIpBlockActive,
    revokeIpBlock,
    unbanIp,
    type AccessAnomaly,
    type MonitorAbnormalAccessItem,
    type AnomalyDisposition,
    type AnomalyType,
    type IpBlock,
  } from '@/api/security'
  import { useI18n, transformI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'MonitorAccessPage' })

  const route = useRoute()
  const router = useRouter()
  const loading = ref(false)
  const activeTab = ref('abnormal')

  const abnormalRows = ref<MonitorAbnormalAccessItem[]>([])
  const abnormalFilters = reactive({ hours: 24 as number, level: -1 as -1 | 0 | 1 | 2 })
  const abnormalPager = reactive({ page: 1, total: 0 })
  const abnormalBannedCount = ref(0)
  const abnormalTrackEnabled = ref(true)
  const abnormalBusyIp = ref('')
  const settingPath = computed(() => router.getRoutes().find((r) => r.path.endsWith('/monitor/setting'))?.path ?? '')

  const anomalyRows = ref<AccessAnomaly[]>([])
  const anomalyFilters = reactive({
    type: undefined as AnomalyType | undefined,
    disposition: undefined as AnomalyDisposition | undefined,
    ipOrSegment: '',
    range: undefined as [string, string] | undefined,
  })
  const anomalyPager = reactive({ page: 1, limit: 20, total: 0 })

  const blockRows = ref<IpBlock[]>([])
  const blockFilters = reactive({
    source: undefined as '' | 'auto' | 'manual' | undefined,
    active: 1 as 0 | 1 | '' | undefined,
  })
  const blockPager = reactive({ page: 1, limit: 20, total: 0 })

  const banModalOpen = ref(false)
  const banSaving = ref(false)
  const banForm = reactive({
    ipOrCidr: '',
    reason: '',
    durationSeconds: 86400 as number | undefined,
  })

  const pageTitle = computed(() => transformI18n(route.meta?.title as string) || t('views.monitor.access.abnormalAccess'))

  const typeOptions = computed(() =>
    ANOMALY_TYPES.map((value) => ({ value, label: t(`views.monitor.access.type.${value}`) })),
  )
  const dispositionOptions = computed(() =>
    ANOMALY_DISPOSITIONS.map((value) => ({ value, label: t(`views.monitor.access.disposition.${value}`) })),
  )
  const sourceOptions = computed(() =>
    IP_BLOCK_SOURCES.map((value) => ({ value, label: t(`views.monitor.access.source.${value}`) })),
  )
  const activeOptions = computed(() => [
    { value: 1, label: t('views.monitor.access.activeOnly') },
    { value: 0, label: t('views.monitor.access.inactiveOnly') },
  ])

  const abnormalColumns = computed(() => [
    { title: t('views.monitor.access.levelLabel'), key: 'access_level', width: 80 },
    { title: 'IP', key: 'access_ip', width: 200 },
    { title: t('views.monitor.access.riskScore'), dataIndex: 'risk_score', key: 'risk_score', width: 80 },
    { title: t('views.monitor.access.hits'), dataIndex: 'hit_cnt', key: 'hit_cnt', width: 80 },
    { title: '4xx', dataIndex: 'err4_cnt', key: 'err4_cnt', width: 70 },
    { title: '5xx', dataIndex: 'err5_cnt', key: 'err5_cnt', width: 70 },
    { title: t('views.monitor.access.scan'), dataIndex: 'scan_cnt', key: 'scan_cnt', width: 70 },
    { title: t('views.monitor.access.badUa'), dataIndex: 'bad_ua_cnt', key: 'bad_ua_cnt', width: 80 },
    { title: t('views.monitor.access.blocked'), dataIndex: 'blocked_cnt', key: 'blocked_cnt', width: 80 },
    { title: t('views.monitor.access.lastPath'), key: 'last_path', ellipsis: true },
    { title: t('views.common.action'), key: 'action', width: 140, fixed: 'right' as const },
  ])

  const abnormalPagination = computed<TablePaginationConfig>(() => ({
    current: abnormalPager.page,
    pageSize: ABNORMAL_ACCESS_PER_PAGE,
    total: abnormalPager.total,
    showSizeChanger: false,
    showTotal: (n) => t('views.monitor.access.totalCount', { n }),
  }))

  const anomalyColumns = computed(() => [
    { title: t('views.monitor.access.detectType'), key: 'type', width: 120 },
    { title: t('views.monitor.access.ipSegment'), key: 'ip_or_segment', width: 160 },
    { title: t('views.monitor.access.matchedRule'), dataIndex: 'matched_rule', key: 'matched_rule', ellipsis: true },
    { title: t('views.monitor.access.hitCount'), dataIndex: 'hit_count', key: 'hit_count', width: 90 },
    { title: t('views.monitor.access.dispositionLabel'), key: 'disposition', width: 100 },
    { title: t('views.monitor.access.reason'), dataIndex: 'reason', key: 'reason', ellipsis: true },
    { title: t('views.monitor.access.firstSeen'), key: 'time', width: 170 },
    { title: t('views.common.action'), key: 'action', width: 90, fixed: 'right' as const },
  ])

  const blockColumns = computed(() => [
    { title: t('views.monitor.access.ipOrCidr'), key: 'ip_or_cidr', width: 160 },
    { title: t('views.monitor.access.reason'), dataIndex: 'reason', key: 'reason', ellipsis: true },
    { title: t('views.monitor.access.sourceLabel'), key: 'source', width: 90 },
    { title: t('views.monitor.access.createdBy'), dataIndex: 'created_by', key: 'created_by', width: 100 },
    { title: t('views.monitor.access.status'), key: 'status', width: 100 },
    { title: t('views.monitor.access.expiresAt'), key: 'expires_at', width: 160 },
    { title: t('views.monitor.access.createdAt'), key: 'created_at', width: 160 },
    { title: t('views.common.action'), key: 'action', width: 90, fixed: 'right' as const },
  ])

  const anomalyPagination = computed<TablePaginationConfig>(() => ({
    current: anomalyPager.page,
    pageSize: anomalyPager.limit,
    total: anomalyPager.total,
    showSizeChanger: true,
    showTotal: (n) => t('views.monitor.access.totalCount', { n }),
  }))

  const blockPagination = computed<TablePaginationConfig>(() => ({
    current: blockPager.page,
    pageSize: blockPager.limit,
    total: blockPager.total,
    showSizeChanger: true,
    showTotal: (n) => t('views.monitor.access.totalCount', { n }),
  }))

  function formatTime(raw: string | null | undefined) {
    return raw ? String(raw).replace('T', ' ').slice(0, 19) : '—'
  }

  function hoursLabel(hours: number) {
    return t(`views.monitor.access.hours.${hours}`)
  }

  function levelColor(level: number) {
    if (level === 2) return 'red'
    if (level === 1) return 'orange'
    return 'default'
  }

  async function loadAbnormal() {
    loading.value = true
    try {
      const page = await fetchAbnormalAccess({
        hours: abnormalFilters.hours,
        level: abnormalFilters.level === -1 ? undefined : abnormalFilters.level,
        page: abnormalPager.page,
      })
      abnormalRows.value = page.list
      abnormalPager.total = page.total
      abnormalPager.page = page.page
      abnormalBannedCount.value = page.bannedCount
      abnormalTrackEnabled.value = page.trackEnabled
    } catch (e) {
      message.error(e instanceof ApiError ? e.message : t('views.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  function searchAbnormal() {
    abnormalPager.page = 1
    loadAbnormal()
  }

  function onAbnormalTableChange(pag: TablePaginationConfig) {
    abnormalPager.page = pag.current || 1
    loadAbnormal()
  }

  /** v10 `access_ban`：确认后永久封禁（manual），原因固定为「异常访问页封禁」 */
  function banAbnormal(record: MonitorAbnormalAccessItem) {
    Modal.confirm({
      title: t('views.monitor.access.banThis'),
      content: t('views.monitor.access.banConfirm', { ip: record.access_ip }),
      okType: 'danger',
      async onOk() {
        abnormalBusyIp.value = record.access_ip
        try {
          await createIpBlock({ ipOrCidr: record.access_ip, reason: t('views.monitor.access.banReasonAbnormal'), permanent: true })
          message.success(t('views.monitor.access.kc1e541'))
          await loadAbnormal()
        } catch (e) {
          if (e instanceof ApiError && e.error === 'ip_whitelisted') message.error(t('views.monitor.access.ipWhitelisted'))
          else message.error(e instanceof ApiError ? e.message : t('views.common.saveFailed'))
        } finally {
          abnormalBusyIp.value = ''
        }
      },
    })
  }

  function unbanAbnormal(record: MonitorAbnormalAccessItem) {
    Modal.confirm({
      title: t('views.monitor.access.kbcd3b2'),
      content: t('views.monitor.access.unbanConfirm', { ip: record.access_ip }),
      okType: 'danger',
      async onOk() {
        abnormalBusyIp.value = record.access_ip
        try {
          await unbanIp(record.access_ip)
          message.success(t('views.monitor.access.k890d80'))
          await loadAbnormal()
        } catch (e) {
          message.error(e instanceof ApiError ? e.message : t('views.common.saveFailed'))
        } finally {
          abnormalBusyIp.value = ''
        }
      },
    })
  }

  function anomalyTypeLabel(value: AnomalyType) {
    return t(`views.monitor.access.type.${value}`)
  }

  function dispositionLabel(value: AnomalyDisposition) {
    return t(`views.monitor.access.disposition.${value}`)
  }

  function dispositionColor(value: AnomalyDisposition) {
    if (value === 'block') return 'red'
    if (value === 'throttle') return 'orange'
    return 'default'
  }

  function sourceLabel(value: string) {
    return t(`views.monitor.access.source.${value}`)
  }

  function blockStatusLabel(row: IpBlock) {
    if (row.revoked_at != null) return t('views.monitor.access.statusRevoked')
    if (isIpBlockActive(row)) return t('views.monitor.access.statusActive')
    return t('views.monitor.access.statusExpired')
  }

  function blockStatusColor(row: IpBlock) {
    if (row.revoked_at != null) return 'default'
    if (isIpBlockActive(row)) return 'red'
    return 'orange'
  }

  async function loadAnomalies() {
    loading.value = true
    try {
      const page = await fetchAccessAnomalyList({
        page: anomalyPager.page,
        limit: anomalyPager.limit,
        type: anomalyFilters.type ?? '',
        disposition: anomalyFilters.disposition ?? '',
        ipOrSegment: anomalyFilters.ipOrSegment.trim(),
        from: anomalyFilters.range?.[0],
        to: anomalyFilters.range?.[1],
      })
      anomalyRows.value = page.list
      anomalyPager.total = page.total
      anomalyPager.page = page.page
      anomalyPager.limit = page.limit
    } catch (e) {
      message.error(e instanceof ApiError ? e.message : t('views.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  async function loadBlocks() {
    loading.value = true
    try {
      const page = await fetchIpBlockList({
        page: blockPager.page,
        limit: blockPager.limit,
        source: blockFilters.source ?? '',
        active: blockFilters.active ?? '',
      })
      blockRows.value = page.list
      blockPager.total = page.total
      blockPager.page = page.page
      blockPager.limit = page.limit
    } catch (e) {
      message.error(e instanceof ApiError ? e.message : t('views.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  function searchAnomalies() {
    anomalyPager.page = 1
    loadAnomalies()
  }

  function resetAnomalyFilters() {
    anomalyFilters.type = undefined
    anomalyFilters.disposition = undefined
    anomalyFilters.ipOrSegment = ''
    anomalyFilters.range = undefined
    searchAnomalies()
  }

  function searchBlocks() {
    blockPager.page = 1
    loadBlocks()
  }

  function resetBlockFilters() {
    blockFilters.source = undefined
    blockFilters.active = 1
    searchBlocks()
  }

  function onTabChange(key: string | number) {
    if (key === 'abnormal') loadAbnormal()
    if (key === 'anomalies' && anomalyRows.value.length === 0 && anomalyPager.total === 0) loadAnomalies()
    if (key === 'blocks' && blockRows.value.length === 0 && blockPager.total === 0) loadBlocks()
  }

  function onAnomalyTableChange(pag: TablePaginationConfig) {
    anomalyPager.page = pag.current || 1
    anomalyPager.limit = pag.pageSize || anomalyPager.limit
    loadAnomalies()
  }

  function onBlockTableChange(pag: TablePaginationConfig) {
    blockPager.page = pag.current || 1
    blockPager.limit = pag.pageSize || blockPager.limit
    loadBlocks()
  }

  function openBanModal() {
    banForm.ipOrCidr = ''
    banForm.reason = ''
    banForm.durationSeconds = 86400
    banModalOpen.value = true
  }

  /** 异常访问行一键封禁：预填 IP 与原因，站长确认后提交 */
  function banFromAnomaly(record: AccessAnomaly) {
    banForm.ipOrCidr = record.ip_or_segment
    banForm.reason = record.reason || record.matched_rule
    banForm.durationSeconds = 86400
    banModalOpen.value = true
  }

  async function submitBan() {
    if (!banForm.ipOrCidr.trim() || !banForm.reason.trim()) {
      message.warning(t('views.monitor.access.banRequired'))
      return
    }
    banSaving.value = true
    try {
      await createIpBlock({
        ipOrCidr: banForm.ipOrCidr,
        reason: banForm.reason,
        durationSeconds: banForm.durationSeconds,
      })
      message.success(t('views.monitor.access.kc1e541'))
      banModalOpen.value = false
      blockFilters.source = undefined
      blockFilters.active = 1
      searchBlocks()
    } catch (e) {
      if (e instanceof ApiError && e.error === 'ip_whitelisted') {
        message.error(t('views.monitor.access.ipWhitelisted'))
      } else if (e instanceof ApiError && (e.error === 'ip_block_self' || e.error === 'ip_block_site')) {
        message.error(e.message)
      } else {
        message.error(e instanceof ApiError ? e.message : t('views.common.saveFailed'))
      }
    } finally {
      banSaving.value = false
    }
  }

  function unban(record: IpBlock) {
    Modal.confirm({
      title: t('views.monitor.access.kbcd3b2'),
      content: t('views.monitor.access.unbanConfirm', { ip: record.ip_or_cidr }),
      okType: 'danger',
      async onOk() {
        try {
          await revokeIpBlock(record.id)
          message.success(t('views.monitor.access.k890d80'))
          loadBlocks()
        } catch (e) {
          message.error(e instanceof ApiError ? e.message : t('views.common.saveFailed'))
          throw e
        }
      },
    })
  }

  onMounted(() => {
    loadAbnormal()
  })
</script>

<style scoped>
  .mac-monitor-access__toolbar {
    margin-bottom: 16px;
  }

  .mac-monitor-access__hint {
    margin-top: 8px;
    color: rgba(0, 0, 0, 0.45);
    font-size: 12px;
  }

  .mac-monitor-access__sub {
    color: rgba(0, 0, 0, 0.45);
    font-size: 12px;
  }

  .mac-monitor-access__banned {
    align-self: center;
    margin-left: 12px;
    color: rgba(0, 0, 0, 0.45);
  }

  .mac-monitor-access__tag {
    margin-left: 6px;
  }

  .mac-monitor-access__path {
    display: inline-block;
    max-width: 260px;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    vertical-align: bottom;
  }

  .mac-monitor-access__muted {
    color: rgba(0, 0, 0, 0.25);
  }
</style>
