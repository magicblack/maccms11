<template>
  <MacPageShell :title="$t('views.ai_task.pageTitle')" :loading="loading" :show-footer="false">
    <a-row :gutter="12" class="mac-ai-task__stats" data-testid="ai-task-stats">
      <a-col v-for="card in statCards" :key="card.key" :xs="12" :md="6">
        <a-card size="small">
          <a-statistic :title="card.label" :value="card.value" :value-style="card.style" :data-testid="`ai-task-stat-${card.key}`" />
        </a-card>
      </a-col>
    </a-row>

    <div class="mac-ai-task__toolbar mac-flex-wrap">
      <a-select
        v-model:value="status"
        allow-clear
        :placeholder="$t('views.common.status')"
        style="width: 140px"
        :options="statusOptions"
        data-testid="ai-task-filter-status"
        @change="search"
      />
      <a-button data-testid="ai-task-refresh" @click="load">{{ $t('views.ai_task.refresh') }}</a-button>
      <a-button type="primary" data-testid="ai-task-generate" @click="generateOpen = true">{{ $t('views.ai_task.generate') }}</a-button>
      <a-button danger :disabled="!selectedKeys.length" data-testid="ai-task-batch-delete" @click="confirmDelete(selectedKeys)">
        {{ $t('views.ai_task.batchDelete') }}（{{ selectedKeys.length }}）
      </a-button>
    </div>

    <a-table
      data-testid="ai-task-table"
      :columns="columns"
      :data-source="rows"
      :pagination="pagination"
      :row-selection="rowSelection"
      row-key="id"
      size="small"
      :scroll="{ x: 1000 }"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'content'">
          <template v-if="record.content">
            <div class="mac-ai-task__name" :title="record.content.name || ''">{{ record.content.name || '—' }}</div>
            <div class="mac-ai-task__sub">{{ midLabel(record.content.mid) }} · ID:{{ record.content.rid }}</div>
          </template>
          <span v-else class="mac-ai-task__sub">—</span>
        </template>
        <template v-else-if="column.key === 'kind'">{{ kindLabel(record.kind) }}</template>
        <template v-else-if="column.key === 'model'">
          <span class="mac-ai-task__sub">{{ record.driver }} / {{ record.model }}</span>
        </template>
        <template v-else-if="column.key === 'status'">
          <a-tooltip :title="record.status === 'failed' ? record.error : undefined">
            <a-tag :color="statusColor(record.status)" :data-testid="`ai-task-status-${record.id}`">{{ stateLabel(record as AiTaskBoardItem) }}</a-tag>
          </a-tooltip>
        </template>
        <template v-else-if="column.key === 'created_at'">{{ formatTime(record.created_at) }}</template>
        <template v-else-if="column.key === 'action'">
          <a-space size="small">
            <a data-testid="ai-task-view" @click="openDetail(record.id)">{{ $t('views.ai_task.view') }}</a>
            <a class="mac-ai-task__danger" data-testid="ai-task-delete" @click="confirmDelete([record.id])">{{ $t('views.common.delete') }}</a>
          </a-space>
        </template>
      </template>
    </a-table>

    <a-drawer v-model:open="detailOpen" :title="$t('views.ai_task.detailTitle')" :width="640" destroy-on-close data-testid="ai-task-drawer">
      <a-spin :spinning="detailLoading">
        <template v-if="detail">
          <a-descriptions :column="1" size="small" bordered>
            <a-descriptions-item label="ID">{{ detail.id }}</a-descriptions-item>
            <a-descriptions-item :label="$t('views.ai_task.content')">
              <template v-if="detail.content">{{ detail.content.name || '—' }}（{{ midLabel(detail.content.mid) }} · ID:{{ detail.content.rid }}）</template>
              <template v-else>—</template>
            </a-descriptions-item>
            <a-descriptions-item :label="$t('views.ai_task.kind')">{{ kindLabel(detail.kind) }}</a-descriptions-item>
            <a-descriptions-item :label="$t('views.ai_task.model')">{{ detail.driver }} / {{ detail.model }}</a-descriptions-item>
            <a-descriptions-item :label="$t('views.common.status')">
              <a-tag :color="statusColor(detail.status)">{{ stateLabel(detail) }}</a-tag>
            </a-descriptions-item>
            <a-descriptions-item v-if="detail.error" :label="$t('views.ai_task.error')">
              <span class="mac-ai-task__err">{{ detail.error }}</span>
            </a-descriptions-item>
            <a-descriptions-item :label="$t('views.ai_task.tokens')">{{ detail.output_tokens ?? '—' }}</a-descriptions-item>
            <a-descriptions-item :label="$t('views.ai_task.createdAt')">{{ formatTime(detail.created_at) }}</a-descriptions-item>
            <a-descriptions-item :label="$t('views.ai_task.updatedAt')">{{ formatTime(detail.updated_at) }}</a-descriptions-item>
          </a-descriptions>

          <h4 class="mac-ai-task__out-title">{{ $t('views.ai_task.output') }}</h4>
          <a-descriptions v-if="outputEntries" :column="1" size="small" bordered data-testid="ai-task-output">
            <a-descriptions-item v-for="[k, v] in outputEntries" :key="k" :label="k">
              <span class="mac-ai-task__value">{{ formatValue(v) }}</span>
            </a-descriptions-item>
          </a-descriptions>
          <pre v-else-if="typeof detail.output === 'string'" class="mac-ai-task__pre" data-testid="ai-task-output">{{ detail.output }}</pre>
          <a-empty v-else :description="$t('views.ai_task.noOutput')" />
        </template>
      </a-spin>
    </a-drawer>

    <!-- ：v10 插件后台首页右上角「生成内容」进入手工生成页；v11 按菜单约定收进抽屉 -->
    <AiGenerateDrawer v-model:open="generateOpen" @generated="load" />
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, ref } from 'vue'
  import { Modal, message } from 'ant-design-vue'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import AiGenerateDrawer from './AiGenerateDrawer.vue'
  import {
    AI_TASK_PAGE_SIZE,
    AI_TASK_STATUSES,
    deleteAiTask,
    deleteAiTasks,
    fetchAiTaskDetail,
    fetchAiTaskPage,
    type AiTaskBoardDetail,
    type AiTaskBoardItem,
    type AiTaskBoardStats,
    type AiTaskStatus,
  } from '@/api/aiTask'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'AiTaskIndexPage' })

  const MID_KEYS: Record<number, string> = { 1: 'views.ai_task.midVod', 2: 'views.ai_task.midArt', 3: 'views.ai_task.midTopic', 12: 'views.ai_task.midManga' }
  const KIND_KEYS: Record<string, string> = {
    video: 'views.ai_task.midVod',
    article: 'views.ai_task.midArt',
    topic: 'views.ai_task.midTopic',
    summary: 'views.ai_task.kindSummary',
    tag: 'views.ai_task.kindTag',
    seo_title: 'views.ai_task.kindSeoTitle',
    seo_description: 'views.ai_task.kindSeoDescription',
    type_id: 'views.ai_task.kindTypeId',
  }
  const STATE_KEYS: Record<string, string> = {
    queued: 'views.ai_task.stateQueued',
    processing: 'views.ai_task.stateProcessing',
    done: 'views.ai_task.statusDone',
    failed: 'views.ai_task.statusFailed',
  }
  const STATUS_KEYS: Record<AiTaskStatus, string> = {
    pending: 'views.ai_task.statusPending',
    done: 'views.ai_task.statusDone',
    failed: 'views.ai_task.statusFailed',
  }

  const midLabel = (mid: number) => (MID_KEYS[mid] ? t(MID_KEYS[mid]) : String(mid))
  const kindLabel = (kind: string | null | undefined) => (!kind ? '—' : KIND_KEYS[kind] ? t(KIND_KEYS[kind]) : kind)
  const stateLabel = (row: { state: string }) => (STATE_KEYS[row.state] ? t(STATE_KEYS[row.state]) : row.state)
  const statusColor = (s: string) => ({ pending: 'blue', done: 'green', failed: 'red' })[s] || 'default'

  const loading = ref(false)
  const rows = ref<AiTaskBoardItem[]>([])
  const stats = ref<AiTaskBoardStats>({ total: 0, done: 0, pending: 0, failed: 0 })
  const total = ref(0)
  const page = ref(1)
  const status = ref<AiTaskStatus | undefined>(undefined)
  const selectedKeys = ref<number[]>([])
  const generateOpen = ref(false)

  const statusOptions = computed(() => AI_TASK_STATUSES.map((s) => ({ label: t(STATUS_KEYS[s]), value: s })))
  const statCards = computed(() => [
    { key: 'total', label: t('views.ai_task.statTotal'), value: stats.value.total, style: {} },
    { key: 'done', label: t('views.ai_task.statusDone'), value: stats.value.done, style: { color: '#52c41a' } },
    { key: 'pending', label: t('views.ai_task.statusPending'), value: stats.value.pending, style: { color: '#1677ff' } },
    { key: 'failed', label: t('views.ai_task.statusFailed'), value: stats.value.failed, style: { color: '#ff4d4f' } },
  ])

  const columns = computed(() => [
    { title: 'ID', dataIndex: 'id', key: 'id', width: 72 },
    { title: t('views.ai_task.content'), key: 'content', width: 240 },
    { title: t('views.ai_task.kind'), key: 'kind', width: 110 },
    { title: t('views.ai_task.model'), key: 'model', width: 220 },
    { title: t('views.common.status'), key: 'status', width: 100 },
    { title: t('views.ai_task.createdAt'), key: 'created_at', width: 160 },
    { title: t('views.common.action'), key: 'action', width: 110, fixed: 'right' as const },
  ])

  const pagination = computed<TablePaginationConfig>(() => ({
    current: page.value,
    pageSize: AI_TASK_PAGE_SIZE,
    total: total.value,
    showSizeChanger: false,
    showTotal: (n) => t('views.ai_task.total', { n }),
  }))

  const rowSelection = computed(() => ({
    selectedRowKeys: selectedKeys.value,
    onChange: (keys: (string | number)[]) => {
      selectedKeys.value = keys as number[]
    },
  }))

  async function load() {
    loading.value = true
    try {
      const res = await fetchAiTaskPage({ status: status.value, page: page.value })
      rows.value = res.list
      stats.value = res.stats
      total.value = res.total
      selectedKeys.value = []
    } finally {
      loading.value = false
    }
  }

  function search() {
    page.value = 1
    load().catch(() => undefined)
  }

  function onTableChange(p: TablePaginationConfig) {
    page.value = p.current || 1
    load().catch(() => undefined)
  }

  function confirmDelete(ids: number[]) {
    if (!ids.length) return
    Modal.confirm({
      title: t('views.ai_task.deleteConfirmTitle'),
      content: t('views.ai_task.deleteConfirm', { n: ids.length }),
      okType: 'danger',
      onOk: async () => {
        const res = ids.length === 1 ? await deleteAiTask(ids[0]) : await deleteAiTasks(ids)
        message.success(t('views.ai_task.deleted', { n: res.deleted, s: res.suggestions_deleted }))
        if (rows.value.length <= res.deleted && page.value > 1) page.value -= 1
        await load()
      },
    })
  }

  const detailOpen = ref(false)
  const detailLoading = ref(false)
  const detail = ref<AiTaskBoardDetail | null>(null)
  const outputEntries = computed(() => {
    const out = detail.value?.output
    return out && typeof out === 'object' ? Object.entries(out as Record<string, unknown>) : null
  })

  async function openDetail(id: number) {
    detail.value = null
    detailOpen.value = true
    detailLoading.value = true
    try {
      detail.value = await fetchAiTaskDetail(id)
    } finally {
      detailLoading.value = false
    }
  }

  function formatValue(v: unknown): string {
    if (Array.isArray(v)) return v.join('、')
    if (v !== null && typeof v === 'object') return JSON.stringify(v, null, 2)
    return v === null || v === undefined || v === '' ? '—' : String(v)
  }

  function formatTime(raw: string | null | undefined) {
    return raw ? String(raw).replace('T', ' ').slice(0, 19) : '—'
  }

  onMounted(() => {
    load().catch(() => undefined)
  })
</script>

<style lang="less" scoped>
  .mac-ai-task__stats {
    margin-bottom: 12px;
  }

  .mac-ai-task__toolbar {
    gap: 8px;
    margin-bottom: 12px;
  }

  .mac-ai-task__name {
    max-width: 220px;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  .mac-ai-task__sub {
    color: rgb(0 0 0 / 45%);
    font-size: 12px;
  }

  .mac-ai-task__danger,
  .mac-ai-task__err {
    color: #ff4d4f;
  }

  .mac-ai-task__out-title {
    margin: 16px 0 8px;
  }

  .mac-ai-task__value {
    white-space: pre-wrap;
    word-break: break-word;
  }

  .mac-ai-task__pre {
    max-height: 360px;
    padding: 8px;
    overflow: auto;
    background: rgb(0 0 0 / 4%);
    white-space: pre-wrap;
    word-break: break-word;
  }
</style>
