<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <div class="mac-order__toolbar">
      <div class="mac-flex-wrap">
        <a-select
          v-model:value="filters.status"
          allow-clear
          :placeholder="$t('views.order.orderStatus')"
          style="width: 120px"
          :options="statusOptions"
          data-testid="order-filter-status"
        />
        <a-input
          v-model:value="filters.code"
          allow-clear
          :maxlength="30"
          :placeholder="$t('views.order.searchOrderNo')"
          style="width: 200px"
          data-testid="order-filter-code"
          @press-enter="search"
        />
        <a-input
          v-model:value="filters.userId"
          allow-clear
          :placeholder="$t('views.order.memberId')"
          style="width: 120px"
          data-testid="order-filter-uid"
          @press-enter="search"
        />
        <!-- testid 挂在 span 上：a-range-picker 不透传 data-testid（实测 DOM 里为 0） -->
        <span data-testid="order-filter-range">
          <a-range-picker v-model:value="filters.range" value-format="YYYY-MM-DD" style="width: 240px" />
        </span>
        <a-button type="primary" data-testid="order-search-btn" @click="search">{{ $t('views.common.query') }}</a-button>
        <a-button data-testid="order-refresh-btn" :loading="loading" @click="load">{{ $t('views.common.refresh') }}</a-button>
        <a-button data-testid="order-callback-open-btn" @click="callbackOpen = true">
          {{ $t('components.panels.paymentCallback.title') }}
        </a-button>
        <a-button danger :disabled="!selectedKeys.length" data-testid="order-batch-del-btn" @click="removeSelected">
          {{ $t('views.order.deleteSelected') }}
        </a-button>
        <a-button danger data-testid="order-clear-btn" @click="clearAll">{{ $t('views.order.clearAll') }}</a-button>
      </div>
      <div class="mac-order__hint">{{ $t('views.order.codeFuzzyHint') }}</div>
    </div>

    <a-table
      data-testid="order-table"
      :columns="columns"
      :data-source="rows"
      :pagination="pagination"
      :row-selection="{ selectedRowKeys: selectedKeys, onChange: (keys: number[]) => (selectedKeys = keys) }"
      row-key="id"
      size="small"
      :scroll="{ x: 1280 }"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'amount'">
          {{ record.price }}
          <span class="mac-order__muted"> / {{ record.points }} {{ $t('views.order.points') }}</span>
        </template>
        <template v-else-if="column.key === 'status'">
          <a-tag :color="orderStatusColor(record.status)">{{ orderStatusLabel(record.status) }}</a-tag>
        </template>
        <template v-else-if="column.key === 'user'">
          <MacUserCell :user-id="record.user_id" :name="record.user_name" :testid="`order-user-${record.id}`" />
        </template>
        <template v-else-if="column.key === 'created_at'">{{ formatTime(record.created_at) }}</template>
        <template v-else-if="column.key === 'paid_at'">{{ formatTime(record.paid_at) }}</template>
        <template v-else-if="column.key === 'action'">
          <a class="mac-order__link" data-testid="order-detail-link" @click="openDetail(asRow(record))">
            {{ $t('views.common.detail') }}
          </a>
        </template>
      </template>
    </a-table>

    <!-- 订单详情：只读 9 个字段，用弹窗；v11 无写端点（没有删除/改状态） -->
    <a-modal
      v-model:open="detailOpen"
      :title="$t('views.order.detailTitle', { code: detail?.code || '' })"
      :width="640"
      :footer="null"
    >
      <a-spin :spinning="detailLoading">
        <a-descriptions v-if="detail" bordered size="small" :column="2" data-testid="order-detail-modal">
          <a-descriptions-item label="ID">{{ detail.id }}</a-descriptions-item>
          <a-descriptions-item :label="$t('views.order.orderNo')">{{ detail.code }}</a-descriptions-item>
          <a-descriptions-item :label="$t('views.order.member')">{{ detail.user_id }}</a-descriptions-item>
          <a-descriptions-item :label="$t('views.order.orderStatus')">
            <a-tag :color="orderStatusColor(detail.status)">{{ orderStatusLabel(detail.status) }}</a-tag>
          </a-descriptions-item>
          <a-descriptions-item :label="$t('views.order.amount')">{{ detail.price }}</a-descriptions-item>
          <a-descriptions-item :label="$t('views.order.points')">{{ detail.points }}</a-descriptions-item>
          <a-descriptions-item :label="$t('views.order.payType')">{{ detail.pay_type || '—' }}</a-descriptions-item>
          <a-descriptions-item :label="$t('views.order.downListTime')">{{ formatTime(detail.created_at) }}</a-descriptions-item>
          <a-descriptions-item :label="$t('views.order.payTime')" :span="2">{{ formatTime(detail.paid_at) }}</a-descriptions-item>
        </a-descriptions>
      </a-spin>
    </a-modal>

    <!-- 回调流水：订单的附属只读台账，按菜单约定走「按钮 + 抽屉」，不占菜单项 -->
    <a-drawer
      v-model:open="callbackOpen"
      :title="$t('components.panels.paymentCallback.title')"
      width="1080"
      destroy-on-close
      data-testid="payment-callback-drawer"
    >
      <PaymentCallbackPanel />
    </a-drawer>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import { Modal, message } from 'ant-design-vue'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import MacUserCell from '@/components/mac/MacUserCell.vue'
  import PaymentCallbackPanel from '@/components/payment/PaymentCallbackPanel.vue'
  import {
    PAYMENT_ORDER_STATUSES,
    deletePaymentOrders,
    fetchPaymentOrder,
    fetchPaymentOrderList,
    type PaymentOrder,
    type PaymentOrderAdminRow,
  } from '@/api/payment'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'OrderIndexPage' })

  const pageTitle = computed(() => t('views.order.memberOrder'))
  const loading = ref(false)
  const rows = ref<PaymentOrderAdminRow[]>([])
  const selectedKeys = ref<number[]>([])
  const filters = reactive({
    status: undefined as number | undefined,
    code: '',
    userId: '',
    range: undefined as [string, string] | undefined,
  })
  const pager = reactive({ page: 1, limit: 20, total: 0 })

  const detailOpen = ref(false)
  const detailLoading = ref(false)
  const detail = ref<PaymentOrder | null>(null)
  const callbackOpen = ref(false)

  const STATUS_LABEL_KEYS: Record<number, string> = {
    0: 'views.order.statusPending',
    1: 'views.order.statusPaid',
    2: 'views.order.statusCanceled',
  }

  function orderStatusLabel(value: number | string | undefined) {
    const key = STATUS_LABEL_KEYS[Number(value)]
    return key ? t(key) : String(value ?? '—')
  }

  function orderStatusColor(value: number | string | undefined) {
    const n = Number(value)
    if (n === 1) return 'green'
    if (n === 2) return 'default'
    return 'orange'
  }

  const statusOptions = computed(() =>
    PAYMENT_ORDER_STATUSES.map((value) => ({ label: orderStatusLabel(value), value })),
  )

  const columns = computed(() => [
    { title: 'ID', dataIndex: 'id', key: 'id', width: 72 },
    { title: t('views.order.orderNo'), dataIndex: 'code', key: 'code', width: 180 },
    { title: t('views.order.amount'), key: 'amount', width: 150 },
    { title: t('views.order.orderStatus'), key: 'status', width: 100 },
    { title: t('views.order.payType'), dataIndex: 'pay_type', key: 'pay_type', width: 100 },
    { title: t('views.order.downListTime'), key: 'created_at', width: 150 },
    { title: t('views.order.payTime'), key: 'paid_at', width: 150 },
    { title: t('views.order.member'), key: 'user', width: 180 },
    { title: t('views.common.action'), key: 'action', width: 80, fixed: 'right' as const },
  ])

  const pagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.limit,
    total: pager.total,
    showSizeChanger: true,
    showTotal: (n) => t('views.order.total', { n }),
  }))

  const asRow = (record: unknown) => record as PaymentOrder

  function formatTime(raw: string | null | undefined) {
    return raw ? String(raw).replace('T', ' ').slice(0, 16) : '—'
  }

  async function load() {
    loading.value = true
    try {
      const data = await fetchPaymentOrderList({
        page: pager.page,
        limit: pager.limit,
        status: filters.status,
        code: filters.code,
        userId: filters.userId,
        startDate: filters.range?.[0],
        endDate: filters.range?.[1],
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

  function confirmDelete(title: string, target: { ids: number[] } | { all: true }) {
    Modal.confirm({
      title,
      okType: 'danger',
      onOk: async () => {
        try {
          await deletePaymentOrders(target)
          message.success(t('views.common.deleteSuccess'))
          selectedKeys.value = []
          await load()
        } catch (e) {
          message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
        }
      },
    })
  }

  function removeSelected() {
    confirmDelete(t('views.order.deleteConfirm', { n: selectedKeys.value.length }), { ids: [...selectedKeys.value] })
  }

  function clearAll() {
    confirmDelete(t('views.order.clearConfirm'), { all: true })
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

  async function openDetail(record: PaymentOrder) {
    detailOpen.value = true
    detailLoading.value = true
    detail.value = null
    try {
      detail.value = await fetchPaymentOrder(record.id)
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
      detailOpen.value = false
    } finally {
      detailLoading.value = false
    }
  }

  onMounted(load)
</script>

<style lang="less" scoped>
  .mac-order__toolbar {
    margin-bottom: 12px;
  }

  .mac-order__hint {
    margin-top: 8px;
    color: rgb(0 0 0 / 45%);
    font-size: 12px;
    line-height: 1.5;
  }

  .mac-order__muted {
    color: rgb(0 0 0 / 45%);
  }

  .mac-order__link {
    white-space: nowrap;
  }
</style>
