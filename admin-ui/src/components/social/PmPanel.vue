<!--
  面板组件：原独立页面收敛而来，由宿主页面的按钮 + 抽屉打开（不再单独占菜单项）。
-->
<template>
  <div class="mac-panel">
    <div class="mac-pm__toolbar">
      <a-input
        v-model:value="filters.from_uid"
        allow-clear
        :placeholder="$t('components.panels.pm.fromIdPlaceholder')"
        style="width: 110px"
        data-testid="pm-filter-from"
      />
      <a-input
        v-model:value="filters.to_uid"
        allow-clear
        :placeholder="$t('components.panels.pm.toIdPlaceholder')"
        style="width: 110px"
        data-testid="pm-filter-to"
      />
      <a-select
        v-model:value="filters.is_read"
        allow-clear
        :placeholder="$t('components.panels.pm.read')"
        style="width: 100px"
        :options="readOptions"
        data-testid="pm-filter-read"
      />
      <a-select
        v-model:value="filters.status"
        allow-clear
        :placeholder="$t('components.panels.common.status')"
        style="width: 100px"
        :options="statusOptions"
        data-testid="pm-filter-status"
      />
      <a-button type="primary" data-testid="pm-search-btn" @click="search">
        {{ $t('components.panels.common.search') }}
      </a-button>
      <!-- ：v10 `UserPm::field()` 改的是 `pm_status`（禁用/正常），按钮文字与行为一致 -->
      <a-button :disabled="!selectedIds.length" data-testid="pm-disable-btn" @click="setSelectedStatus(0)">
        {{ $t('components.panels.pm.disable') }}
      </a-button>
      <a-button :disabled="!selectedIds.length" data-testid="pm-restore-btn" @click="setSelectedStatus(1)">
        {{ $t('components.panels.pm.restore') }}
      </a-button>
      <a-button danger :disabled="!selectedIds.length" data-testid="pm-delete-btn" @click="deleteSelected">
        {{ $t('components.panels.pm.deleteSelected') }}
      </a-button>
      <a-button danger data-testid="pm-delete-all-btn" @click="deleteAll">
        {{ $t('components.panels.pm.deleteAll') }}
      </a-button>
    </div>
    <a-table
      :columns="columns"
      :data-source="rows"
      :pagination="pagination"
      :row-selection="{ selectedRowKeys: selectedIds, onChange: (keys: string[]) => (selectedIds = keys) }"
      row-key="pm_id"
      size="small"
      data-testid="pm-table"
      :scroll="{ x: 1100 }"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'from_uid'">
          <MacUserCell :user-id="record.from_uid" :name="record.from_name" :portrait="record.from_portrait" />
        </template>
        <template v-else-if="column.key === 'to_uid'">
          <MacUserCell :user-id="record.to_uid" :name="record.to_name" :portrait="record.to_portrait" />
        </template>
        <template v-else-if="column.key === 'status'">
          <a-tag :color="record.status === 1 ? 'green' : 'red'" :data-testid="`pm-status-${record.pm_id}`">
            {{ record.status === 1 ? $t('components.panels.pm.statusNormal') : $t('components.panels.pm.statusDisabled') }}
          </a-tag>
        </template>
        <template v-else-if="column.key === 'is_read'">
          <a-tag :color="record.is_read ? 'green' : 'default'">
            {{ record.is_read ? $t('components.panels.pm.read') : $t('components.panels.pm.unread') }}
          </a-tag>
        </template>
        <template v-else-if="column.key === 'created_at'">
          {{ formatTime(record.created_at) }}
        </template>
      </template>
    </a-table>
  </div>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import { message, Modal } from 'ant-design-vue'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import { adminPmBatchDelete, adminPmSetStatus } from '@/api/generated/endpoints/admin-pm'
  import { ApiError } from '@/adapters/http'
  import { fetchPmList, type PmRow } from '@/api/pm'
  import MacUserCell from '@/components/mac/MacUserCell.vue'
  import { useI18n } from '@/hooks/useI18n'

  defineOptions({ name: 'PmPanel' })

  const { t } = useI18n()

  const loading = ref(false)
  const rows = ref<PmRow[]>([])
  const selectedIds = ref<string[]>([])

  /** 批量禁用 / 恢复（PATCH /admin/pm/status {ids, status}，v10 `pm_status`；禁用后会员侧不可见） */
  async function setSelectedStatus(status: 0 | 1) {
    if (!selectedIds.value.length) return
    try {
      await adminPmSetStatus({ ids: selectedIds.value.map(Number), status })
      message.success(t(status === 0 ? 'components.panels.pm.disableDone' : 'components.panels.pm.restoreDone'))
      selectedIds.value = []
      await load()
    } catch (e) {
      message.error(e instanceof ApiError ? e.message : t('components.panels.common.loadFailed'))
    }
  }

  /** 批量删除（DELETE /admin/pm {ids}，物理删除） */
  function deleteSelected() {
    const count = selectedIds.value.length
    Modal.confirm({
      title: t('components.panels.pm.deleteConfirm', { count }),
      onOk: async () => {
        try {
          await adminPmBatchDelete({ ids: selectedIds.value.map(Number) })
          message.success(t('components.panels.common.deleteSuccess'))
          selectedIds.value = []
          await load()
        } catch (e) {
          message.error(e instanceof ApiError ? e.message : t('components.panels.common.loadFailed'))
        }
      },
    })
  }

  /** 清空全部（DELETE /admin/pm {all: true}，服务端分块物理删除） */
  function deleteAll() {
    Modal.confirm({
      title: t('components.panels.pm.deleteAllConfirm'),
      onOk: async () => {
        try {
          await adminPmBatchDelete({ all: true })
          message.success(t('components.panels.common.deleteSuccess'))
          selectedIds.value = []
          await load()
        } catch (e) {
          message.error(e instanceof ApiError ? e.message : t('components.panels.common.loadFailed'))
        }
      },
    })
  }
  const filters = reactive({ from_uid: '', to_uid: '', is_read: undefined as string | undefined, status: undefined as string | undefined })
  const pager = reactive({ page: 1, limit: 20, total: 0 })
  const readOptions = computed(() => [
    { label: t('components.panels.pm.unread'), value: '0' },
    { label: t('components.panels.pm.read'), value: '1' },
  ])
  const statusOptions = computed(() => [
    { label: t('components.panels.pm.statusNormal'), value: '1' },
    { label: t('components.panels.pm.statusDisabled'), value: '0' },
  ])
  const columns = computed(() => [
    { title: 'ID', dataIndex: 'pm_id', key: 'pm_id', width: 72 },
    { title: t('components.panels.pm.colFrom'), dataIndex: 'from_uid', key: 'from_uid', width: 160 },
    { title: t('components.panels.pm.colTo'), dataIndex: 'to_uid', key: 'to_uid', width: 160 },
    { title: t('components.panels.common.content'), dataIndex: 'content', key: 'content', ellipsis: true },
    { title: 'IP', dataIndex: 'ip', key: 'ip', width: 120 },
    { title: t('components.panels.pm.read'), key: 'is_read', width: 80 },
    { title: t('components.panels.common.status'), key: 'status', width: 80 },
    { title: t('components.panels.common.time'), key: 'created_at', width: 150 },
  ])
  const pagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.limit,
    total: pager.total,
    showSizeChanger: true,
    showTotal: (total) => t('components.panels.common.totalCount', { n: total }),
  }))

  function formatTime(ts: number) {
    if (!ts) return '—'
    const d = new Date(ts * 1000)
    const p = (v: number) => String(v).padStart(2, '0')
    return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())} ${p(d.getHours())}:${p(d.getMinutes())}`
  }

  async function load() {
    loading.value = true
    try {
      const data = await fetchPmList({
        page: pager.page,
        limit: pager.limit,
        from_uid: filters.from_uid.trim(),
        to_uid: filters.to_uid.trim(),
        is_read: filters.is_read,
        status: filters.status,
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

  onMounted(load)
</script>

<style lang="less" scoped>
  .mac-pm__toolbar {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-bottom: 12px;
  }
</style>
