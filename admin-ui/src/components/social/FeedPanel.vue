<!--
  面板组件：原独立页面收敛而来，由宿主页面的按钮 + 抽屉打开（不再单独占菜单项）。
-->
<template>
  <div class="mac-panel">
    <div class="mac-feed__toolbar">
      <a-input
        v-model:value="filters.user_id"
        allow-clear
        :placeholder="$t('components.panels.common.userIdPlaceholder')"
        style="width: 110px"
        data-testid="feed-filter-user"
      />
      <a-select
        v-model:value="filters.type"
        allow-clear
        :placeholder="$t('components.panels.common.type')"
        style="width: 120px"
        :options="typeOptions"
        data-testid="feed-filter-type"
      />
      <a-button type="primary" data-testid="feed-search-btn" @click="search">
        {{ $t('components.panels.common.search') }}
      </a-button>
      <a-button
        danger
        :disabled="!selectedKeys.length"
        :loading="deleting"
        data-testid="feed-batch-del-btn"
        @click="batchRemove"
      >
        {{ $t('components.panels.common.batchDelete') }}
      </a-button>
      <a-button danger :loading="deleting" data-testid="feed-clear-btn" @click="clearAll">
        {{ $t('components.panels.feed.clearAll') }}
      </a-button>
    </div>
    <a-table
      :columns="columns"
      :data-source="rows"
      :pagination="pagination"
      :row-selection="rowSelection"
      :loading="loading"
      row-key="feed_id"
      size="small"
      data-testid="feed-table"
      :scroll="{ x: 960 }"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'user_id'">
          <MacUserCell :user-id="record.user_id" :name="record.user_name" :portrait="record.user_portrait" />
        </template>
        <template v-else-if="column.key === 'type'">
          <a-tag>{{ typeLabel(record.type) }}</a-tag>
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
  import { Modal, message } from 'ant-design-vue'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import { FEED_TYPE_OPTIONS, clearFeeds, deleteFeeds, fetchFeedList, type FeedRow } from '@/api/feed'
  import MacUserCell from '@/components/mac/MacUserCell.vue'
  import { useI18n } from '@/hooks/useI18n'

  defineOptions({ name: 'FeedPanel' })

  const { t } = useI18n()

  const TYPE_LABEL_KEYS: Record<string, string> = {
    fav: 'components.panels.feed.typeFav',
    comment: 'components.panels.feed.typeComment',
    reply: 'components.panels.feed.typeReply',
    follow: 'components.panels.feed.typeFollow',
    share: 'components.panels.feed.typeShare',
    danmaku: 'components.panels.feed.typeDanmaku',
    chat: 'components.panels.feed.typeChat',
  }
  const typeLabel = (v: string | undefined) => {
    const key = v ? TYPE_LABEL_KEYS[v] : undefined
    if (key) return t(key)
    return FEED_TYPE_OPTIONS.find((o) => o.value === v)?.label ?? String(v ?? '—')
  }

  const loading = ref(false)
  const deleting = ref(false)
  const rows = ref<FeedRow[]>([])
  const selectedKeys = ref<number[]>([])
  const filters = reactive({ user_id: '', type: undefined as string | undefined })
  const pager = reactive({ page: 1, limit: 20, total: 0 })
  const typeOptions = computed(() =>
    FEED_TYPE_OPTIONS.map((o) => ({ ...o, label: t(TYPE_LABEL_KEYS[String(o.value)] ?? '') || o.label })),
  )
  const columns = computed(() => [
    { title: 'ID', dataIndex: 'feed_id', key: 'feed_id', width: 72 },
    { title: t('components.panels.common.user'), dataIndex: 'user_id', key: 'user_id', width: 170 },
    { title: t('components.panels.common.type'), key: 'type', width: 88 },
    { title: 'mid', dataIndex: 'mid', key: 'mid', width: 64 },
    { title: 'rid', dataIndex: 'rid', key: 'rid', width: 64 },
    { title: 'pid', dataIndex: 'pid', key: 'pid', width: 64 },
    { title: t('components.panels.feed.colSummary'), dataIndex: 'text', key: 'text', ellipsis: true },
    { title: t('components.panels.common.time'), key: 'created_at', width: 150 },
  ])
  const pagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.limit,
    total: pager.total,
    showSizeChanger: true,
    showTotal: (total) => t('components.panels.common.totalCount', { n: total }),
  }))
  const rowSelection = computed(() => ({
    selectedRowKeys: selectedKeys.value,
    onChange: (keys: (string | number)[]) => {
      selectedKeys.value = keys.map((k) => Number(k)).filter((n) => Number.isFinite(n) && n > 0)
    },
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
      const data = await fetchFeedList({
        page: pager.page,
        limit: pager.limit,
        user_id: filters.user_id.trim(),
        type: filters.type,
      })
      rows.value = data.list
      pager.total = data.total
      pager.page = data.page
      pager.limit = data.limit
      selectedKeys.value = []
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

  function clearAll() {
    Modal.confirm({
      title: t('components.panels.feed.clearAllConfirm'),
      okType: 'danger',
      onOk: async () => {
        deleting.value = true
        try {
          await clearFeeds()
          message.success(t('components.panels.common.deleteSuccess'))
          selectedKeys.value = []
          await load()
        } catch (e) {
          message.error(e instanceof Error ? e.message : t('components.panels.common.operateFailed'))
        } finally {
          deleting.value = false
        }
      },
    })
  }

  function batchRemove() {
    const ids = [...selectedKeys.value]
    if (!ids.length) {
      message.warning(t('components.panels.common.selectFirst'))
      return
    }
    Modal.confirm({
      title: t('components.panels.common.confirmBatchDelete', { n: ids.length }),
      okType: 'danger',
      onOk: async () => {
        deleting.value = true
        try {
          await deleteFeeds(ids)
          message.success(t('components.panels.common.deleteSuccess'))
          await load()
        } catch (e) {
          message.error(e instanceof Error ? e.message : t('components.panels.common.operateFailed'))
        } finally {
          deleting.value = false
        }
      },
    })
  }

  onMounted(load)
</script>

<style lang="less" scoped>
  .mac-feed__toolbar {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-bottom: 12px;
  }
</style>
