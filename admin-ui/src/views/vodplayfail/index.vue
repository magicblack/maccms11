<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <div class="mac-vodplayfail__toolbar">
      <div class="mac-flex-wrap mac-vodplayfail__filters">
        <a-input
          v-model:value="filters.vod_id"
          allow-clear
          :placeholder="$t('views.vodplayfail.videoId')"
          style="width: 100px"
          data-testid="vodplayfail-filter-vod-id"
          @press-enter="search"
        />
        <a-select
          v-model:value="filters.status"
          allow-clear
          :placeholder="$t('views.vodplayfail.k21b314')"
          style="width: 130px"
          :options="PLAYFAIL_STATUS_OPTIONS"
          data-testid="vodplayfail-filter-status"
          @change="search"
        />
        <a-select
          v-model:value="filters.order"
          style="width: 150px"
          :options="orderOptions"
          data-testid="vodplayfail-filter-order"
        />
        <a-input-number
          v-model:value="filters.fail_count_min"
          :min="1"
          :precision="0"
          :placeholder="$t('views.vodplayfail.failCountMin')"
          style="width: 130px"
          data-testid="vodplayfail-filter-fail-count-min"
          @press-enter="search"
        />
        <a-input
          v-model:value="filters.flag"
          allow-clear
          :placeholder="$t('views.vodplayfail.flag')"
          style="width: 130px"
          data-testid="vodplayfail-filter-flag"
          @press-enter="search"
        />
        <a-date-picker
          v-model:value="filters.last_fail_from"
          show-time
          value-format="YYYY-MM-DD HH:mm:ss"
          format="YYYY-MM-DD HH:mm"
          :placeholder="$t('views.vodplayfail.lastFailFrom')"
          style="width: 180px"
          data-testid="vodplayfail-filter-fail-from"
        />
        <a-date-picker
          v-model:value="filters.last_fail_to"
          show-time
          value-format="YYYY-MM-DD HH:mm:ss"
          format="YYYY-MM-DD HH:mm"
          :placeholder="$t('views.vodplayfail.lastFailTo')"
          style="width: 180px"
          data-testid="vodplayfail-filter-fail-to"
        />
        <a-input
          v-model:value="filters.wd"
          allow-clear
          :placeholder="$t('views.vodplayfail.searchVideoName')"
          style="width: 200px"
          data-testid="vodplayfail-search-input"
          @press-enter="search"
        />
        <a-button type="primary" data-testid="vodplayfail-search-btn" @click="search">{{ $t('views.common.search') }}</a-button>
      </div>

      <BatchTaskProgress :task="batchTask" />

      <div v-if="hasVodUpdate" class="mac-vodplayfail__section">
        <div class="mac-vodplayfail__section-title">{{ $t('views.vodplayfail.sourceDisposeTitle') }}</div>
        <div class="mac-flex-wrap">
          <a-button type="primary" :disabled="batchRunning" data-testid="vodplayfail-batch-remove" @click="openBatchConfirm('remove_play_flag')">
            {{ $t('views.vodplayfail.batchRemoveByFilter') }}
          </a-button>
          <a-button :disabled="batchRunning" data-testid="vodplayfail-batch-disable" @click="openBatchConfirm('disable')">
            {{ $t('views.vodplayfail.batchDisableByFilter') }}
          </a-button>
          <a-button danger :disabled="batchRunning" data-testid="vodplayfail-batch-recycle" @click="openBatchConfirm('recycle')">
            {{ $t('views.vodplayfail.batchRecycleByFilter') }}
          </a-button>
        </div>
      </div>

      <div v-if="hasVodUpdate" class="mac-vodplayfail__section mac-vodplayfail__section--minor">
        <div class="mac-vodplayfail__section-title mac-vodplayfail__section-title--minor">{{ $t('views.vodplayfail.selectedDisposeTitle') }}</div>
        <div class="mac-flex-wrap">
          <a-button size="small" :disabled="!selectedKeys.length || selectedRunning" data-testid="vodplayfail-selected-remove" @click="openSelectedConfirm('remove_play_flag')">
            {{ $t('views.vodplayfail.selectedRemove') }}
          </a-button>
          <a-button size="small" :disabled="!selectedKeys.length || selectedRunning" data-testid="vodplayfail-selected-disable" @click="openSelectedConfirm('disable')">
            {{ $t('views.vodplayfail.selectedDisable') }}
          </a-button>
          <a-button size="small" danger :disabled="!selectedKeys.length || selectedRunning" data-testid="vodplayfail-selected-recycle" @click="openSelectedConfirm('recycle')">
            {{ $t('views.vodplayfail.selectedRecycle') }}
          </a-button>
        </div>
      </div>

      <div class="mac-vodplayfail__section">
        <div class="mac-vodplayfail__section-title">{{ $t('views.vodplayfail.recordsCleanupTitle') }}</div>
        <div class="mac-flex-wrap">
          <div data-testid="vodplayfail-cleanup-date">
            <a-date-picker
              v-model:value="cleanupDate"
              value-format="YYYY-MM-DD"
              :placeholder="$t('views.vodplayfail.k81563d')"
              style="width: 240px"
            />
          </div>
          <a-button data-testid="vodplayfail-cleanup-btn" :disabled="!cleanupDate" @click="cleanupHandled">
            {{ $t('views.vodplayfail.kedd665') }}
          </a-button>
          <a-button danger :disabled="!selectedKeys.length" data-testid="vodplayfail-batch-del-btn" @click="batchRemove">
            {{ $t('views.vodplayfail.deleteSelected') }}
          </a-button>
          <a-button danger data-testid="vodplayfail-clear-btn" @click="clearAll">{{ $t('views.vodplayfail.clearAll') }}</a-button>
        </div>
      </div>
    </div>

    <a-table
      data-testid="vodplayfail-table"
      :columns="columns"
      :data-source="rows"
      :pagination="pagination"
      :row-selection="rowSelection"
      row-key="fail_id"
      size="small"
      :scroll="{ x: 1100 }"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'vod_name'">
          <a v-if="record.vod_link" :href="record.vod_link" target="_blank" rel="noopener" data-testid="vodplayfail-vod-link">{{ record.vod_name }}</a>
          <span v-else>{{ record.vod_name }}</span>
        </template>
        <template v-else-if="column.key === 'line'">
          {{ record.flag || '—' }} (#{{ record.vod_sid }})
        </template>
        <template v-else-if="column.key === 'fail_count'">
          <a-tag color="red">{{ record.fail_count }}</a-tag>
        </template>
        <template v-else-if="column.key === 'last_fail_at'">
          {{ formatTime(record.last_fail_at) }}
        </template>
        <template v-else-if="column.key === 'status'">
          <a-tag :color="PLAYFAIL_STATUS_COLOR[record.status]">
            {{ record.status === 1 ? $t('views.vodplayfail.handled') : $t('views.vodplayfail.unhandled') }}
          </a-tag>
        </template>
        <template v-else-if="column.key === 'action'">
          <a-space size="small">
            <a data-testid="vodplayfail-status-link" @click="toggleStatus(asRow(record))">
              {{ record.status === 1 ? $t('views.vodplayfail.markUnhandled') : $t('views.vodplayfail.markHandled') }}
            </a>
            <a class="mac-vodplayfail__danger" data-testid="vodplayfail-del-link" @click="removeIds([asRow(record).fail_id])">{{ $t('views.common.delete') }}</a>
          </a-space>
        </template>
      </template>
    </a-table>

    <a-modal
      v-model:open="previewModal.open"
      :title="$t('views.vodplayfail.batchPreviewTitle')"
      :confirm-loading="previewModal.loading || batchRunning"
      :ok-text="$t('views.vodplayfail.batchConfirmSubmit')"
      :ok-button-props="{ disabled: !canConfirmBatch, danger: previewModal.action === 'recycle' }"
      data-testid="vodplayfail-batch-modal"
      @ok="confirmBatch"
    >
      <a-spin :spinning="previewModal.loading">
        <template v-if="previewModal.data">
          <a-descriptions :column="1" size="small" bordered>
            <a-descriptions-item :label="$t('views.vodplayfail.previewMatched')">
              {{ previewModal.data.matched }}
            </a-descriptions-item>
            <a-descriptions-item :label="$t('views.vodplayfail.previewDistinctVods')">
              {{ previewModal.data.distinct_vods }}
            </a-descriptions-item>
            <a-descriptions-item :label="$t('views.vodplayfail.previewHardCapLabel')">
              {{ previewModal.data.hard_cap }}
            </a-descriptions-item>
          </a-descriptions>

          <div v-if="previewModal.data.flags.length" class="mac-vodplayfail__flags">
            <div class="mac-vodplayfail__flags-title">{{ $t('views.vodplayfail.previewFlagGroups') }}</div>
            <a-tag v-for="g in previewModal.data.flags" :key="g.flag">{{ g.flag }} → {{ g.vods }}</a-tag>
          </div>

          <a-alert
            v-if="previewModal.action === 'remove_play_flag' && previewModal.data.skipped_empty_flag > 0"
            type="warning"
            show-icon
            :message="`${$t('views.vodplayfail.previewEmptyFlag')}：${previewModal.data.skipped_empty_flag}`"
            style="margin-top: 8px"
          />
          <a-alert
            v-if="previewModal.data.over_hard_cap"
            type="error"
            show-icon
            :message="$t('views.vodplayfail.previewOverHardCap')"
            style="margin-top: 8px"
          />
          <a-alert
            v-if="previewModal.data.matched === 0"
            type="warning"
            show-icon
            :message="$t('views.vodplayfail.previewNoMatch')"
            style="margin-top: 8px"
          />
          <a-alert
            v-if="previewModal.action === 'recycle'"
            type="warning"
            show-icon
            :message="$t('views.vodplayfail.previewRecycleWarning')"
            style="margin-top: 8px"
          />
          <p class="mac-vodplayfail__finish" style="margin-top: 8px">
            {{ previewModal.action === 'recycle' ? $t('views.vodplayfail.previewFinishDelete') : $t('views.vodplayfail.previewFinishMark') }}
          </p>
          <a-checkbox v-model:checked="previewModal.acknowledged" data-testid="vodplayfail-batch-ack">
            {{ $t('views.vodplayfail.previewAcknowledge') }}
          </a-checkbox>
        </template>
      </a-spin>
    </a-modal>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import { useRoute, useRouter } from 'vue-router'
  import { Modal, message } from 'ant-design-vue'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import dayjs from 'dayjs'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import BatchTaskProgress from '@/components/contentBatch/BatchTaskProgress.vue'
  import { hasPermission } from '@/permission'
  import {
    PLAYFAIL_STATUS_COLOR,
    PLAYFAIL_STATUS_OPTIONS,
    cleanupPlayFails,
    clearPlayFails,
    deletePlayFails,
    fetchVodPlayFailList,
    updatePlayFailStatus,
    previewPlayFailBatch,
    submitPlayFailBatch,
    waitPlayFailBatchTask,
    fetchPlayFailBatchTask,
    applySelectedPlayFailBatch,
    type VodPlayFailRow,
    type PlayFailBatchAction,
    type PlayFailBatchFilter,
    type PlayFailBatchPreview,
    type PlayFailBatchTask,
  } from '@/api/vodplayfail'
  import { useI18n } from '@/hooks/useI18n'
  import { useUnreadStore } from '@/store/modules/unread'

  const { t } = useI18n()

  defineOptions({ name: 'VodPlayFailIndexPage' })

  const route = useRoute()
  const router = useRouter()

  const pageTitle = computed(() => t('views.vodplayfail.k96d56b'))
  const loading = ref(false)
  const unreadStore = useUnreadStore()
  const rows = ref<VodPlayFailRow[]>([])
  const cleanupDate = ref('')
  const hasVodUpdate = hasPermission('vod.update')

  const filters = reactive({
    vod_id: '',
    status: undefined as number | undefined,
    wd: '',
    order: 'count' as 'count' | 'time',
    fail_count_min: undefined as number | undefined,
    flag: '',
    last_fail_from: '',
    last_fail_to: '',
  })

  const orderOptions = computed(() => [
    { label: t('views.vodplayfail.failedTimes'), value: 'count' },
    { label: t('views.vodplayfail.keca201'), value: 'time' },
  ])

  const selectedKeys = ref<number[]>([])
  const rowSelection = computed(() => ({
    selectedRowKeys: selectedKeys.value,
    onChange: (keys: (string | number)[]) => {
      selectedKeys.value = keys.map((k) => Number(k))
    },
  }))

  const pager = reactive({ page: 1, limit: 20, total: 0 })

  const columns = computed(() => [
    { title: 'ID', dataIndex: 'fail_id', key: 'fail_id', width: 72 },
    { title: t('views.vodplayfail.videoId'), dataIndex: 'vod_id', key: 'vod_id', width: 88 },
    { title: t('views.vodplayfail.videoName'), key: 'vod_name', width: 180 },
    { title: t('views.vodplayfail.k8bace2'), key: 'line', width: 140 },
    { title: t('views.vodplayfail.kb77323'), dataIndex: 'vod_nid', key: 'vod_nid', width: 72 },
    { title: t('views.vodplayfail.failedTimes2'), key: 'fail_count', width: 96 },
    { title: t('views.vodplayfail.switchTimes'), dataIndex: 'switch_count', key: 'switch_count', width: 96 },
    { title: 'IP', dataIndex: 'last_fail_ip', key: 'last_fail_ip', width: 120 },
    { title: t('views.vodplayfail.kbec049'), key: 'last_fail_at', width: 160 },
    { title: t('views.vodplayfail.k21b314'), key: 'status', width: 100 },
    { title: t('views.common.action'), key: 'action', width: 160, fixed: 'right' as const },
  ])

  const pagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.limit,
    total: pager.total,
    showSizeChanger: true,
    showTotal: (n) => t('views.vodplayfail.totalCount', { n }),
  }))

  /** 表格插槽给出的 record 是宽松类型，这里收敛成行类型 */
  const asRow = (record: unknown) => record as VodPlayFailRow

  // ---- ：按筛选批量处置 ----
  const batchTask = ref<PlayFailBatchTask | null>(null)
  const batchRunning = ref(false)
  const selectedRunning = ref(false)
  const previewModal = reactive({
    open: false,
    loading: false,
    action: 'remove_play_flag' as PlayFailBatchAction,
    data: null as PlayFailBatchPreview | null,
    acknowledged: false,
  })

  const canConfirmBatch = computed(() => {
    const d = previewModal.data
    return !!d && d.matched > 0 && !d.over_hard_cap && previewModal.acknowledged
  })

  function currentFilter(): PlayFailBatchFilter {
    return {
      vod_id: filters.vod_id.trim() ? Number(filters.vod_id) : undefined,
      status: filters.status,
      wd: filters.wd.trim() || undefined,
      fail_count_min: filters.fail_count_min || undefined,
      flag: filters.flag.trim() || undefined,
      last_fail_from: filters.last_fail_from || undefined,
      last_fail_to: filters.last_fail_to || undefined,
    }
  }

  async function openBatchConfirm(action: PlayFailBatchAction) {
    previewModal.action = action
    previewModal.data = null
    previewModal.acknowledged = false
    previewModal.open = true
    previewModal.loading = true
    try {
      previewModal.data = await previewPlayFailBatch(currentFilter(), action)
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
      previewModal.open = false
    } finally {
      previewModal.loading = false
    }
  }

  async function confirmBatch() {
    if (!canConfirmBatch.value) return
    batchRunning.value = true
    try {
      const options = previewModal.action === 'recycle' ? { delete_records: true } : { mark_processed: true }
      const task = await submitPlayFailBatch(currentFilter(), previewModal.action, options)
      batchTask.value = task
      persistBatchTask(task.task_id)
      previewModal.open = false
      const done = await waitPlayFailBatchTask(task, (next) => (batchTask.value = next))
      showTaskResult(done)
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
    } finally {
      batchRunning.value = false
      previewModal.acknowledged = false
    }
  }

  function showTaskResult(task: PlayFailBatchTask) {
    if (task.status === 'partial') {
      message.warning(t('views.vodplayfail.batchTaskPartial', { skipped: task.skipped }))
    } else {
      message.success(t('views.vodplayfail.batchTaskDone'))
    }
  }

  /** 把任务 id 落到 URL query，刷新后能复看进度 */
  function persistBatchTask(taskId: number) {
    void router.replace({ query: { ...route.query, batch_task: String(taskId) } })
  }

  /** 刷新后从 URL query 找回进行中/已结束任务，仍在跑则续接轮询 */
  async function restoreBatchTask() {
    const raw = route.query.batch_task
    const id = Number(typeof raw === 'string' ? raw : '')
    if (!Number.isInteger(id) || id <= 0) return
    try {
      const task = await fetchPlayFailBatchTask(id)
      batchTask.value = task
      if (task.status === 'queued' || task.status === 'running') {
        const done = await waitPlayFailBatchTask(task, (next) => (batchTask.value = next))
        showTaskResult(done)
        await load()
      }
    } catch {
      // 任务已不存在或查询失败：静默忽略，不阻塞列表
    }
  }

  /** 当页勾选补刀（次要路径）：Modal.confirm → 同步执行 → 提示结果并刷新 */
  function openSelectedConfirm(action: PlayFailBatchAction) {
    const ids = [...selectedKeys.value]
    if (!ids.length) return
    const title =
      action === 'remove_play_flag'
        ? t('views.vodplayfail.selectedRemoveConfirm', { n: ids.length })
        : action === 'disable'
          ? t('views.vodplayfail.selectedDisableConfirm')
          : t('views.vodplayfail.selectedRecycleConfirm')
    Modal.confirm({
      title,
      okType: action === 'recycle' ? 'danger' : 'primary',
      onOk: async () => {
        selectedRunning.value = true
        try {
          const options = action === 'recycle' ? { delete_records: true } : { mark_processed: true }
          const res = await applySelectedPlayFailBatch(ids, action, options)
          const msg = t('views.vodplayfail.selectedResult', { updated: res.updated, skipped: res.skipped })
          if (res.skipped > 0) message.warning(msg)
          else message.success(msg)
          await load()
        } catch (e) {
          message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
        } finally {
          selectedRunning.value = false
        }
      },
    })
  }

  function formatTime(value?: string | null) {
    if (!value) return '—'
    const d = dayjs(value)
    return d.isValid() ? d.format('YYYY-MM-DD HH:mm') : value
  }

  async function load() {
    loading.value = true
    try {
      const data = await fetchVodPlayFailList({
        page: pager.page,
        per_page: pager.limit,
        vod_id: filters.vod_id.trim() || undefined,
        status: filters.status,
        wd: filters.wd,
        order: filters.order,
        fail_count_min: filters.fail_count_min || undefined,
        flag: filters.flag.trim() || undefined,
        last_fail_from: filters.last_fail_from || undefined,
        last_fail_to: filters.last_fail_to || undefined,
      })
      rows.value = data.items
      selectedKeys.value = []
      pager.total = data.total
      // ：打开播放失败列表即视为已读
      void unreadStore.markRead('playfail')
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

  async function toggleStatus(record: VodPlayFailRow) {
    const next = record.status === 1 ? 0 : 1
    try {
      await updatePlayFailStatus(record.fail_id, next)
      message.success(next === 1 ? t('views.vodplayfail.k665ffe') : t('views.vodplayfail.kc123bf'))
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
    }
  }

  function cleanupHandled() {
    if (!cleanupDate.value) return
    const day = cleanupDate.value
    Modal.confirm({
      title: t('views.vodplayfail.confirmCleanupBefore', { day }),
      okType: 'danger',
      onOk: async () => {
        const res = await cleanupPlayFails(`${day} 00:00:00`)
        if (res.failed) message.warning(t('views.vodplayfail.cleanupPartialResult', { deleted: res.deleted, failed: res.failed }))
        else message.success(t('views.vodplayfail.cleanupResult', { deleted: res.deleted }))
        await load()
      },
    })
  }

  /** 清空全表（v10「清空」：不论处理状态、不设上限） */
  function clearAll() {
    Modal.confirm({
      title: t('views.vodplayfail.confirmClearAll'),
      okType: 'danger',
      onOk: async () => {
        try {
          const deleted = await clearPlayFails()
          message.success(t('views.vodplayfail.cleanupResult', { deleted }))
          await load()
        } catch (e) {
          message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
        }
      },
    })
  }

  /** 按 ids 删除（不论处理状态） */
  function removeIds(ids: number[]) {
    if (!ids.length) return
    Modal.confirm({
      title: t('views.vodplayfail.confirmDeleteSelected', { n: ids.length }),
      okType: 'danger',
      onOk: async () => {
        try {
          const deleted = await deletePlayFails(ids)
          message.success(t('views.vodplayfail.cleanupResult', { deleted }))
          await load()
        } catch (e) {
          message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
        }
      },
    })
  }

  function batchRemove() {
    removeIds([...selectedKeys.value])
  }

  onMounted(() => {
    void restoreBatchTask()
    void load()
  })
</script>

<style lang="less" scoped>
  .mac-vodplayfail__danger {
    color: #ff4d4f;
  }

  .mac-vodplayfail__toolbar {
    display: flex;
    flex-direction: column;
    gap: 12px;
    margin-bottom: 12px;
  }

  .mac-vodplayfail__section {
    display: flex;
    flex-direction: column;
    gap: 8px;
  }

  .mac-vodplayfail__section-title {
    font-weight: 600;
    color: rgba(0, 0, 0, 0.72);
  }

  .mac-vodplayfail__section--minor {
    gap: 6px;
  }

  .mac-vodplayfail__section-title--minor {
    font-weight: 400;
    font-size: 12px;
    color: rgba(0, 0, 0, 0.45);
  }

  .mac-vodplayfail__flags {
    margin-top: 8px;
  }

  .mac-vodplayfail__flags-title {
    margin-bottom: 4px;
    color: rgba(0, 0, 0, 0.55);
    font-size: 12px;
  }

  .mac-vodplayfail__finish {
    color: rgba(0, 0, 0, 0.55);
    font-size: 12px;
  }
</style>
