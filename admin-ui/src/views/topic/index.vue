<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <div class="mac-topic__toolbar">
      <div class="mac-flex-wrap">
        <a-select
          v-model:value="statusFilter"
          allow-clear
          :placeholder="$t('views.common.status')"
          style="width: 120px"
          :options="statusFilterOptions"
          data-testid="topic-filter-status"
        />
        <a-input
          v-model:value="keyword"
          allow-clear
          :placeholder="$t('views.topic.searchName')"
          style="width: 220px"
          data-testid="topic-search-input"
          @press-enter="search"
        />
        <a-button type="primary" data-testid="topic-search-btn" @click="search">{{ $t('views.common.search') }}</a-button>
        <a-button data-testid="topic-reset-btn" @click="reset">{{ $t('views.common.reset') }}</a-button>
        <ImageLocalizeButton :mid="3" testid-prefix="topic" />
        <a-button type="primary" data-testid="topic-add-btn" @click="goCreate">
          <template #icon><PlusOutlined /></template>
          {{ $t('views.common.add') }}
        </a-button>
        <a-button
          danger
          data-testid="topic-batch-del-btn"
          :disabled="!selectedKeys.length"
          @click="batchRemove"
        >
          {{ $t('views.topic.deleteCheck') }}
        </a-button>
        <a-select
          :placeholder="$t('views.topic.batchRecommend')"
          style="width: 140px"
          :disabled="!selectedKeys.length"
          :options="TOPIC_LEVEL_OPTIONS"
          @change="(v: number) => batchLevel(v)"
        />
        <a-button :disabled="!selectedKeys.length" @click="batchStatus('1')">{{ $t('views.topic.auditPass') }}</a-button>
        <a-button :disabled="!selectedKeys.length" @click="batchStatus('0')">{{ $t('views.topic.cancelAudit') }}</a-button>
      </div>
    </div>

    <a-table
      :columns="columns"
      :data-source="rows"
      :pagination="pagination"
      :row-selection="rowSelection"
      row-key="topic_id"
      size="small"
      :scroll="{ x: 1100 }"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'topic_name'">
          <span>{{ record.topic_name }}</span>
          <a-tag v-if="Number(record.topic_status) === 0" color="red" style="margin-left: 6px">{{ $t('views.topic.unAudit') }}</a-tag>
        </template>
        <template v-else-if="column.key === 'topic_level'">
          <a-tag color="orange">{{ record.topic_level }}</a-tag>
        </template>
        <template v-else-if="column.key === 'ismake'">
          <a-tag :color="Number(record.ismake) === 1 ? 'green' : 'default'">
            {{ Number(record.ismake) === 1 ? 'Y' : 'N' }}
          </a-tag>
        </template>
        <template v-else-if="column.key === 'topic_time'">
          {{ formatTime(record.topic_time) }}
        </template>
        <template v-else-if="column.key === 'action'">
          <a-space size="small">
            <a @click="goEdit((record as EditableTopic))">{{ $t('views.common.edit') }}</a>
            <a class="mac-topic__danger" @click="removeOne((record as EditableTopic))">{{ $t('views.common.delete') }}</a>
          </a-space>
        </template>
      </template>
    </a-table>

  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import { useRoute, useRouter } from 'vue-router'
  import { Modal, message } from 'ant-design-vue'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import { PlusOutlined } from '@ant-design/icons-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import ImageLocalizeButton from '@/components/imageLocalize/ImageLocalizeButton.vue'
  import {
    TOPIC_LEVEL_OPTIONS,
    deleteTopics,
    fetchTopicList,
    patchTopicField,
    type TopicRow,
  } from '@/api/topic'
  import { topicRouteBase } from './topicForm'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'TopicIndexPage' })

  type EditableTopic = TopicRow & {
    topic_status: number
    topic_level: number
    topic_sort: number
    topic_hits: number
    topic_hits_month: number
    topic_hits_week: number
    topic_hits_day: number
    topic_score: number
    topic_score_all: number
    topic_score_num: number
    topic_up: number
    topic_down: number
  }

  const route = useRoute()
  const router = useRouter()
  const pageTitle = computed(() => t('views.topic.topicManage'))
  const loading = ref(false)
  const keyword = ref('')
  const statusFilter = ref<string | undefined>(undefined)
  const rows = ref<EditableTopic[]>([])
  const selectedKeys = ref<number[]>([])
  const statusFilterOptions = computed(() => [
    { label: t('views.topic.alreadyAudit'), value: '1' },
    { label: t('views.topic.unAudit'), value: '0' },
  ])

  const pager = reactive({
    page: 1,
    limit: 20,
    total: 0,
  })

  const columns = computed(() => [
    { title: 'ID', dataIndex: 'topic_id', key: 'topic_id', width: 72 },
    { title: t('views.common.name'), key: 'topic_name', width: 220 },
    { title: t('views.topic.popularity'), dataIndex: 'topic_hits', key: 'topic_hits', width: 80 },
    { title: t('views.topic.k108db1'), dataIndex: 'topic_score', key: 'topic_score', width: 72 },
    { title: t('views.topic.recommend'), key: 'topic_level', width: 72 },
    { title: t('views.topic.k9c5c5c'), key: 'ismake', width: 72 },
    { title: t('views.topic.updateTime'), key: 'topic_time', width: 160 },
    { title: t('views.common.action'), key: 'action', width: 120, fixed: 'right' as const },
  ])

  const pagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.limit,
    total: pager.total,
    showSizeChanger: true,
    showTotal: (total) => t('views.topic.totalCount', { count: total }),
  }))

  const rowSelection = computed(() => ({
    selectedRowKeys: selectedKeys.value,
    onChange: (keys: (string | number)[]) => {
      selectedKeys.value = keys.map((k) => Number(k))
    },
  }))

  function formatTime(ts?: number) {
    if (!ts) return '-'
    const d = new Date(ts * 1000)
    const pad = (n: number) => String(n).padStart(2, '0')
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}`
  }

  function normalizeRow(row: TopicRow): EditableTopic {
    return {
      ...row,
      topic_name: String(row.topic_name || ''),
      topic_status: Number(row.topic_status ?? 1),
      topic_level: Number(row.topic_level ?? 0),
      topic_sort: Number(row.topic_sort ?? 0),
      topic_hits: Number(row.topic_hits ?? 0),
      topic_hits_month: Number(row.topic_hits_month ?? 0),
      topic_hits_week: Number(row.topic_hits_week ?? 0),
      topic_hits_day: Number(row.topic_hits_day ?? 0),
      topic_score: Number(row.topic_score ?? 0),
      topic_score_all: Number(row.topic_score_all ?? 0),
      topic_score_num: Number(row.topic_score_num ?? 0),
      topic_up: Number(row.topic_up ?? 0),
      topic_down: Number(row.topic_down ?? 0),
    }
  }

  async function load() {
    loading.value = true
    try {
      const data = await fetchTopicList({
        page: pager.page,
        limit: pager.limit,
        wd: keyword.value.trim(),
        status: statusFilter.value,
      })
      rows.value = (data.list || []).map(normalizeRow)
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

  function search() {
    pager.page = 1
    load()
  }

  /** 清空筛选控件（清空后 `search()` 会以空参数重新拉列表） */
  function reset() {
    keyword.value = ''
    statusFilter.value = undefined
    search()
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
      title: t('views.topic.confirmDeleteSelectedTopic'),
      okType: 'danger',
      onOk: async () => {
        await deleteTopics(ids)
        message.success(t('views.common.deleteSuccess'))
        await load()
      },
    })
  }

  function removeOne(record: EditableTopic) {
    Modal.confirm({
      title: t('views.topic.confirmDeleteOne', { name: record.topic_name }),
      okType: 'danger',
      onOk: async () => {
        await deleteTopics([record.topic_id])
        message.success(t('views.common.deleteSuccess'))
        await load()
      },
    })
  }

  async function batchLevel(level: number) {
    const ids = [...selectedKeys.value]
    if (!ids.length) return
    try {
      await patchTopicField(ids, 'topic_level', level)
      message.success(t('views.topic.kbfa19f'))
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
    }
  }

  async function batchStatus(status: '0' | '1') {
    const ids = [...selectedKeys.value]
    if (!ids.length) return
    try {
      await patchTopicField(ids, 'topic_status', status)
      message.success(status === '1' ? t('views.topic.alreadyAudit') : t('views.topic.alreadyCancelAudit'))
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
    }
  }

  function goCreate() {
    router.push(`${topicRouteBase(route.meta?.moduleKey)}/topic/info`)
  }

  function goEdit(record: EditableTopic) {
    router.push({
      path: `${topicRouteBase(route.meta?.moduleKey)}/topic/info`,
      query: { id: String(record.topic_id) },
    })
  }

  onMounted(load)
</script>

<style lang="less" scoped>
  .mac-topic__toolbar {
    margin-bottom: 12px;
  }

  .mac-topic__danger {
    color: #ff4d4f;
  }
</style>
