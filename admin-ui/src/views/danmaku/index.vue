<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <div class="mac-danmaku__toolbar">
      <div class="mac-flex-wrap mac-danmaku__filters">
        <a-select
          v-model:value="filters.status"
          allow-clear
          :placeholder="$t('views.common.status')"
          style="width: 120px"
          :options="statusOptions"
          data-testid="danmaku-filter-status"
        />
        <a-select
          v-model:value="filters.report"
          allow-clear
          :placeholder="$t('views.danmaku.kb832bd')"
          style="width: 120px"
          :options="reportOptions"
          data-testid="danmaku-filter-report"
        />
        <a-input
          v-model:value="filters.vod_id"
          allow-clear
          :placeholder="$t('views.danmaku.ke4510b')"
          style="width: 100px"
          data-testid="danmaku-filter-vod-id"
        />
        <a-input
          v-model:value="filters.uid"
          allow-clear
          :placeholder="$t('views.danmaku.userId')"
          style="width: 100px"
          data-testid="danmaku-filter-uid"
        />
        <a-input
          v-model:value="filters.wd"
          allow-clear
          :placeholder="$t('views.danmaku.kc7870a')"
          style="width: 220px"
          data-testid="danmaku-search-input"
          @press-enter="search"
        />
        <a-button type="primary" data-testid="danmaku-search-btn" @click="search">{{ $t('views.common.search') }}</a-button>
      </div>

      <div class="mac-flex-wrap mac-danmaku__actions">
        <a-button
          danger
          data-testid="danmaku-batch-del-btn"
          :disabled="!selectedKeys.length"
          @click="batchRemove"
        >
          {{ $t('views.danmaku.deleteCheck') }}
        </a-button>
        <a-dropdown :disabled="!selectedKeys.length">
          <a-button data-testid="danmaku-batch-status-btn">{{ $t('views.danmaku.batchStatus') }}</a-button>
          <template #overlay>
            <a-menu @click="onBatchStatusMenu">
              <a-menu-item key="1">{{ $t('views.danmaku.k30e8d1') }}</a-menu-item>
              <a-menu-item key="0">{{ $t('views.danmaku.ka724d9') }}</a-menu-item>
            </a-menu>
          </template>
        </a-dropdown>
        <a-button danger data-testid="danmaku-clear-btn" @click="clearAll">{{ $t('views.danmaku.clearAll') }}</a-button>
      </div>
    </div>

    <a-table
      :columns="columns"
      :data-source="rows"
      :pagination="pagination"
      :row-selection="rowSelection"
      row-key="danmaku_id"
      size="small"
      :scroll="{ x: 1080 }"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'source_ep'">
          {{ record.vod_sid }}/{{ record.vod_nid }}
        </template>
        <template v-else-if="column.key === 'danmaku_status'">
          <a-tag :color="Number(record.danmaku_status) === 1 ? 'green' : 'default'">
            {{ Number(record.danmaku_status) === 1 ? $t('views.danmaku.statusNormal') : $t('views.danmaku.statusBanned') }}
          </a-tag>
        </template>
        <template v-else-if="column.key === 'danmaku_text'">
          <div class="mac-danmaku__meta">
            <span class="mac-danmaku__name">{{ record.user_name }}</span>
            <span class="mac-danmaku__time">{{ $t('views.danmaku.bracketed', { n: formatTime(record.danmaku_send_time) }) }}</span>
            <span class="mac-danmaku__meta-item">{{ $t('views.danmaku.timePointBracket', { n: record.danmaku_time }) }}</span>
            <span class="mac-danmaku__meta-item">{{ $t('views.danmaku.typeBracket', { n: danmakuTypeLabel(record.danmaku_type) }) }}</span>
            <span class="mac-danmaku__meta-item" :style="{ color: record.danmaku_color }">
              {{ $t('views.danmaku.colorBracket', { n: record.danmaku_color }) }}
            </span>
            <span class="mac-danmaku__meta-item">{{ $t('views.danmaku.ipBracket', { n: formatIp(record.danmaku_ip) }) }}</span>
            <span class="mac-danmaku__meta-item">{{ $t('views.danmaku.reportBracket', { n: record.danmaku_report }) }}</span>
          </div>
          <div class="mac-danmaku__text">{{ record.danmaku_text }}</div>
        </template>
        <template v-else-if="column.key === 'action'">
          <a class="mac-danmaku__danger" @click="removeOne((record as EditableDanmaku))">{{ $t('views.common.delete') }}</a>
        </template>
      </template>
    </a-table>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import { Modal, message } from 'ant-design-vue'
  import type { MenuInfo } from 'ant-design-vue/es/menu/src/interface'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import { formatLegacyIp } from '@/api/socialCommon'
  import {
    DANMAKU_REPORT_OPTIONS,
    DANMAKU_STATUS_OPTIONS,
    danmakuTypeLabel,
    deleteDanmakus,
    fetchDanmakuList,
    patchDanmakuStatus,
    type DanmakuRow,
  } from '@/api/danmaku'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'DanmakuIndexPage' })

  type EditableDanmaku = DanmakuRow & {
    danmaku_status: number
    danmaku_type: number
  }

  const pageTitle = computed(() => t('views.danmaku.danmakuManage'))
  const loading = ref(false)
  const rows = ref<EditableDanmaku[]>([])
  const selectedKeys = ref<number[]>([])

  const filters = reactive({
    status: undefined as string | undefined,
    report: undefined as string | undefined,
    vod_id: '',
    uid: '',
    wd: '',
  })

  const pager = reactive({
    page: 1,
    limit: 20,
    total: 0,
  })

  const statusOptions = DANMAKU_STATUS_OPTIONS.map((o) => ({ label: o.label, value: o.value }))
  const reportOptions = DANMAKU_REPORT_OPTIONS.map((o) => ({ label: o.label, value: o.value }))

  const columns = computed(() => [
    { title: 'ID', dataIndex: 'danmaku_id', key: 'danmaku_id', width: 72 },
    { title: t('views.danmaku.ke4510b'), dataIndex: 'vod_id', key: 'vod_id', width: 88 },
    { title: t('views.danmaku.k069b56'), key: 'source_ep', width: 72 },
    { title: t('views.common.status'), key: 'danmaku_status', width: 96 },
    { title: t('views.danmaku.danmakuContent'), key: 'danmaku_text' },
    { title: t('views.common.action'), key: 'action', width: 80, fixed: 'right' as const },
  ])

  const pagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.limit,
    total: pager.total,
    showSizeChanger: true,
    showTotal: (n) => t('views.danmaku.total', { n }),
  }))

  const rowSelection = computed(() => ({
    selectedRowKeys: selectedKeys.value,
    onChange: (keys: (string | number)[]) => {
      selectedKeys.value = keys.map((k) => Number(k))
    },
  }))

  function normalizeRow(row: DanmakuRow): EditableDanmaku {
    return {
      ...row,
      danmaku_id: Number(row.danmaku_id),
      vod_id: Number(row.vod_id || 0),
      vod_sid: Number(row.vod_sid || 0),
      vod_nid: Number(row.vod_nid || 0),
      user_name: String(row.user_name || ''),
      danmaku_text: String(row.danmaku_text || ''),
      danmaku_time: Number(row.danmaku_time || 0),
      danmaku_type: Number(row.danmaku_type || 0),
      danmaku_color: String(row.danmaku_color || '#ffffff'),
      danmaku_send_time: Number(row.danmaku_send_time || 0),
      danmaku_ip: Number(row.danmaku_ip || 0),
      danmaku_report: Number(row.danmaku_report || 0),
      danmaku_status: Number(row.danmaku_status ?? 0),
    }
  }

  function formatTime(ts: number | string) {
    const n = Number(ts)
    if (!n) return '—'
    const d = new Date(n * 1000)
    const pad = (v: number) => String(v).padStart(2, '0')
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}:${pad(d.getSeconds())}`
  }

  function formatIp(raw: number | string) {
    return formatLegacyIp(raw)
  }

  async function load() {
    loading.value = true
    try {
      const data = await fetchDanmakuList({
        page: pager.page,
        limit: pager.limit,
        status: filters.status,
        report: filters.report,
        vod_id: filters.vod_id.trim(),
        uid: filters.uid.trim(),
        wd: filters.wd.trim(),
      })
      rows.value = (data.list || []).map(normalizeRow)
      pager.total = data.total || 0
      pager.page = data.page || pager.page
      pager.limit = data.limit || pager.limit
      selectedKeys.value = []
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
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
    pager.limit = pag.pageSize || 20
    load()
  }

  function batchRemove() {
    const ids = [...selectedKeys.value]
    if (!ids.length) return
    Modal.confirm({
      title: t('views.danmaku.confirmDeleteSelectedDanmaku'),
      okType: 'danger',
      onOk: async () => {
        await deleteDanmakus(ids)
        message.success(t('views.common.deleteSuccess'))
        await load()
      },
    })
  }

  function removeOne(record: EditableDanmaku) {
    Modal.confirm({
      title: t('views.danmaku.k0f95df'),
      okType: 'danger',
      onOk: async () => {
        await deleteDanmakus([record.danmaku_id])
        message.success(t('views.common.deleteSuccess'))
        await load()
      },
    })
  }

  async function onBatchStatusMenu(info: MenuInfo) {
    const status = String(info.key) as '0' | '1'
    const ids = [...selectedKeys.value]
    if (!ids.length) return
    try {
      await patchDanmakuStatus(ids, status)
      message.success(t('views.common.operateSuccess'))
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
    }
  }

  function clearAll() {
    Modal.confirm({
      title: t('views.danmaku.k5ecd26'),
      okType: 'danger',
      onOk: async () => {
        await deleteDanmakus([], true)
        message.success(t('views.common.deleteSuccess'))
        await load()
      },
    })
  }

  onMounted(load)
</script>

<style lang="less" scoped>
  .mac-danmaku__toolbar {
    display: flex;
    flex-wrap: wrap;
    gap: 12px;
    justify-content: space-between;
    margin-bottom: 12px;
  }

  .mac-danmaku__meta {
    margin-bottom: 4px;
    color: rgb(0 0 0 / 45%);
    font-size: 12px;
    line-height: 1.6;
  }

  .mac-danmaku__name {
    color: #1677ff;
  }

  .mac-danmaku__meta-item {
    margin-left: 12px;
  }

  .mac-danmaku__text {
    color: rgb(0 0 0 / 65%);
    font-size: 12px;
    line-height: 1.6;
  }

  .mac-danmaku__danger {
    color: #ff4d4f;
  }
</style>
