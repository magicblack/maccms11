<!--
  兑换订单面板：积分商城的下钻视图，由「积分商城」页的按钮 + 抽屉打开（不占菜单项）。
-->
<template>
  <div class="mac-mallorder">
    <div class="mac-mallorder__toolbar">
      <a-select
        v-model:value="status"
        allow-clear
        :placeholder="$t('components.panels.common.status')"
        style="width: 140px"
        :options="statusOptions"
        data-testid="mallorder-filter-status"
      />
      <a-button type="primary" data-testid="mallorder-search-btn" @click="search">{{ $t('components.panels.common.query') }}</a-button>
      <a-button :loading="loading" @click="load">{{ $t('components.panels.common.refresh') }}</a-button>
    </div>

    <a-table
      data-testid="mallorder-table"
      :columns="columns"
      :data-source="rows"
      :pagination="pagination"
      row-key="id"
      size="small"
      :scroll="{ x: 980 }"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'goods'">
          {{ record.goods_name }}
          <span class="mac-mallorder__muted">· {{ typeLabel(record.goods_type) }}</span>
        </template>
        <template v-else-if="column.key === 'points'">
          {{ record.points }}
          <span class="mac-mallorder__muted">×{{ record.quantity }}</span>
        </template>
        <template v-else-if="column.key === 'status'">
          <a-tag :color="statusColor(record.status)">{{ orderStatusLabel(record.status) }}</a-tag>
        </template>
        <template v-else-if="column.key === 'delivery'">{{ deliveryLabel(record) }}</template>
        <template v-else-if="column.key === 'created_at'">{{ formatTime(record.created_at) }}</template>
        <template v-else-if="column.key === 'action'">
          <a
            v-if="Number(record.status) === 0"
            data-testid="mallorder-complete-link"
            @click="complete(record)"
          >
            {{ $t('components.panels.mallOrder.markComplete') }}
          </a>
          <span v-else class="mac-mallorder__muted">—</span>
        </template>
      </template>
    </a-table>
  </div>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import { Modal, message } from 'ant-design-vue'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import {
    MALL_ORDER_STATUS_OPTIONS,
    completeMallOrder,
    fetchMallOrderList,
    type MallOrder,
  } from '@/api/mall'
  import { useI18n } from '@/hooks/useI18n'

  defineOptions({ name: 'MallOrderPanel' })

  const { t } = useI18n()

  const ORDER_STATUS_LABEL_KEYS: Record<string, string> = {
    0: 'components.panels.mallOrder.statusPending',
    1: 'components.panels.mallOrder.statusDone',
    2: 'components.panels.mallOrder.statusCanceled',
  }
  const GOODS_TYPE_LABEL_KEYS: Record<string, string> = {
    vip: 'components.panels.mallOrder.typeVip',
    entity: 'components.panels.mallOrder.typeEntity',
  }
  const orderStatusLabel = (v: number | string | undefined) => {
    const key = ORDER_STATUS_LABEL_KEYS[String(v)]
    if (key) return t(key)
    return MALL_ORDER_STATUS_OPTIONS.find((o) => o.value === Number(v))?.label ?? String(v ?? '—')
  }
  const typeLabel = (v: string | undefined) => {
    const key = v ? GOODS_TYPE_LABEL_KEYS[v] : undefined
    return key ? t(key) : String(v ?? '—')
  }

  const loading = ref(false)
  const rows = ref<MallOrder[]>([])
  const status = ref<number | undefined>(undefined)
  const pager = reactive({ page: 1, limit: 20, total: 0 })

  const statusOptions = computed(() =>
    MALL_ORDER_STATUS_OPTIONS.map((o) => ({
      ...o,
      label: t(ORDER_STATUS_LABEL_KEYS[String(o.value)] ?? '') || o.label,
    })),
  )

  const columns = computed(() => [
    { title: 'ID', dataIndex: 'id', key: 'id', width: 72 },
    { title: t('components.panels.common.member'), dataIndex: 'user_id', key: 'user_id', width: 84 },
    { title: t('components.panels.mallOrder.colGoods'), key: 'goods', width: 220 },
    { title: t('components.panels.mallOrder.colPoints'), key: 'points', width: 110 },
    { title: t('components.panels.common.status'), key: 'status', width: 100 },
    { title: t('components.panels.mallOrder.colDelivery'), key: 'delivery', width: 240 },
    { title: t('components.panels.mallOrder.colCreatedAt'), key: 'created_at', width: 170 },
    { title: t('components.panels.common.action'), key: 'action', width: 110, fixed: 'right' as const },
  ])

  const pagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.limit,
    total: pager.total,
    showSizeChanger: true,
    showTotal: (total) => t('components.panels.common.totalCount', { n: total }),
  }))

  function statusColor(value: number | string) {
    const n = Number(value)
    if (n === 1) return 'green'
    if (n === 2) return 'default'
    return 'orange'
  }

  function deliveryLabel(row: Record<string, unknown>) {
    const delivery = (row.delivery || {}) as Record<string, unknown>
    if (!Object.keys(delivery).length) return '—'
    return Object.entries(delivery)
      .map(([k, v]) => `${k}:${String(v)}`)
      .join(' ')
  }

  function formatTime(raw: string | null | undefined) {
    if (!raw) return '—'
    return String(raw).slice(0, 16)
  }

  async function load() {
    loading.value = true
    try {
      const data = await fetchMallOrderList({ page: pager.page, limit: pager.limit, status: status.value })
      rows.value = data.list
      pager.total = data.total
      pager.page = data.page
      pager.limit = data.limit
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('components.panels.common.loadFailed'))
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

  function complete(raw: Record<string, unknown>) {
    const record = raw as unknown as MallOrder
    Modal.confirm({
      title: t('components.panels.mallOrder.confirmComplete', { id: record.id }),
      content: t('components.panels.mallOrder.confirmCompleteHint'),
      onOk: async () => {
        try {
          await completeMallOrder(record.id)
          message.success(t('components.panels.mallOrder.markedComplete'))
          await load()
        } catch (e) {
          message.error(e instanceof Error ? e.message : t('components.panels.common.operateFailed'))
        }
      },
    })
  }

  onMounted(load)
</script>

<style lang="less" scoped>
  .mac-mallorder__toolbar {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-bottom: 12px;
  }

  .mac-mallorder__muted {
    color: rgb(0 0 0 / 45%);
  }
</style>
