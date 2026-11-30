<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <div class="mac-task-log__toolbar">
      <div class="mac-flex-wrap mac-task-log__filters">
        <a-select
          v-model:value="filters.status"
          allow-clear
          :placeholder="$t('views.common.status')"
          style="width: 120px"
          :options="statusOptions"
          data-testid="task-log-filter-status"
        />
        <a-input
          v-model:value="filters.uid"
          allow-clear
          :placeholder="$t('views.task.log.userId')"
          style="width: 120px"
          data-testid="task-log-filter-uid"
          @press-enter="search"
        />
        <a-input
          v-model:value="filters.taskId"
          allow-clear
          :placeholder="$t('views.task.log.taskId')"
          style="width: 120px"
          data-testid="task-log-filter-task-id"
          @press-enter="search"
        />
        <a-button type="primary" data-testid="task-log-search-btn" @click="search">{{ $t('views.common.search') }}</a-button>
      </div>

      <div class="mac-flex-wrap mac-task-log__actions">
        <a-button
          danger
          data-testid="task-log-batch-del-btn"
          :disabled="!selectedKeys.length"
          @click="batchRemove"
        >
          {{ $t('views.task.log.deleteCheck') }}
        </a-button>
        <a-button danger data-testid="task-log-clear-btn" @click="clearAll">{{ $t('views.task.log.clearAll') }}</a-button>
      </div>
    </div>

    <a-table
      :columns="columns"
      :data-source="rows"
      :pagination="pagination"
      :row-selection="rowSelection"
      row-key="id"
      size="small"
      :scroll="{ x: 900 }"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'action'">
          <code>{{ record.action }}</code>
        </template>
        <template v-else-if="column.key === 'status'">
          <a-tag :color="logStatusColor(record.status)">
            {{ statusLabel(record.status) }}
          </a-tag>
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
  import {
    clearTaskLogs,
    deleteTaskLogs,
    fetchTaskLogList,
    type TaskLogRow,
  } from '@/api/taskLog'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'TaskLogPage' })

  const pageTitle = computed(() => t('views.task.log.taskRecord'))
  const loading = ref(false)
  const rows = ref<TaskLogRow[]>([])
  const selectedKeys = ref<number[]>([])

  const filters = reactive({
    status: undefined as string | undefined,
    uid: '',
    taskId: '',
  })

  const pager = reactive({
    page: 1,
    limit: 20,
    total: 0,
  })

  // 契约口径：0=进行中 1=待领取 2=已领取（`admin-task-log` 标签）
  const STATUS_VALUES = ['0', '1', '2']

  function statusLabel(status: number | string) {
    const n = Number(status)
    if (n === 0) return t('views.task.log.doing')
    if (n === 1) return t('views.task.log.pending')
    return t('views.task.log.claimed')
  }

  const statusOptions = STATUS_VALUES.map((value) => ({ value, label: statusLabel(value) }))

  const columns = computed(() => [
    { title: 'ID', dataIndex: 'id', key: 'id', width: 72 },
    { title: t('views.task.log.userId'), dataIndex: 'user_id', key: 'user_id', width: 88 },
    { title: t('views.task.log.taskId'), dataIndex: 'task_id', key: 'task_id', width: 88 },
    { title: t('views.task.log.k45235f'), key: 'action', width: 140 },
    { title: t('views.task.log.kc7bff7'), dataIndex: 'progress', key: 'progress', width: 80 },
    { title: t('views.task.log.points'), dataIndex: 'points', key: 'points', width: 80 },
    { title: t('views.task.log.date'), dataIndex: 'log_date', key: 'log_date', width: 110 },
    { title: t('views.common.status'), key: 'status', width: 96 },
  ])

  const pagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.limit,
    total: pager.total,
    showSizeChanger: true,
    showTotal: (n) => t('views.task.log.totalCount', { n }),
  }))

  const rowSelection = computed(() => ({
    selectedRowKeys: selectedKeys.value,
    onChange: (keys: (string | number)[]) => {
      selectedKeys.value = keys.map((k) => Number(k))
    },
  }))

  function logStatusColor(status: number | string) {
    const n = Number(status)
    if (n === 0) return 'default'
    if (n === 1) return 'orange'
    return 'green'
  }

  /** 页面字段 uid/taskId → 契约参数 user_id/task_id；空值不下发 */
  function currentQuery() {
    return {
      userId: filters.uid.trim(),
      taskId: filters.taskId.trim(),
      status: filters.status,
    }
  }

  async function load() {
    loading.value = true
    try {
      const data = await fetchTaskLogList({
        ...currentQuery(),
        page: pager.page,
        limit: pager.limit,
      })
      rows.value = data.list
      pager.total = data.total
      pager.page = data.page
      pager.limit = data.limit
      selectedKeys.value = []
    } catch (e) {
      rows.value = []
      pager.total = 0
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
      title: t('views.task.log.confirmDeleteSelectedTaskRecord'),
      okType: 'danger',
      onOk: async () => {
        await deleteTaskLogs(ids)
        message.success(t('views.common.deleteSuccess'))
        await load()
      },
    })
  }

  /**
   * 「清空」：契约没有 `all` 参数，按**当前筛选**分页收集 id 后每 1000 条一批删
   * （分页收集在 `api/taskLog.ts` 的 `clearTaskLogs()` 里实现）。
   */
  function clearAll() {
    Modal.confirm({
      title: t('views.task.log.k2a632f'),
      okType: 'danger',
      onOk: async () => {
        try {
          await clearTaskLogs(currentQuery())
          message.success(t('views.common.deleteSuccess'))
        } catch (e) {
          message.error(e instanceof Error ? e.message : t('views.common.deleteFailed'))
        }
        await load()
      },
    })
  }

  onMounted(load)
</script>

<style lang="less" scoped>
  .mac-task-log__toolbar {
    display: flex;
    flex-wrap: wrap;
    gap: 12px;
    justify-content: space-between;
    margin-bottom: 12px;
  }
</style>
