<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <div class="mac-cj-publish__toolbar">
      <a-button @click="goBack">{{ $t('views.cj.publishPage.k5f2358') }}</a-button>
      <a-space wrap>
        <a-button danger :disabled="!selectedKeys.length" data-testid="cj-publish-del" @click="batchRemove">
          {{ $t('views.cj.publishPage.deleteCheck') }}
        </a-button>
        <a-button danger data-testid="cj-publish-clear" @click="clearAll">{{ $t('views.cj.publishPage.clear') }}</a-button>
        <a-button
          type="primary"
          :disabled="!selectedKeys.length"
          data-testid="cj-publish-import"
          @click="importSelected"
        >
          {{ $t('views.cj.publishPage.importSelect') }}
        </a-button>
        <a-button type="primary" data-testid="cj-publish-import-all" @click="importAll">{{ $t('views.cj.publishPage.importAll') }}</a-button>
      </a-space>
    </div>

    <a-tabs v-model:activeKey="statusTab" @change="onStatusChange">
      <a-tab-pane key="" :tab="$t('views.common.all')" />
      <a-tab-pane key="1" :tab="$t('views.cj.publishPage.unCollect')" />
      <a-tab-pane key="2" :tab="$t('views.cj.publishPage.alreadyCollect')" />
      <a-tab-pane key="3" :tab="$t('views.cj.publishPage.alreadyPublish')" />
    </a-tabs>

    <a-table
      data-testid="cj-publish-table"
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
        <template v-if="column.key === 'status'">
          {{ statusLabel(record.status) }}
        </template>
        <template v-else-if="column.key === 'url'">
          <a :href="record.url" target="_blank" rel="noopener noreferrer">{{ record.url }}</a>
        </template>
        <template v-else-if="column.key === 'action'">
          <a @click="openShow((record as CjContentRow))">{{ $t('views.cj.publishPage.view') }}</a>
        </template>
      </template>
    </a-table>

    <a-drawer v-model:open="showOpen" :title="$t('views.cj.publishPage.k1d53f8')" width="560" destroy-on-close>
      <pre v-if="showInfo" class="mac-cj-publish__preview">{{ formatShow(showInfo) }}</pre>
    </a-drawer>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref, watch } from 'vue'
  import { useRoute, useRouter } from 'vue-router'
  import { Modal, message } from 'ant-design-vue'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import {
    deleteCjContents,
    fetchCjContentShow,
    fetchCjPublish,
    importCjContents,
    type CjContentRow,
  } from '@/api/cj'
  import { useI18n, transformI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'CjPublishPage' })

  const route = useRoute()
  const router = useRouter()
  const loading = ref(false)
  const rows = ref<CjContentRow[]>([])
  const selectedKeys = ref<number[]>([])
  const statusTab = ref('')
  const showOpen = ref(false)
  const showInfo = ref<CjContentRow | null>(null)

  const pager = reactive({ page: 1, limit: 20, total: 0 })
  const nodeId = computed(() => Number(route.query.id || 0))
  const pageTitle = computed(() => transformI18n(route.meta?.title as string) || t('views.cj.publishPage.publishContent'))

  const columns = computed(() => [
    { title: 'ID', dataIndex: 'id', key: 'id', width: 72 },
    { title: t('views.common.status'), key: 'status', width: 100 },
    { title: t('views.common.name'), dataIndex: 'title', key: 'title', width: 200 },
    { title: 'URL', key: 'url' },
    { title: t('views.common.action'), key: 'action', width: 80, fixed: 'right' as const },
  ])

  const pagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.limit,
    total: pager.total,
    showTotal: (n) => t('views.cj.publishPage.totalCount', { n }),
  }))

  const rowSelection = computed(() => ({
    selectedRowKeys: selectedKeys.value,
    onChange: (keys: (string | number)[]) => {
      selectedKeys.value = keys.map((k) => Number(k))
    },
  }))

  function moduleBase() {
    const mod = String(route.meta?.moduleKey || '9')
    return `/mac/${mod}`
  }

  function goBack() {
    router.push(`${moduleBase()}/cj/index`)
  }

  function statusLabel(status: number | string) {
    const n = Number(status)
    if (n === 1) return t('views.cj.publishPage.unCollect')
    if (n === 2) return t('views.cj.publishPage.alreadyCollect')
    if (n === 3) return t('views.cj.publishPage.alreadyPublish')
    return String(status)
  }

  function formatShow(row: CjContentRow) {
    if (row.data && typeof row.data === 'object') {
      return JSON.stringify(row.data, null, 2)
    }
    return String(row.data || '')
  }

  async function load() {
    if (!nodeId.value) {
      message.warning(t('views.cj.publishPage.kc909ba'))
      return
    }
    loading.value = true
    try {
      const data = await fetchCjPublish({
        id: nodeId.value,
        page: pager.page,
        limit: pager.limit,
        status: statusTab.value,
      })
      rows.value = data.list || []
      pager.total = data.total || 0
      pager.page = data.page || pager.page
      selectedKeys.value = []
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  function onStatusChange() {
    pager.page = 1
    load()
  }

  function onTableChange(pag: TablePaginationConfig) {
    pager.page = pag.current || 1
    pager.limit = pag.pageSize || pager.limit
    load()
  }

  function batchRemove() {
    Modal.confirm({
      title: t('views.cj.publishPage.confirmDeleteSelectContent'),
      onOk: async () => {
        await deleteCjContents(selectedKeys.value, false, nodeId.value)
        message.success(t('views.common.deleteSuccess'))
        await load()
      },
    })
  }

  function clearAll() {
    Modal.confirm({
      title: t('views.cj.publishPage.confirmClearAllContent'),
      okType: 'danger',
      onOk: async () => {
        await deleteCjContents([], true, nodeId.value)
        message.success(t('views.cj.publishPage.clearSuccess'))
        await load()
      },
    })
  }

  async function importSelected() {
    await importCjContents({ id: nodeId.value, ids: selectedKeys.value.join(',') })
    message.success(t('views.cj.publishPage.importSuccess'))
    await load()
  }

  async function importAll() {
    Modal.confirm({
      title: t('views.cj.publishPage.kd4c146'),
      onOk: async () => {
        await importCjContents({ id: nodeId.value, all: true })
        message.success(t('views.cj.publishPage.importSuccess'))
        await load()
      },
    })
  }

  async function openShow(record: CjContentRow) {
    try {
      const data = await fetchCjContentShow(record.id)
      showInfo.value = data.info
      showOpen.value = true
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    }
  }

  watch(
    () => [route.query.id, route.query.status],
    () => {
      statusTab.value = String(route.query.status || '')
      pager.page = 1
      load()
    },
  )

  onMounted(load)
</script>

<style scoped>
  .mac-cj-publish__toolbar {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    justify-content: space-between;
    margin-bottom: 12px;
  }

  .mac-cj-publish__preview {
    margin: 0;
    white-space: pre-wrap;
    word-break: break-all;
    font-size: 12px;
  }
</style>
