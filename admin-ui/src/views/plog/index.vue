<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <div class="mac-plog__toolbar">
      <div class="mac-flex-wrap">
        <a-input
          v-model:value="filters.userId"
          allow-clear
          :placeholder="$t('views.plog.memberId')"
          style="width: 110px"
          data-testid="plog-filter-uid"
        />
        <a-select
          v-model:value="filters.bizType"
          allow-clear
          :placeholder="$t('views.plog.k09ab42')"
          style="width: 160px"
          :options="bizTypeOptions"
          data-testid="plog-filter-type"
        />
        <!-- testid 挂 span：a-range-picker 不透传 data-testid（自动化定位用） -->
        <span data-testid="plog-filter-range">
          <a-range-picker v-model:value="filters.range" value-format="YYYY-MM-DD" style="width: 240px" />
        </span>
        <a-button type="primary" data-testid="plog-search-btn" @click="search">{{ $t('views.common.search') }}</a-button>
        <a-button danger :disabled="!selectedKeys.length" data-testid="plog-batch-del-btn" @click="removeSelected">
          {{ $t('views.plog.deleteSelected') }}
        </a-button>
        <a-button danger data-testid="plog-clear-btn" @click="clearAll">{{ $t('views.plog.clearAll') }}</a-button>
      </div>
      <div class="mac-plog__hint">
        {{ $t('views.plog.ke8bd25') }}
      </div>
    </div>

    <a-table
      :columns="columns"
      :data-source="rows"
      :pagination="pagination"
      :row-selection="{ selectedRowKeys: selectedKeys, onChange: (keys: number[]) => (selectedKeys = keys) }"
      row-key="id"
      size="small"
      :scroll="{ x: 900 }"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'user'">
          <MacUserCell :user-id="record.user_id" :name="record.user_name" />
        </template>
        <template v-else-if="column.key === 'delta'">
          <span :class="Number(record.delta) >= 0 ? 'mac-plog__plus' : 'mac-plog__minus'">
            {{ Number(record.delta) >= 0 ? '+' : '' }}{{ record.delta }}
          </span>
        </template>
        <template v-else-if="column.key === 'biz_type'">
          <span :data-testid="`plog-type-${record.id}`">{{ pointsBizTypeLabel(t, record.biz_type, record.commission_level) }}</span>
        </template>
        <template v-else-if="column.key === 'created_ts'">{{ formatTime(record.created_ts) }}</template>
      </template>
    </a-table>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import { Modal, message } from 'ant-design-vue'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import MacUserCell from '@/components/mac/MacUserCell.vue'
  import {
    COMMISSION_LEVELS,
    POINTS_BIZ_TYPE_CODES,
    deletePointsLedger,
    fetchPointsLedger,
    ledgerTypeFilter,
    pointsBizTypeLabel,
    type PointsLedgerRow,
  } from '@/api/points'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'PlogIndexPage' })

  const pageTitle = computed(() => t('views.plog.pointsLog'))
  const loading = ref(false)
  const rows = ref<PointsLedgerRow[]>([])
  const filters = reactive({
    userId: '',
    bizType: undefined as string | undefined,
    range: undefined as [string, string] | undefined,
  })
  const pager = reactive({ page: 1, limit: 20, total: 0 })
  const selectedKeys = ref<number[]>([])

  /** 全部业务类型；分销佣金后面紧跟一/二/三级三项（v10 `plog_type` 4/5/6） */
  const bizTypeOptions = POINTS_BIZ_TYPE_CODES.flatMap((code) => {
    const own = { label: pointsBizTypeLabel(t, code), value: code as string }
    return code === 'invite_commission'
      ? [own, ...COMMISSION_LEVELS.map((n) => ({ label: t(`views.plog.commissionLevel${n}`), value: `commission:${n}` }))]
      : [own]
  })

  const columns = computed(() => [
    { title: 'ID', dataIndex: 'id', key: 'id', width: 72 },
    { title: t('views.plog.member'), key: 'user', width: 180 },
    { title: t('views.plog.k34d019'), key: 'delta', width: 100 },
    { title: t('views.plog.kba02fa'), dataIndex: 'balance_after', key: 'balance_after', width: 110 },
    { title: t('views.plog.k09ab42'), key: 'biz_type', width: 120 },
    { title: t('views.common.remark'), dataIndex: 'remark', key: 'remark' },
    { title: t('views.plog.time'), key: 'created_ts', width: 170 },
  ])

  const pagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.limit,
    total: pager.total,
    showSizeChanger: true,
    showTotal: (n) => t('views.plog.totalCount', { n }),
  }))

  function formatTime(ts: number | string) {
    const n = Number(ts)
    if (!n) return '—'
    const d = new Date(n * 1000)
    const pad = (v: number) => String(v).padStart(2, '0')
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}:${pad(d.getSeconds())}`
  }

  async function load() {
    loading.value = true
    try {
      const uid = String(filters.userId || '').trim()
      const data = await fetchPointsLedger({
        page: pager.page,
        limit: pager.limit,
        userId: uid ? Number(uid) : undefined,
        ...ledgerTypeFilter(filters.bizType),
        startDate: filters.range?.[0],
        endDate: filters.range?.[1],
      })
      rows.value = data.list || []
      pager.total = data.total || 0
      pager.page = data.page || pager.page
      pager.limit = data.limit || pager.limit
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  function removeSelected() {
    const ids = [...selectedKeys.value]
    Modal.confirm({
      title: t('views.plog.deleteConfirm', { n: ids.length }),
      okType: 'danger',
      onOk: async () => {
        try {
          await deletePointsLedger({ ids })
          message.success(t('views.common.deleteSuccess'))
          selectedKeys.value = []
          await load()
        } catch (e) {
          message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
        }
      },
    })
  }

  function clearAll() {
    Modal.confirm({
      title: t('views.plog.clearConfirm'),
      okType: 'danger',
      onOk: async () => {
        try {
          await deletePointsLedger({ all: true })
          message.success(t('views.common.deleteSuccess'))
          selectedKeys.value = []
          await load()
        } catch (e) {
          message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
        }
      },
    })
  }

  function search() {
    pager.page = 1
    load()
  }

  function onTableChange(p: TablePaginationConfig) {
    pager.page = p.current || 1
    pager.limit = p.pageSize || 20
    load()
  }

  onMounted(load)
</script>

<style lang="less" scoped>
  .mac-plog__toolbar {
    margin-bottom: 12px;
  }

  .mac-plog__hint {
    margin-top: 8px;
    color: rgb(0 0 0 / 45%);
    font-size: 12px;
    line-height: 1.5;
  }

  .mac-plog__plus {
    color: #52c41a;
  }

  .mac-plog__minus {
    color: #ff4d4f;
  }
</style>
