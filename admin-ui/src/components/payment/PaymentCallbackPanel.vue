<!--
  面板组件：支付回调流水（**纯只读**台账），由订单管理页的按钮 + 抽屉打开。
  不单独占菜单项（`src/data/README-menu.md` 的「按钮 + 抽屉」档）。
  站内重放（`POST /admin/payment-callbacks/{id}/replay`）**有意不做前端入口**：
  该端点服务的是「网关密钥配错后补账」这种偶发运维场景，日常用不到，而本页
  其余部分全只读、前端又没有权限点机制（只读管理员会看见按钮、点下去才 403）
  ——运维需要时直接调该端点。
-->
<template>
  <div class="mac-panel">
    <div class="mac-cb__toolbar">
      <div class="mac-flex-wrap">
        <a-input
          v-model:value="filters.driver"
          allow-clear
          :placeholder="$t('components.panels.paymentCallback.driver')"
          style="width: 140px"
          data-testid="payment-callback-filter-driver"
          @press-enter="search"
        />
        <a-input
          v-model:value="filters.orderCode"
          allow-clear
          :placeholder="$t('components.panels.paymentCallback.orderCode')"
          style="width: 200px"
          data-testid="payment-callback-filter-order"
          @press-enter="search"
        />
        <a-select
          v-model:value="filters.source"
          allow-clear
          :placeholder="$t('components.panels.paymentCallback.source')"
          style="width: 150px"
          :options="sourceOptions"
          data-testid="payment-callback-filter-source"
        />
        <!-- testid 挂在 span 上：a-range-picker 不透传 data-testid（实测 DOM 里为 0） -->
        <span data-testid="payment-callback-filter-range">
          <a-range-picker v-model:value="filters.range" value-format="YYYY-MM-DD" style="width: 240px" />
        </span>
        <a-button type="primary" data-testid="payment-callback-search-btn" @click="search">
          {{ $t('components.panels.common.search') }}
        </a-button>
      </div>
      <div class="mac-cb__hint">{{ $t('components.panels.paymentCallback.hint') }}</div>
    </div>

    <a-table
      data-testid="payment-callback-table"
      :columns="columns"
      :data-source="rows"
      :loading="loading"
      :pagination="pagination"
      row-key="id"
      size="small"
      :scroll="{ x: 1120 }"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'source'">
          <a-tag :color="record.source === 'replay' ? 'purple' : 'blue'">{{ sourceLabel(record.source) }}</a-tag>
        </template>
        <template v-else-if="column.key === 'verify_result'">
          <a-tag :color="verifyColor(record.verify_result)">{{ verifyLabel(record.verify_result) }}</a-tag>
        </template>
        <template v-else-if="column.key === 'process_result'">{{ resultLabel(record.process_result) }}</template>
        <template v-else-if="column.key === 'idempotent_hit'">
          {{ record.idempotent_hit ? $t('components.panels.common.yes') : $t('components.panels.common.no') }}
        </template>
        <template v-else-if="column.key === 'created_at'">{{ formatTime(record.created_at) }}</template>
        <template v-else-if="column.key === 'action'">
          <a data-testid="payment-callback-detail-link" @click="openDetail(asRow(record))">
            {{ $t('components.panels.paymentCallback.detail') }}
          </a>
        </template>
      </template>
    </a-table>

    <!-- 流水详情：原始报文不脱敏，等宽只读块展示 -->
    <a-modal
      v-model:open="detailOpen"
      :title="$t('components.panels.paymentCallback.detailTitle', { id: detail?.id ?? '' })"
      :width="720"
      :footer="null"
    >
      <a-spin :spinning="detailLoading">
        <a-descriptions v-if="detail" bordered size="small" :column="2" data-testid="payment-callback-detail-modal">
          <a-descriptions-item label="ID">{{ detail.id }}</a-descriptions-item>
          <a-descriptions-item :label="$t('components.panels.paymentCallback.source')">
            <a-tag :color="detail.source === 'replay' ? 'purple' : 'blue'">{{ sourceLabel(detail.source) }}</a-tag>
          </a-descriptions-item>
          <a-descriptions-item :label="$t('components.panels.paymentCallback.driver')">{{ detail.driver || '—' }}</a-descriptions-item>
          <a-descriptions-item :label="$t('components.panels.paymentCallback.orderCode')">{{ detail.order_code || '—' }}</a-descriptions-item>
          <a-descriptions-item :label="$t('components.panels.paymentCallback.verify')">
            <a-tag :color="verifyColor(detail.verify_result)">{{ verifyLabel(detail.verify_result) }}</a-tag>
          </a-descriptions-item>
          <a-descriptions-item :label="$t('components.panels.paymentCallback.result')">{{ resultLabel(detail.process_result) }}</a-descriptions-item>
          <a-descriptions-item :label="$t('components.panels.paymentCallback.duplicateCallback')">
            {{ detail.idempotent_hit ? $t('components.panels.common.yes') : $t('components.panels.common.no') }}
          </a-descriptions-item>
          <a-descriptions-item :label="$t('components.panels.paymentCallback.clientIp')">{{ detail.client_ip || '—' }}</a-descriptions-item>
          <a-descriptions-item :label="$t('components.panels.common.time')" :span="2">{{ formatTime(detail.created_at) }}</a-descriptions-item>
          <a-descriptions-item :label="$t('components.panels.paymentCallback.rawBody')" :span="2">
            <pre class="mac-cb__raw">{{ detail.raw_body || $t('components.panels.common.emptyValue') }}</pre>
          </a-descriptions-item>
        </a-descriptions>
      </a-spin>
    </a-modal>

  </div>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import { message } from 'ant-design-vue'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import {
    PAYMENT_CALLBACK_SOURCES,
    fetchPaymentCallback,
    fetchPaymentCallbackList,
    type PaymentCallbackLog,
  } from '@/api/payment'
  import { useI18n } from '@/hooks/useI18n'

  defineOptions({ name: 'PaymentCallbackPanel' })

  const { t } = useI18n()

  const SOURCE_LABEL_KEYS: Record<string, string> = {
    gateway: 'components.panels.paymentCallback.sourceGateway',
    replay: 'components.panels.paymentCallback.sourceReplay',
  }
  const VERIFY_LABEL_KEYS: Record<string, string> = {
    passed: 'components.panels.paymentCallback.verifyPassed',
    failed: 'components.panels.paymentCallback.verifyFailed',
    not_attempted: 'components.panels.paymentCallback.verifyNotAttempted',
  }
  /* 流水 `process_result` 的取值表（`accepted` + 5 个拒绝原因）。
     注意别把重放结果体的 `error` 混进来：那是原始 `ErrorCode` 口径，
     「订单查无」在那里叫 `not_found`——本页不再触发重放，故不映射它。 */
  const RESULT_LABEL_KEYS: Record<string, string> = {
    accepted: 'components.panels.paymentCallback.resultAccepted',
    pay_sign_invalid: 'components.panels.paymentCallback.resultPaySignInvalid',
    pay_trade_not_success: 'components.panels.paymentCallback.resultPayTradeNotSuccess',
    pay_amount_mismatch: 'components.panels.paymentCallback.resultPayAmountMismatch',
    pay_driver_not_supported: 'components.panels.paymentCallback.resultPayDriverNotSupported',
    order_not_found: 'components.panels.paymentCallback.resultOrderNotFound',
  }

  const translate = (keys: Record<string, string>, value: unknown) => {
    const raw = String(value ?? '')
    const key = keys[raw]
    return key ? t(key) : raw || '—'
  }

  const sourceLabel = (v: unknown) => translate(SOURCE_LABEL_KEYS, v)
  const verifyLabel = (v: unknown) => translate(VERIFY_LABEL_KEYS, v)
  const resultLabel = (v: unknown) => translate(RESULT_LABEL_KEYS, v)

  function verifyColor(value: unknown) {
    if (value === 'passed') return 'green'
    if (value === 'failed') return 'red'
    return 'default'
  }

  const loading = ref(false)
  const rows = ref<PaymentCallbackLog[]>([])
  const filters = reactive({
    driver: '',
    orderCode: '',
    source: undefined as string | undefined,
    range: undefined as [string, string] | undefined,
  })
  const pager = reactive({ page: 1, limit: 20, total: 0 })

  const detailOpen = ref(false)
  const detailLoading = ref(false)
  const detail = ref<PaymentCallbackLog | null>(null)

  const sourceOptions = computed(() =>
    PAYMENT_CALLBACK_SOURCES.map((value) => ({ label: sourceLabel(value), value })),
  )

  const columns = computed(() => [
    { title: 'ID', dataIndex: 'id', key: 'id', width: 72 },
    { title: t('components.panels.paymentCallback.source'), key: 'source', width: 100 },
    { title: t('components.panels.paymentCallback.driver'), dataIndex: 'driver', key: 'driver', width: 100 },
    { title: t('components.panels.paymentCallback.orderCode'), dataIndex: 'order_code', key: 'order_code', width: 180 },
    { title: t('components.panels.paymentCallback.verify'), key: 'verify_result', width: 110 },
    { title: t('components.panels.paymentCallback.result'), key: 'process_result', width: 160 },
    { title: t('components.panels.paymentCallback.duplicateCallback'), key: 'idempotent_hit', width: 90 },
    { title: t('components.panels.paymentCallback.clientIp'), dataIndex: 'client_ip', key: 'client_ip', width: 130 },
    { title: t('components.panels.common.time'), key: 'created_at', width: 150 },
    { title: t('components.panels.common.action'), key: 'action', width: 80, fixed: 'right' as const },
  ])

  const pagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.limit,
    total: pager.total,
    showSizeChanger: true,
    showTotal: (n) => t('components.panels.common.totalCount', { n }),
  }))

  const asRow = (record: unknown) => record as PaymentCallbackLog

  function formatTime(raw: string | null | undefined) {
    return raw ? String(raw).replace('T', ' ').slice(0, 19) : '—'
  }

  async function load() {
    loading.value = true
    try {
      const data = await fetchPaymentCallbackList({
        page: pager.page,
        limit: pager.limit,
        driver: filters.driver,
        orderCode: filters.orderCode,
        source: filters.source,
        startDate: filters.range?.[0],
        endDate: filters.range?.[1],
      })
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

  async function openDetail(record: PaymentCallbackLog) {
    detailOpen.value = true
    detailLoading.value = true
    detail.value = null
    try {
      detail.value = await fetchPaymentCallback(record.id)
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('components.panels.common.loadFailed'))
      detailOpen.value = false
    } finally {
      detailLoading.value = false
    }
  }

  onMounted(load)
</script>

<style lang="less" scoped>
  .mac-cb__toolbar {
    margin-bottom: 12px;
  }

  .mac-cb__hint {
    margin-top: 8px;
    color: rgb(0 0 0 / 45%);
    font-size: 12px;
    line-height: 1.5;
  }

  .mac-cb__raw {
    max-height: 220px;
    margin: 0;
    overflow: auto;
    font-family: Menlo, Consolas, monospace;
    font-size: 12px;
    line-height: 1.6;
    white-space: pre-wrap;
    word-break: break-all;
  }
</style>
