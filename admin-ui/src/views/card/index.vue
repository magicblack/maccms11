<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <div class="mac-card__toolbar">
      <div class="mac-flex-wrap mac-card__filters">
        <a-select v-model:value="filters.sale_status" allow-clear :placeholder="$t('views.card.k8fef58')" style="width: 120px" :options="saleOptions" data-testid="card-filter-sale-status" />
        <a-select v-model:value="filters.use_status" allow-clear :placeholder="$t('views.card.useStatus')" style="width: 120px" :options="useOptions" data-testid="card-filter-use-status" />
        <a-select v-model:value="filters.time" allow-clear :placeholder="$t('views.card.timeFilter')" style="width: 120px" :options="timeOptions" data-testid="card-filter-time" />
        <a-input v-model:value="filters.wd" allow-clear :placeholder="$t('views.card.k651605')" style="width: 200px" data-testid="card-search-input" @press-enter="search" />
        <a-button type="primary" data-testid="card-search-btn" @click="search">{{ $t('views.common.search') }}</a-button>
        <a-button data-testid="card-reset-btn" @click="reset">{{ $t('views.common.reset') }}</a-button>
      </div>
      <div class="mac-flex-wrap">
        <a-button type="primary" data-testid="card-add-btn" @click="drawerOpen = true"><template #icon><PlusOutlined /></template>{{ $t('views.card.batchGenerate') }}</a-button>
        <a-button :loading="exporting" data-testid="card-export-btn" @click="exportCsv">{{ $t('views.card.exportCsv') }}</a-button>
        <a-button danger :disabled="!selectedKeys.length" :loading="batchDeleting" data-testid="card-batch-del-btn" @click="batchRemove">{{ $t('views.card.batchDelete') }}</a-button>
        <a-button danger :loading="deleteAllLoading" data-testid="card-delete-all-btn" @click="openDeleteAllModal">{{ $t('views.card.deleteAll') }}</a-button>
      </div>
    </div>

    <a-table
      :columns="columns"
      :data-source="rows"
      :pagination="pagination"
      :row-selection="rowSelection"
      row-key="card_id"
      size="small"
      :scroll="{ x: 1000 }"
      data-testid="card-table"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'card_add_time'">{{ formatMacTime(record.card_add_time) }}</template>
        <template v-else-if="column.key === 'card_use_time'">{{ formatMacTime(record.card_use_time) }}</template>
        <template v-else-if="column.key === 'sale_status'">
          <a-tag :color="Number(record.sale_status) === 1 ? 'blue' : 'default'">{{ Number(record.sale_status) === 1 ? $t('views.card.kb45fa4') : $t('views.card.kaaee5e') }}</a-tag>
        </template>
        <template v-else-if="column.key === 'use_status'">
          <a-tag :color="Number(record.use_status) === 1 ? 'green' : 'default'">{{ Number(record.use_status) === 1 ? $t('views.card.alreadyUse') : $t('views.card.unUse') }}</a-tag>
        </template>
        <template v-else-if="column.key === 'user'">
          <MacUserCell v-if="record.user_id" :user-id="Number(record.user_id)" :name="record.user_name" />
          <template v-else>—</template>
        </template>
      </template>
    </a-table>

    <a-drawer v-model:open="drawerOpen" :title="$t('views.card.kd67447')" width="480" destroy-on-close @close="resetDrawer">
      <a-form layout="vertical" :model="editModel" data-testid="card-edit-form">
        <a-form-item :label="$t('views.card.quantity')" required>
          <a-input v-model:value="editModel.count" data-testid="card-num" />
          <div class="mac-card__hint">{{ $t('views.card.kcb6b81') }}</div>
        </a-form-item>
        <a-form-item :label="$t('views.card.k08b8d1')" required><a-input v-model:value="editModel.money" data-testid="card-money" /></a-form-item>
        <a-form-item :label="$t('views.card.points')" required><a-input v-model:value="editModel.points" data-testid="card-point" /></a-form-item>
        <a-form-item :label="$t('views.card.noCharset')">
          <a-radio-group v-model:value="editModel.no_charset" :options="noCharsetOptions" data-testid="card-no-charset" />
        </a-form-item>
        <a-form-item :label="$t('views.card.pwdCharset')" :extra="$t('views.card.pwdCharsetTip')">
          <a-radio-group v-model:value="editModel.pwd_charset" :options="pwdCharsetOptions" data-testid="card-pwd-charset" />
        </a-form-item>
        <a-form-item :label="$t('views.card.outputFormat')">
          <a-radio-group v-model:value="editModel.format" :options="formatOptions" data-testid="card-format" />
        </a-form-item>
      </a-form>
      <template #footer>
        <a-space>
          <a-button @click="drawerOpen = false">{{ $t('views.common.cancel') }}</a-button>
          <a-button type="primary" data-testid="card-save-btn" :loading="saving" @click="submitDrawer">{{ $t('views.card.generate') }}</a-button>
        </a-space>
      </template>
    </a-drawer>

    <a-modal
      v-model:open="plainOpen"
      :title="$t('views.card.k591ae2')"
      :width="640"
      :footer="null"
    >
      <a-alert
        type="warning"
        show-icon
        :message="$t('views.card.k236d95')"
        class="mac-card__plain-alert"
      />
      <a-table
        :columns="plainColumns"
        :data-source="generated"
        :pagination="{ pageSize: 10 }"
        row-key="no"
        size="small"
        :scroll="{ y: 360 }"
        data-testid="card-plain-table"
      />
      <a-space class="mac-card__plain-actions">
        <a-button type="primary" data-testid="card-plain-copy" @click="copyPlain">{{ $t('views.card.copyAll') }}</a-button>
        <a-button data-testid="card-plain-download" @click="downloadPlain">{{ $t('views.card.downloadTxt') }}</a-button>
        <a-button @click="plainOpen = false">{{ $t('views.card.kf76d08') }}</a-button>
      </a-space>
    </a-modal>

    <a-modal
      v-model:open="deleteAllOpen"
      :title="$t('views.card.deleteAllTitle')"
      :ok-button-props="{ disabled: deleteAllConfirm !== 'DELETE_ALL_CARDS', danger: true }"
      :confirm-loading="deleteAllLoading"
      @ok="submitDeleteAll"
    >
      <p>{{ $t('views.card.deleteAllHint') }}</p>
      <a-input
        v-model:value="deleteAllConfirm"
        :placeholder="$t('views.card.deleteAllConfirmPh')"
        data-testid="card-delete-all-confirm"
      />
    </a-modal>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import { Modal, message } from 'ant-design-vue'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import { PlusOutlined } from '@ant-design/icons-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import MacUserCell from '@/components/mac/MacUserCell.vue'
  import { AdminCardBatchCreateRequestFormat } from '@/api/generated/models/adminCardBatchCreateRequestFormat'
  import { AdminCardBatchCreateRequestNoCharset } from '@/api/generated/models/adminCardBatchCreateRequestNoCharset'
  import { AdminCardBatchCreateRequestPwdCharset } from '@/api/generated/models/adminCardBatchCreateRequestPwdCharset'
  import {
    CARD_EXPORT_FILENAME,
    batchGenerateCards,
    deleteAllCards,
    deleteCardsByIds,
    exportCardsCsv,
    fetchCardList,
    type CardGeneratedRow,
    type CardRow,
  } from '@/api/card'
  import { formatMacTime } from '@/utils/dateUtil'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'CardIndexPage' })

  const pageTitle = computed(() => t('views.card.kf78e0e'))
  const loading = ref(false)
  const saving = ref(false)
  const exporting = ref(false)
  const batchDeleting = ref(false)
  const deleteAllLoading = ref(false)
  const rows = ref<CardRow[]>([])
  const selectedKeys = ref<number[]>([])
  const drawerOpen = ref(false)
  const plainOpen = ref(false)
  const generated = ref<CardGeneratedRow[]>([])
  const filters = reactive({
    sale_status: undefined as string | undefined,
    use_status: undefined as string | undefined,
    time: undefined as string | undefined,
    wd: '',
  })
  const pager = reactive({ page: 1, limit: 20, total: 0 })
  const editModel = reactive({
    count: '10',
    money: '10',
    points: '100',
    no_charset: AdminCardBatchCreateRequestNoCharset.mixed,
    pwd_charset: AdminCardBatchCreateRequestPwdCharset.mixed,
    format: AdminCardBatchCreateRequestFormat.json,
  })

  const saleOptions = computed(() => [{ label: t('views.card.kaaee5e'), value: '0' }, { label: t('views.card.kb45fa4'), value: '1' }])
  const useOptions = computed(() => [{ label: t('views.card.unUse'), value: '0' }, { label: t('views.card.alreadyUse'), value: '1' }])
  const timeOptions = computed(() => [
    { label: t('views.card.timeLatest'), value: 'latest' },
    { label: t('views.card.timeToday'), value: 'today' },
    { label: t('views.card.timeWeek'), value: 'week' },
    { label: t('views.card.timeMonth'), value: 'month' },
  ])
  const noCharsetOptions = computed(() => [
    { label: t('views.card.noCharsetMixed'), value: AdminCardBatchCreateRequestNoCharset.mixed },
    { label: t('views.card.noCharsetLetter'), value: AdminCardBatchCreateRequestNoCharset.letter },
    { label: t('views.card.noCharsetNumber'), value: AdminCardBatchCreateRequestNoCharset.number },
  ])
  const pwdCharsetOptions = computed(() => [
    { label: t('views.card.noCharsetMixed'), value: AdminCardBatchCreateRequestPwdCharset.mixed },
    { label: t('views.card.noCharsetLetter'), value: AdminCardBatchCreateRequestPwdCharset.letter },
    { label: t('views.card.noCharsetNumber'), value: AdminCardBatchCreateRequestPwdCharset.number },
  ])
  const formatOptions = computed(() => [
    { label: t('views.card.formatJson'), value: AdminCardBatchCreateRequestFormat.json },
    { label: t('views.card.formatCsv'), value: AdminCardBatchCreateRequestFormat.csv },
  ])
  const columns = computed(() => [
    { title: 'ID', dataIndex: 'card_id', key: 'card_id', width: 72 },
    { title: t('views.card.k8f8ed0'), dataIndex: 'card_no', key: 'card_no', width: 160 },
    { title: t('views.card.k7a4a56'), dataIndex: 'card_money', key: 'card_money', width: 80 },
    { title: t('views.card.points'), dataIndex: 'card_points', key: 'card_points', width: 80 },
    { title: t('views.card.k8fef58'), key: 'sale_status', width: 96 },
    { title: t('views.card.useStatus'), key: 'use_status', width: 96 },
    { title: t('views.card.kab1904'), key: 'user', width: 170 },
    { title: t('views.card.addTime'), key: 'card_add_time', width: 160 },
    { title: t('views.card.useTime'), key: 'card_use_time', width: 160 },
  ])
  const plainColumns = computed(() => [
    { title: t('views.card.k8f8ed0'), dataIndex: 'no', key: 'no', width: 180 },
    { title: t('views.card.k67112e'), dataIndex: 'password', key: 'password', width: 160 },
    { title: t('views.card.k7a4a56'), dataIndex: 'money', key: 'money', width: 80 },
    { title: t('views.card.points'), dataIndex: 'points', key: 'points', width: 80 },
  ])
  const pagination = computed<TablePaginationConfig>(() => ({ current: pager.page, pageSize: pager.limit, total: pager.total, showSizeChanger: true, showTotal: (n) => t('views.card.total', { n }) }))
  const rowSelection = computed(() => ({
    selectedRowKeys: selectedKeys.value,
    onChange: (keys: (string | number)[]) => {
      selectedKeys.value = keys.map((k) => Number(k))
    },
  }))

  function downloadBlob(blob: Blob, filename: string) {
    const a = document.createElement('a')
    a.href = URL.createObjectURL(blob)
    a.download = filename
    a.click()
    URL.revokeObjectURL(a.href)
  }

  async function load() {
    loading.value = true
    try {
      const data = await fetchCardList({ page: pager.page, limit: pager.limit, ...filters })
      rows.value = data.list || []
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

  function search() { pager.page = 1; load() }
  function reset() {
    filters.sale_status = undefined
    filters.use_status = undefined
    filters.time = undefined
    filters.wd = ''
    search()
  }
  function onTableChange(p: TablePaginationConfig) { pager.page = p.current || 1; pager.limit = p.pageSize || 20; load() }
  function resetDrawer() {
    Object.assign(editModel, {
      count: '10',
      money: '10',
      points: '100',
      no_charset: AdminCardBatchCreateRequestNoCharset.mixed,
      pwd_charset: AdminCardBatchCreateRequestPwdCharset.mixed,
      format: AdminCardBatchCreateRequestFormat.json,
    })
  }

  async function exportCsv() {
    exporting.value = true
    try {
      const blob = await exportCardsCsv({ ...filters })
      downloadBlob(blob, CARD_EXPORT_FILENAME)
      message.success(t('views.card.exportDone'))
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      exporting.value = false
    }
  }

  function batchRemove() {
    const ids = [...selectedKeys.value]
    if (!ids.length) {
      message.warning(t('views.card.selectFirst'))
      return
    }
    Modal.confirm({
      title: t('views.card.confirmBatchDelete', { n: ids.length }),
      okType: 'danger',
      onOk: async () => {
        batchDeleting.value = true
        try {
          await deleteCardsByIds(ids)
          message.success(t('views.common.deleteSuccess'))
          await load()
        } catch (e) {
          message.error(e instanceof Error ? e.message : t('views.common.deleteFailed'))
        } finally {
          batchDeleting.value = false
        }
      },
    })
  }

  const deleteAllOpen = ref(false)
  const deleteAllConfirm = ref('')

  function openDeleteAllModal() {
    deleteAllConfirm.value = ''
    deleteAllOpen.value = true
  }

  async function submitDeleteAll() {
    if (deleteAllConfirm.value !== 'DELETE_ALL_CARDS') return
    deleteAllLoading.value = true
    try {
      const res = await deleteAllCards()
      message.success(t('views.card.deleteAllDone', { n: res.deleted }))
      deleteAllOpen.value = false
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.deleteFailed'))
    } finally {
      deleteAllLoading.value = false
    }
  }

  function plainText() {
    return generated.value
      .map((item) =>
        t('views.card.plainLine', {
          no: item.no,
          pwd: item.password,
          money: item.money,
          points: item.points,
        }),
      )
      .join('\n')
  }

  async function copyPlain() {
    try {
      await navigator.clipboard.writeText(plainText())
      message.success(t('views.card.k4fb42e'))
    } catch {
      message.error(t('views.card.k9b2d71'))
    }
  }

  function downloadPlain() {
    downloadBlob(new Blob([plainText()], { type: 'text/plain;charset=utf-8' }), `cards_${Date.now()}.txt`)
  }

  async function submitDrawer() {
    if (!Number(editModel.count) || Number(editModel.count) < 1) {
      message.warning(t('views.card.pleaseFillGenerateQuantity'))
      return
    }
    saving.value = true
    try {
      const res = await batchGenerateCards({ ...editModel })
      const n = res.items.length || (res.csvBlob ? Number(editModel.count) : 0)
      message.success(t('views.card.generatedCount', { n }))
      drawerOpen.value = false
      if (res.csvBlob) {
        downloadBlob(res.csvBlob, `cards_gen_${Date.now()}.csv`)
      } else {
        generated.value = res.items
        plainOpen.value = true
      }
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.card.generateFailed'))
    } finally {
      saving.value = false
    }
  }

  onMounted(load)
</script>

<style lang="less" scoped>
  .mac-card__toolbar { display: flex; flex-wrap: wrap; gap: 12px; justify-content: space-between; margin-bottom: 12px; }
  .mac-card__hint { color: rgba(0, 0, 0, 0.45); font-size: 12px; }
  .mac-card__plain-alert { margin-bottom: 12px; }
  .mac-card__plain-actions { margin-top: 12px; }
</style>
