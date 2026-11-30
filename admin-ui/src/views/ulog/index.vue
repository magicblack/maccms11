<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <div class="mac-ulog__toolbar">
      <div class="mac-flex-wrap">
        <a-select v-model:value="filters.mid" allow-clear :placeholder="$t('views.ulog.kfac54c')" style="width: 110px" :options="midOptions" data-testid="ulog-filter-mid" />
        <a-select v-model:value="filters.type" allow-clear :placeholder="$t('views.ulog.type')" style="width: 110px" :options="typeOptions" data-testid="ulog-filter-type" />
        <a-input v-model:value="filters.uid" allow-clear :placeholder="$t('views.ulog.memberId')" style="width: 100px" data-testid="ulog-filter-uid" @press-enter="search" />
        <a-button type="primary" data-testid="ulog-search-btn" @click="search">{{ $t('views.common.search') }}</a-button>
        <a-button danger data-testid="ulog-batch-del-btn" :disabled="!selectedKeys.length" @click="batchRemove">{{ $t('views.ulog.deleteCheck') }}</a-button>
        <a-button danger data-testid="ulog-clear-btn" @click="clearAll">{{ $t('views.ulog.clearAll') }}</a-button>
      </div>
    </div>

    <a-table :columns="columns" :data-source="rows" :pagination="pagination" :row-selection="rowSelection" row-key="ulog_id" size="small" :scroll="{ x: 1100 }" @change="onTableChange">
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'user'">[{{ record.user_id }}]{{ record.user_name }}</template>
        <template v-else-if="column.key === 'ulog_mid'">{{ midLabel(record.ulog_mid) }}</template>
        <template v-else-if="column.key === 'ulog_type'">{{ typeLabel(record.ulog_type) }}</template>
        <template v-else-if="column.key === 'rid'">{{ record.ulog_rid }}{{ Number(record.ulog_sid) > 0 ? `-${record.ulog_sid}` : '' }}{{ Number(record.ulog_nid) > 0 ? `-${record.ulog_nid}` : '' }}</template>
        <template v-else-if="column.key === 'name'">[{{ record.data?.name || '—' }}]</template>
        <template v-else-if="column.key === 'ulog_time'">{{ formatMacTime(record.ulog_time) }}</template>
        <template v-else-if="column.key === 'action'"><a class="mac-ulog__danger" @click="removeOne(record)">{{ $t('views.common.delete') }}</a></template>
      </template>
    </a-table>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import { Modal, message } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import { isoToUnix } from '@/api/contentCommon'
  import { formatMacTime } from '@/utils/dateUtil'
  import { useI18n } from '@/hooks/useI18n'
  import {
    clearUserRecords,
    deleteUserRecords,
    fetchUserRecordList,
    type UserRecordRow,
  } from '@/api/userRecord'

  const { t } = useI18n()

  defineOptions({ name: 'UlogIndexPage' })

  const pageTitle = computed(() => t('views.ulog.visitLog'))
  const loading = ref(false)
  const rows = ref<Record<string, unknown>[]>([])
  const selectedKeys = ref<number[]>([])
  const filters = reactive({
    mid: undefined as string | undefined,
    type: undefined as string | undefined,
    uid: '',
  })
  const pager = reactive({ page: 1, limit: 20, total: 0 })
  const midOptions = computed(() => [{ label: t('views.ulog.video'), value: '1' }, { label: t('views.ulog.article'), value: '2' }, { label: t('views.ulog.topic'), value: '3' }, { label: t('views.ulog.actor'), value: '8' }])
  const typeOptions = computed(() => [{ label: t('views.ulog.k9c5c5c'), value: '1' }, { label: t('views.ulog.kae336c'), value: '2' }, { label: t('views.ulog.k6b2d91'), value: '3' }, { label: t('views.ulog.kb85270'), value: '4' }, { label: t('views.ulog.download'), value: '5' }])

  const columns = computed(() => [
    { title: 'ID', dataIndex: 'ulog_id', key: 'ulog_id', width: 72 },
    { title: t('views.ulog.user'), key: 'user', width: 140 },
    { title: t('views.ulog.kfac54c'), key: 'ulog_mid', width: 80 },
    { title: t('views.ulog.type'), key: 'ulog_type', width: 80 },
    { title: t('views.ulog.points'), dataIndex: 'ulog_points', key: 'ulog_points', width: 70 },
    { title: t('views.ulog.k5d7620'), key: 'rid', width: 120 },
    { title: t('views.ulog.dataName'), key: 'name' },
    { title: t('views.ulog.time'), key: 'ulog_time', width: 160 },
    { title: t('views.common.action'), key: 'action', width: 80, fixed: 'right' as const },
  ])
  const pagination = computed<TablePaginationConfig>(() => ({ current: pager.page, pageSize: pager.limit, total: pager.total, showSizeChanger: true, showTotal: (n) => t('views.ulog.totalCount', { n }) }))
  const rowSelection = computed(() => ({ selectedRowKeys: selectedKeys.value, onChange: (keys: (string | number)[]) => { selectedKeys.value = keys.map(Number) } }))

  function midLabel(v: string | number) { return midOptions.value.find((o) => o.value === String(v))?.label || String(v) }
  function typeLabel(v: string | number) { return typeOptions.value.find((o) => o.value === String(v))?.label || String(v) }

  /** 端点行 → 本页展示形状（`data.name` 现在是端点直接给的 `title`） */
  function toRow(row: UserRecordRow): Record<string, unknown> {
    return {
      ulog_id: row.id,
      user_id: row.user_id,
      user_name: row.user_name || '',
      ulog_mid: row.mid,
      ulog_type: row.type,
      ulog_points: row.points,
      ulog_rid: row.rid,
      ulog_sid: row.sid,
      ulog_nid: row.nid,
      ulog_time: isoToUnix(row.created_at),
      data: { name: row.title || '' },
    }
  }

  function query() {
    return {
      page: pager.page,
      limit: pager.limit,
      mid: filters.mid,
      type: filters.type,
      userId: filters.uid.trim(),
    }
  }

  async function load() {
    loading.value = true
    try {
      const data = await fetchUserRecordList(query())
      rows.value = data.list.map(toRow)
      pager.total = data.total
      pager.page = data.page
      pager.limit = data.limit
      selectedKeys.value = []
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

  function onTableChange(p: TablePaginationConfig) {
    pager.page = p.current || 1
    pager.limit = p.pageSize || 20
    load()
  }

  async function batchRemove() {
    if (!selectedKeys.value.length) return
    Modal.confirm({
      title: t('views.ulog.deleteCheck'),
      content: t('views.ulog.confirmDelete', { n: selectedKeys.value.length }),
      okType: 'danger',
      onOk: async () => {
        try {
          const deleted = await deleteUserRecords(selectedKeys.value)
          message.success(t('views.ulog.deleted', { n: deleted }))
          await load()
        } catch (e) {
          message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
        }
      },
    })
  }

  /**
   * 「清空」没有 all 参数：按**当前筛选**分页收集 id 再分批删（api 层实现），
   * 所以这里要显式告知清的是"当前筛选下"的记录。
   */
  function clearAll() {
    Modal.confirm({
      title: t('views.ulog.clearAll'),
      content: t('views.ulog.confirmClearAll'),
      okType: 'danger',
      onOk: async () => {
        try {
          const deleted = await clearUserRecords(query())
          message.success(t('views.ulog.deleted', { n: deleted }))
          await load()
        } catch (e) {
          message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
        }
      },
    })
  }

  function removeOne(record: Record<string, unknown>) {
    Modal.confirm({
      title: t('views.common.delete'),
      okType: 'danger',
      onOk: async () => {
        try {
          await deleteUserRecords([Number(record.ulog_id)])
          message.success(t('views.ulog.deleted', { n: 1 }))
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
  .mac-ulog__toolbar { margin-bottom: 12px; }
  .mac-ulog__danger { color: #ff4d4f; }
</style>
