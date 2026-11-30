<!--
  来路访问记录。v10 没有菜单项，从网址列表每行的「来路」进入
  （预填该网址的域名）；这里同样不占菜单位，由网址列表的按钮 + 抽屉打开。
-->
<template>
  <div class="mac-panel">
    <div class="mac-visit-log__toolbar">
      <a-input-number
        v-model:value="filters.userId"
        :min="1"
        :precision="0"
        :placeholder="$t('components.panels.visitLog.userId')"
        style="width: 130px"
        data-testid="visit-log-user"
      />
      <a-select
        v-model:value="filters.days"
        allow-clear
        :placeholder="$t('components.panels.visitLog.time')"
        style="width: 130px"
        :options="dayOptions"
        data-testid="visit-log-days"
      />
      <a-input
        v-model:value="filters.referer"
        allow-clear
        :placeholder="$t('components.panels.visitLog.referer')"
        style="width: 240px"
        data-testid="visit-log-referer"
        @press-enter="search"
      />
      <a-button type="primary" data-testid="visit-log-search-btn" @click="search">
        {{ $t('components.panels.common.query') }}
      </a-button>
      <a-button danger :disabled="!selectedKeys.length" data-testid="visit-log-del-btn" @click="removeSelected">
        {{ $t('components.panels.visitLog.deleteSelected') }}
      </a-button>
      <a-button danger data-testid="visit-log-clear-btn" @click="clearAll">
        {{ $t('components.panels.visitLog.clear') }}
      </a-button>
    </div>
    <a-table
      data-testid="visit-log-table"
      row-key="id"
      size="small"
      :columns="columns"
      :data-source="rows"
      :pagination="pagination"
      :loading="loading"
      :row-selection="{ selectedRowKeys: selectedKeys, onChange: onSelect }"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'user'">
          {{ Number(record.user_id) > 0 ? `[${record.user_id}]` : $t('components.panels.visitLog.guest') }}
        </template>
        <template v-else-if="column.key === 'action'">
          <a class="mac-visit-log__danger" :data-testid="`visit-log-del-${record.id}`" @click="removeOne(Number(record.id))">
            {{ $t('views.common.delete') }}
          </a>
        </template>
      </template>
    </a-table>
  </div>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import { Modal, message } from 'ant-design-vue'
  import { clearVisits, deleteVisits, fetchVisitList, type VisitRow } from '@/api/visit'
  import { useI18n } from '@/hooks/useI18n'

  defineOptions({ name: 'VisitLogPanel' })

  const props = defineProps<{ referer?: string }>()

  const { t } = useI18n()

  const loading = ref(false)
  const rows = ref<VisitRow[]>([])
  const selectedKeys = ref<number[]>([])
  const pager = reactive({ page: 1, limit: 20, total: 0 })
  const filters = reactive<{ userId?: number; days?: number; referer: string }>({
    userId: undefined,
    days: undefined,
    referer: props.referer ?? '',
  })

  /** 照 v10：当天 / 一周内 / 一月内 */
  const dayOptions = computed(() => [
    { value: 0, label: t('components.panels.visitLog.today') },
    { value: 7, label: t('components.panels.visitLog.week') },
    { value: 30, label: t('components.panels.visitLog.month') },
  ])

  const columns = computed(() => [
    { title: 'ID', dataIndex: 'id', key: 'id', width: 80 },
    { title: t('components.panels.visitLog.colUser'), key: 'user', width: 110 },
    { title: 'IP', dataIndex: 'ip', key: 'ip', width: 140 },
    { title: t('components.panels.visitLog.colReferer'), dataIndex: 'referer', key: 'referer', ellipsis: true },
    { title: t('components.panels.visitLog.colTime'), dataIndex: 'created_at', key: 'created_at', width: 170 },
    { title: t('views.common.action'), key: 'action', width: 80 },
  ])

  const pagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.limit,
    total: pager.total,
    showSizeChanger: true,
    showTotal: (total: number) => t('components.panels.common.totalCount', { n: total }),
  }))

  async function load() {
    loading.value = true
    try {
      const data = await fetchVisitList({
        page: pager.page,
        limit: pager.limit,
        userId: filters.userId ?? undefined,
        days: filters.days ?? undefined,
        referer: filters.referer,
      })
      rows.value = data.list
      pager.total = data.total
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

  function onTableChange(pag: TablePaginationConfig) {
    pager.page = pag.current || 1
    pager.limit = pag.pageSize || 20
    load()
  }

  function onSelect(keys: (string | number)[]) {
    selectedKeys.value = keys.map(Number)
  }

  async function remove(ids: number[]) {
    try {
      await deleteVisits(ids)
      message.success(t('views.common.deleteSuccess'))
      load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.deleteFailed'))
    }
  }

  function removeOne(id: number) {
    remove([id])
  }

  function removeSelected() {
    if (selectedKeys.value.length) remove([...selectedKeys.value])
  }

  function clearAll() {
    Modal.confirm({
      title: t('components.panels.visitLog.clearConfirm'),
      okType: 'danger',
      onOk: async () => {
        try {
          await clearVisits()
          message.success(t('views.common.deleteSuccess'))
          search()
        } catch (e) {
          message.error(e instanceof Error ? e.message : t('views.common.deleteFailed'))
        }
      },
    })
  }

  onMounted(load)
</script>

<style scoped lang="less">
  .mac-visit-log__toolbar {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-bottom: 12px;
  }

  .mac-visit-log__danger {
    color: #ff4d4f;
  }
</style>
