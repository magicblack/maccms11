<template>
  <MacPageShell :title="$t('views.database.index.databaseManage')" :loading="loading" :show-footer="false" data-testid="database-index-page">
    <MacSegmentTabs
      v-model="activeTab"
      :tabs="dbTabs"
      variant="track"
      fit-content
      :aria-label="$t('views.database.index.databaseAction')"
      @update:model-value="onTabChange"
    />

    <div v-if="activeTab === 'tables'" class="mac-db-index__panel">
      <div class="mac-flex-wrap mac-db-index__actions">
        <a-button data-testid="database-refresh-btn" @click="loadTables">{{ $t('views.common.refresh') }}</a-button>
        <a-button
          :disabled="!selectedKeys.length"
          :loading="acting === 'optimize'"
          data-testid="database-optimize-btn"
          @click="maintainSelected('optimize')"
        >
          {{ $t('views.database.index.k0446e4') }}
        </a-button>
        <a-button
          :disabled="!selectedKeys.length"
          :loading="acting === 'analyze'"
          data-testid="database-analyze-btn"
          @click="maintainSelected('analyze')"
        >
          {{ $t('views.database.index.k5ea783') }}
        </a-button>
        <a-button
          :disabled="!selectedKeys.length"
          :loading="acting === 'backup'"
          data-testid="database-backup-selected-btn"
          @click="createBackup(selectedKeys)"
        >
          {{ $t('views.database.index.backupSelected') }}
        </a-button>
      </div>

      <a-table
        :columns="tableColumns"
        :data-source="tables"
        :row-selection="rowSelection"
        row-key="name"
        size="small"
        :pagination="false"
        data-testid="database-index-tables"
      >
        <template #bodyCell="{ column, record }">
          <template v-if="column.key === 'rows'">
            {{ Number(record.rows || 0).toLocaleString() }}
          </template>
          <template v-else-if="column.key === 'data_bytes'">
            {{ formatBytes(record.data_bytes) }}
          </template>
          <template v-else-if="column.key === 'index_bytes'">
            {{ formatBytes(record.index_bytes) }}
          </template>
          <template v-else-if="column.key === 'engine'">
            {{ record.engine || '—' }}
          </template>
          <template v-else-if="column.key === 'action'">
            <a-space size="small">
              <a @click="maintain('optimize', record.name)">{{ $t('views.database.index.kaa84ec') }}</a>
              <a @click="maintain('analyze', record.name)">{{ $t('views.database.index.k72fa7c') }}</a>
              <a @click="maintain('repair', record.name)">{{ $t('views.database.index.kf82661') }}</a>
              <a data-testid="database-columns-link" @click="openColumns(record.name)">{{ $t('views.database.index.columns') }}</a>
            </a-space>
          </template>
        </template>
      </a-table>
    </div>

    <div v-else class="mac-db-index__panel">
      <div class="mac-flex-wrap mac-db-index__actions">
        <a-button
          type="primary"
          :loading="acting === 'backup'"
          data-testid="database-backup-btn"
          @click="createBackup()"
        >
          {{ $t('views.database.index.backupDatabase') }}
        </a-button>
        <a-button data-testid="database-backup-refresh-btn" @click="loadBackups">{{ $t('views.common.refresh') }}</a-button>
      </div>

      <a-table
        :columns="backupColumns"
        :data-source="backups"
        :pagination="backupPagination"
        row-key="id"
        size="small"
        data-testid="database-index-backups"
        @change="onBackupTableChange"
      >
        <template #bodyCell="{ column, record }">
          <template v-if="column.key === 'type'">
            {{ DB_TASK_TYPE_TEXT[record.type] }}
          </template>
          <template v-else-if="column.key === 'status'">
            <a-tag :color="DB_TASK_STATUS_COLOR[record.status]">
              {{ DB_TASK_STATUS_TEXT[record.status] }}
            </a-tag>
          </template>
          <template v-else-if="column.key === 'size_bytes'">
            {{ record.size_bytes === null ? '—' : formatBytes(record.size_bytes) }}
          </template>
          <template v-else-if="column.key === 'created_at'">
            {{ formatTime(record.created_at) }}
          </template>
          <template v-else-if="column.key === 'result'">
            <span v-if="record.status === 'failed'" class="mac-db-index__danger">
              {{ record.error_message || $t('views.database.index.executeFailed') }}
            </span>
            <span v-else-if="record.status === 'done'">
              {{ record.table_count ?? 0 }} {{ $t('views.database.index.k7ca6ad') }} {{ record.row_count ?? 0 }} {{ $t('views.database.index.k2d5aef') }}
            </span>
            <span v-else class="mac-db-index__muted">—</span>
            <div v-if="record.tables && record.tables.length" class="mac-db-index__muted" data-testid="database-backup-tables">
              {{ $t('views.database.index.selectedTables') }}：{{ record.tables.join(', ') }}
            </div>
          </template>
          <template v-else-if="column.key === 'action'">
            <a-space size="small">
              <a
                v-if="record.type === 'backup' && record.status === 'done'"
                data-testid="database-restore-link"
                @click="restore(asRow(record))"
              >
                {{ $t('views.database.index.k69de8d') }}
              </a>
              <a
                class="mac-db-index__danger"
                data-testid="database-backup-del-link"
                @click="removeBackup(asRow(record))"
              >
                {{ $t('views.common.delete') }}
              </a>
            </a-space>
          </template>
        </template>
      </a-table>
    </div>
    <a-modal
      v-model:open="columnsOpen"
      :title="$t('views.database.index.columnsTitle', { table: columnsTable })"
      :footer="null"
      width="760px"
      data-testid="database-columns-modal"
    >
      <a-table
        :columns="columnColumns"
        :data-source="columnRows"
        :loading="columnsLoading"
        :pagination="false"
        row-key="field"
        size="small"
        data-testid="database-columns-table"
      >
        <template #bodyCell="{ column, record }">
          <template v-if="column.key === 'default'">
            {{ record.default === null ? 'NULL' : record.default }}
          </template>
        </template>
      </a-table>
    </a-modal>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import { Modal, message } from 'ant-design-vue'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import dayjs from 'dayjs'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import MacSegmentTabs from '@/components/mac/MacSegmentTabs.vue'
  import {
    DB_TASK_STATUS_COLOR,
    DB_TASK_STATUS_TEXT,
    DB_TASK_TYPE_TEXT,
    createDbBackup,
    fetchDbBackups,
    fetchDbColumns,
    fetchDbTables,
    formatBytes,
    maintainTable,
    removeDbBackup,
    restoreDbBackup,
    type DbBackupTask,
    type DbColumn,
    type DbMaintainAction,
    type DbTable,
  } from '@/api/databaseAdmin'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'DatabaseIndexPage' })

  const loading = ref(false)
  const acting = ref('')
  const activeTab = ref<'tables' | 'backups'>('tables')
  const dbTabs = computed(() => [
    { id: 'tables', label: t('views.database.index.k9060e6') },
    { id: 'backups', label: t('views.database.index.kb24b45') },
  ])
  const tables = ref<DbTable[]>([])
  const backups = ref<DbBackupTask[]>([])
  const selectedKeys = ref<string[]>([])
  const pager = reactive({ page: 1, limit: 20, total: 0 })

  const tableColumns = computed(() => [
    { title: t('views.database.index.k7ecd01'), dataIndex: 'name', key: 'name' },
    { title: t('views.database.index.k44761f'), key: 'rows', width: 120 },
    { title: t('views.database.index.data'), key: 'data_bytes', width: 110 },
    { title: t('views.database.index.kb271e4'), key: 'index_bytes', width: 110 },
    { title: t('views.database.index.k6c1b19'), key: 'engine', width: 100 },
    { title: t('views.common.action'), key: 'action', width: 210 },
  ])

  const backupColumns = computed(() => [
    { title: 'ID', dataIndex: 'id', key: 'id', width: 72 },
    { title: t('views.database.index.type'), key: 'type', width: 80 },
    { title: t('views.common.status'), key: 'status', width: 100 },
    { title: t('views.database.index.size'), key: 'size_bytes', width: 100 },
    { title: t('views.database.index.content'), key: 'result', width: 160 },
    { title: t('views.database.index.createTime'), key: 'created_at', width: 170 },
    { title: t('views.common.action'), key: 'action', width: 130, fixed: 'right' as const },
  ])

  const rowSelection = computed(() => ({
    selectedRowKeys: selectedKeys.value,
    onChange: (keys: (string | number)[]) => {
      selectedKeys.value = keys.map((k) => String(k))
    },
  }))

  const backupPagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.limit,
    total: pager.total,
    showSizeChanger: true,
    showTotal: (n) => t('views.database.index.totalCount', { n }),
  }))

  /** ：字段查看（v10 `Database::columns()`） */
  const columnsOpen = ref(false)
  const columnsTable = ref('')
  const columnsLoading = ref(false)
  const columnRows = ref<DbColumn[]>([])
  const columnColumns = computed(() => [
    { title: t('views.database.index.colField'), dataIndex: 'field', key: 'field' },
    { title: t('views.database.index.colType'), dataIndex: 'type', key: 'type' },
    { title: t('views.database.index.colNull'), dataIndex: 'null', key: 'null', width: 80 },
    { title: t('views.database.index.colKey'), dataIndex: 'key', key: 'key', width: 70 },
    { title: t('views.database.index.colDefault'), key: 'default', width: 120 },
    { title: t('views.database.index.colExtra'), dataIndex: 'extra', key: 'extra', width: 130 },
  ])

  async function openColumns(table: string) {
    columnsTable.value = table
    columnsOpen.value = true
    columnsLoading.value = true
    columnRows.value = []
    try {
      columnRows.value = await fetchDbColumns(table)
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.database.index.loadColumnsFailed'))
    } finally {
      columnsLoading.value = false
    }
  }

  /** 表格插槽给出的 record 是宽松类型，这里收敛成行类型 */
  const asRow = (record: unknown) => record as DbBackupTask

  function formatTime(value?: string | null) {
    if (!value) return '—'
    const d = dayjs(value)
    return d.isValid() ? d.format('YYYY-MM-DD HH:mm:ss') : value
  }

  async function loadTables() {
    loading.value = true
    try {
      tables.value = await fetchDbTables()
      selectedKeys.value = []
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.database.index.kc877b1'))
    } finally {
      loading.value = false
    }
  }

  async function loadBackups() {
    loading.value = true
    try {
      const data = await fetchDbBackups({ page: pager.page, per_page: pager.limit })
      backups.value = data.items
      pager.total = data.total
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.database.index.k553cf7'))
    } finally {
      loading.value = false
    }
  }

  function onTabChange(tab: string | number) {
    if (tab === 'backups') loadBackups()
    else loadTables()
  }

  function onBackupTableChange(pag: TablePaginationConfig) {
    pager.page = pag.current || 1
    pager.limit = pag.pageSize || 20
    loadBackups()
  }

  /** 后端会原样透传 MySQL 的提示文字（例如 InnoDB 不支持 repair），有提示就摊开给站长看 */
  async function maintain(action: DbMaintainAction, table: string) {
    acting.value = action
    try {
      const rows = await maintainTable(action, table)
      const notes = rows.map((r) => r.msg_text).filter(Boolean)
      if (notes.length) {
        Modal.info({ title: t('views.database.index.executeResult'), content: notes.join('；') })
      } else {
        message.success(t('views.database.index.alreadyExecute'))
      }
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.database.index.executeFailed'))
    } finally {
      acting.value = ''
    }
  }

  async function maintainSelected(action: DbMaintainAction) {
    const names = [...selectedKeys.value]
    if (!names.length) return
    acting.value = action
    const notes: string[] = []
    try {
      for (const name of names) {
        const rows = await maintainTable(action, name)
        rows.forEach((r) => r.msg_text && notes.push(`${name}: ${r.msg_text}`))
      }
      if (notes.length) Modal.info({ title: t('views.database.index.executeResult'), content: notes.join('；') })
      else message.success(t('views.database.index.alreadyExecute'))
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.database.index.executeFailed'))
    } finally {
      acting.value = ''
    }
  }

  /** ：v10 勾选表备份——`tables` 为空表示全部 */
  async function createBackup(tables: string[] = []) {
    acting.value = 'backup'
    try {
      await createDbBackup(tables)
      message.success(t('views.database.index.kef1988'))
      // 从「表与维护」页签备份所选表后切到备份列表，让人看到刚建的任务。
      activeTab.value = 'backups'
      await loadBackups()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.database.index.createBackupFailed'))
    } finally {
      acting.value = ''
    }
  }

  function restore(record: DbBackupTask) {
    if (!record.checksum) {
      message.warning(t('views.database.index.k3296ff'))
      return
    }
    Modal.confirm({
      title: t('views.database.index.restoreConfirmTitle', { id: record.id }),
      content: t('views.database.index.k67a92e'),
      okText: t('views.database.index.kf1bfe2'),
      okType: 'danger',
      onOk: async () => {
        try {
          await restoreDbBackup(record.id, record.checksum as string)
          message.success(t('views.database.index.ka4c2e9'))
          await loadBackups()
        } catch (e) {
          message.error(e instanceof Error ? e.message : t('views.database.index.k7bd43c'))
        }
      },
    })
  }

  function removeBackup(record: DbBackupTask) {
    Modal.confirm({
      title: t('views.database.index.deleteBackupConfirmTitle', { id: record.id }),
      okType: 'danger',
      onOk: async () => {
        try {
          await removeDbBackup(record.id)
          message.success(t('views.database.index.alreadyDelete'))
          await loadBackups()
        } catch (e) {
          message.error(e instanceof Error ? e.message : t('views.common.deleteFailed'))
        }
      },
    })
  }

  onMounted(loadTables)
</script>

<style lang="less" scoped>
  .mac-db-index__panel {
    margin-top: 12px;
  }

  .mac-db-index__actions {
    margin-bottom: 12px;
  }

  .mac-db-index__danger {
    color: #ff4d4f;
  }

  .mac-db-index__muted {
    color: var(--mac-admin-muted);
  }
</style>
