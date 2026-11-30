<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <div class="mac-cash__toolbar">
      <div class="mac-flex-wrap">
        <a-select
          v-model:value="filters.status"
          allow-clear
          :placeholder="$t('views.common.status')"
          style="width: 130px"
          :options="statusOptions"
          data-testid="cash-filter-status"
        />
        <a-input
          v-model:value="filters.userId"
          allow-clear
          :placeholder="$t('views.cash.memberId')"
          style="width: 110px"
          data-testid="cash-filter-uid"
          @press-enter="search"
        />
        <a-input
          v-model:value="filters.keyword"
          allow-clear
          :maxlength="50"
          :placeholder="$t('views.cash.bankNoKeyword')"
          style="width: 180px"
          data-testid="cash-filter-keyword"
          @press-enter="search"
        />
        <a-button type="primary" data-testid="cash-search-btn" @click="search">{{ $t('views.common.query') }}</a-button>
        <a-button :loading="loading" @click="load">{{ $t('views.common.refresh') }}</a-button>
        <a-button
          type="primary"
          ghost
          :disabled="!selectedKeys.length"
          data-testid="cash-batch-approve-btn"
          @click="approveSelected"
        >
          {{ $t('views.cash.approveSelected') }}
        </a-button>
      </div>
      <div class="mac-cash__hint">
        {{ $t('views.cash.k645495') }}
      </div>
    </div>

    <a-table
      data-testid="cash-table"
      :columns="columns"
      :data-source="rows"
      :pagination="pagination"
      :row-selection="{
        selectedRowKeys: selectedKeys,
        onChange: (keys: number[]) => (selectedKeys = keys),
        getCheckboxProps: (r: CashApplicationAdminRow) => ({ disabled: Number(r.status) !== 0 }),
      }"
      row-key="id"
      size="small"
      :scroll="{ x: 1170 }"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'user'">
          <MacUserCell :user-id="record.user_id" :name="record.user_name" :testid="`cash-user-${record.id}`" />
        </template>
        <template v-else-if="column.key === 'amount'">
          <span class="mac-cash__money">{{ formatAmount(record.money) }} {{ $t('views.cash.kc16655') }}</span>
          <span class="mac-cash__muted"> / {{ record.points }} {{ $t('views.cash.points') }}</span>
        </template>
        <template v-else-if="column.key === 'account'">
          {{ record.payee_name }} · {{ record.bank_name }} · {{ record.bank_no }}
        </template>
        <template v-else-if="column.key === 'status'">
          <a-tag :color="cashStatusColor(record.status)">{{ cashStatusLabel(record.status) }}</a-tag>
        </template>
        <template v-else-if="column.key === 'audited'">{{ auditedLabel(record) }}</template>
        <template v-else-if="column.key === 'created_at'">{{ formatTime(record.created_at) }}</template>
        <template v-else-if="column.key === 'action'">
          <a-space v-if="Number(record.status) === 0" size="small" wrap>
            <a data-testid="cash-approve-link" @click="review(record, 'approve')">{{ $t('views.cash.pass') }}</a>
            <a class="mac-cash__danger" data-testid="cash-reject-link" @click="review(record, 'reject')">{{ $t('views.cash.reject') }}</a>
          </a-space>
          <span v-else class="mac-cash__muted">{{ $t('views.cash.k5ad605') }}</span>
        </template>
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
    CASH_STATUS_OPTIONS,
    approveCash,
    approveCashBatch,
    cashStatusColor,
    cashStatusLabel,
    fetchCashList,
    formatAmount,
    rejectCash,
    type CashApplicationAdmin,
    type CashApplicationAdminRow,
  } from '@/api/cash'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'CashIndexPage' })

  const pageTitle = computed(() => t('views.cash.withdrawRecord'))
  const loading = ref(false)
  const rows = ref<CashApplicationAdminRow[]>([])
  const selectedKeys = ref<number[]>([])
  const filters = reactive({ status: undefined as number | undefined, userId: '', keyword: '' })
  const pager = reactive({ page: 1, limit: 20, total: 0 })

  const statusOptions = CASH_STATUS_OPTIONS.map((o) => ({ label: o.label, value: o.value }))

  const columns = computed(() => [
    { title: 'ID', dataIndex: 'id', key: 'id', width: 72 },
    { title: t('views.cash.member'), key: 'user', width: 170 },
    { title: t('views.cash.k31acf8'), key: 'amount', width: 170 },
    { title: t('views.cash.k6baf81'), key: 'account', width: 260 },
    { title: t('views.common.status'), key: 'status', width: 100 },
    { title: t('views.cash.k82da89'), key: 'audited', width: 120 },
    { title: t('views.cash.k5ba072'), key: 'created_at', width: 150 },
    { title: t('views.common.action'), key: 'action', width: 130, fixed: 'right' as const },
  ])

  const pagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.limit,
    total: pager.total,
    showSizeChanger: true,
    showTotal: (n) => t('views.cash.total', { n }),
  }))

  function formatTime(raw: string | null | undefined) {
    return raw ? String(raw).slice(0, 16) : '—'
  }

  function auditedLabel(row: Record<string, unknown>) {
    if (!row.audited_at) return '—'
    const by = Number(row.audited_by || 0)
    return `${formatTime(String(row.audited_at))}${by ? ` ${t('views.cash.auditBySuffix', { by })}` : ''}`
  }

  async function load() {
    loading.value = true
    try {
      const data = await fetchCashList({
        page: pager.page,
        limit: pager.limit,
        status: filters.status,
        userId: filters.userId,
        keyword: filters.keyword,
      })
      rows.value = data.list
      pager.total = data.total
      pager.page = data.page
      pager.limit = data.limit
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

  function approveSelected() {
    const ids = [...selectedKeys.value]
    Modal.confirm({
      title: t('views.cash.approveSelectedConfirm', { n: ids.length }),
      content: t('views.cash.kebe245'),
      onOk: async () => {
        try {
          const res = await approveCashBatch(ids)
          message.success(t('views.cash.approveSelectedDone', { n: res.approved.length, skipped: res.skipped.length }))
          selectedKeys.value = []
          await load()
        } catch (e) {
          message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
        }
      },
    })
  }

  function review(record: Record<string, unknown>, action: 'approve' | 'reject') {
    const row = record as unknown as CashApplicationAdmin
    const isApprove = action === 'approve'
    Modal.confirm({
      title: isApprove
        ? t('views.cash.confirmPass', { id: row.id, amount: formatAmount(row.money) })
        : t('views.cash.confirmReject', { id: row.id }),
      content: isApprove
        ? t('views.cash.kebe245')
        : t('views.cash.ke295c3'),
      okType: isApprove ? 'primary' : 'danger',
      onOk: async () => {
        try {
          if (isApprove) await approveCash(row.id)
          else await rejectCash(row.id)
          message.success(isApprove ? t('views.cash.alreadyPass') : t('views.cash.alreadyReject'))
          await load()
        } catch (e) {
          message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
        }
      },
    })
  }

  onMounted(load)
</script>

<style lang="less" scoped>
  .mac-cash__toolbar {
    margin-bottom: 12px;
  }

  .mac-cash__hint {
    margin-top: 8px;
    color: rgb(0 0 0 / 45%);
    font-size: 12px;
    line-height: 1.5;
  }

  .mac-cash__money {
    color: #52c41a;
    font-weight: 600;
  }

  .mac-cash__muted {
    color: rgb(0 0 0 / 45%);
  }

  .mac-cash__danger {
    color: #ff4d4f;
  }
</style>
