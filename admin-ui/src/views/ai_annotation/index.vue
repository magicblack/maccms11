<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <div class="mac-ai__toolbar">
      <div class="mac-flex-wrap">
        <a-select v-model:value="filters.mid" style="width: 110px" :options="midOptions" data-testid="ai-filter-mid" />
        <a-select v-model:value="filters.type" allow-clear :placeholder="$t('views.ai_annotation.fieldType')" style="width: 150px" :options="typeOptions" data-testid="ai-filter-type" />
        <a-select v-model:value="filters.status" :placeholder="$t('views.common.status')" style="width: 140px" :options="statusOptions" data-testid="ai-filter-status" />
        <a-input v-model:value="filters.rid" allow-clear :placeholder="$t('views.ai_annotation.contentId')" style="width: 140px" data-testid="ai-filter-rid" @press-enter="search" />
        <a-button type="primary" data-testid="ai-search-btn" @click="search">{{ $t('views.common.search') }}</a-button>
        <a-button data-testid="ai-reset-btn" @click="reset">{{ $t('views.common.reset') }}</a-button>
      </div>

      <div class="mac-flex-wrap mac-ai__actions">
        <a-button data-testid="ai-generate-btn" @click="openEnqueue">{{ $t('views.ai_annotation.batchGenerate') }}</a-button>
        <a-button
          type="primary"
          data-testid="ai-batch-accept-btn"
          :disabled="!selectedKeys.length"
          @click="confirmBatchAccept"
        >
          {{ $t('views.ai_annotation.batchAccept') }}（{{ selectedKeys.length }}）
        </a-button>
      </div>
    </div>

    <a-alert
      v-if="!config.enabled"
      class="mac-ai__banner"
      type="warning"
      show-icon
      :message="$t('views.ai_annotation.disabledTip')"
      data-testid="ai-disabled-tip"
    />

    <a-table
      data-testid="ai-table"
      :columns="columns"
      :data-source="rows"
      :pagination="pagination"
      :row-selection="rowSelection"
      row-key="id"
      size="small"
      :scroll="{ x: 1200 }"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'content'">
          <div>{{ midLabel(record.mid) }}</div>
          <div class="mac-ai__sub">#{{ record.rid }}</div>
        </template>
        <template v-else-if="column.key === 'type'">{{ typeLabel(record.type) }}</template>
        <template v-else-if="column.key === 'original_value'">
          <div class="mac-ai__value">{{ record.original_value || '—' }}</div>
        </template>
        <template v-else-if="column.key === 'suggested_value'">
          <div v-if="record.generation_error" class="mac-ai__err">{{ record.generation_error }}</div>
          <div v-else-if="record.suggested_value" class="mac-ai__value">{{ record.suggested_value }}</div>
          <span v-else class="mac-ai__pending">{{ $t('views.ai_annotation.pendingGenerate') }}</span>
        </template>
        <template v-else-if="column.key === 'confidence'">{{ formatConfidence(record.confidence) }}</template>
        <template v-else-if="column.key === 'status'">
          <a-tag :color="statusColor(record.status)">{{ statusLabel(record.status) }}</a-tag>
        </template>
        <template v-else-if="column.key === 'processed_at'">{{ formatTime(actionTime(record as AiSuggestion)) }}</template>
        <template v-else-if="column.key === 'action'">
          <a-space size="small">
            <template v-if="record.status === 'pending'">
              <a v-if="record.generation_error" data-testid="ai-regenerate-link" @click="regenerate(record as AiSuggestion)">{{ $t('views.ai_annotation.regenerate') }}</a>
              <a v-else data-testid="ai-accept-link" @click="accept(record as AiSuggestion)">{{ $t('views.ai_annotation.k6cffff') }}</a>
              <a class="mac-ai__danger" data-testid="ai-reject-link" @click="reject(record as AiSuggestion)">{{ $t('views.ai_annotation.k7173f8') }}</a>
            </template>
            <a v-else-if="canRevoke(record as AiSuggestion)" data-testid="ai-revoke-link" @click="revoke(record as AiSuggestion)">{{ $t('views.ai_annotation.revoke') }}</a>
          </a-space>
        </template>
      </template>
    </a-table>

    <!-- 批量生成（v10 AiAnnotation::generate）：内容 id 留空时服务端按 v10 pickPending 自动挑选 -->
    <a-modal
      v-model:open="enqueueOpen"
      :title="$t('views.ai_annotation.batchGenerate')"
      :confirm-loading="enqueueLoading"
      destroy-on-close
      @ok="submitEnqueue"
    >
      <a-form layout="vertical" data-testid="ai-enqueue-form">
        <a-form-item :label="$t('views.ai_annotation.contentKind')">
          <a-select v-model:value="enqueueModel.mid" :options="midOptions" data-testid="ai-enqueue-mid" />
        </a-form-item>
        <a-form-item :label="$t('views.ai_annotation.fieldType')" required>
          <a-select v-model:value="enqueueModel.types" mode="multiple" :options="typeOptions" data-testid="ai-enqueue-type" />
        </a-form-item>
        <a-form-item :label="$t('views.ai_annotation.contentId')">
          <a-textarea
            v-model:value="enqueueModel.rids"
            :rows="3"
            :placeholder="$t('views.ai_annotation.ridsPlaceholder')"
            data-testid="ai-enqueue-rids"
          />
        </a-form-item>
        <div class="mac-ai__hint">{{ $t('views.ai_annotation.batchSizeHint', { n: config.batch_size }) }}</div>
        <div class="mac-ai__hint" data-testid="ai-enqueue-auto-hint">{{ $t('views.ai_annotation.autoPickHint', { n: config.batch_size }) }}</div>
      </a-form>
    </a-modal>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import { Modal, message } from 'ant-design-vue'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import {
    AI_SUGGESTION_DEFAULT_GENERATE_TYPES,
    AI_SUGGESTION_MIDS,
    AI_SUGGESTION_STATUSES,
    AI_SUGGESTION_TYPES,
    acceptAiSuggestion,
    batchAcceptAiSuggestions,
    fetchAiSuggestionList,
    generateAiSuggestions,
    regenerateAiSuggestion,
    rejectAiSuggestion,
    revokeAiSuggestion,
    type AiSuggestion,
    type AiSuggestionType,
  } from '@/api/aiSuggestion'
  import { fetchAiContentConfig } from '@/api/aiContentConfig'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'AiAnnotationIndexPage' })

  const MID_LABEL_KEYS: Record<number, string> = {
    1: 'views.ai_annotation.video',
    2: 'views.ai_annotation.article',
    12: 'views.ai_annotation.manga',
  }
  const TYPE_LABEL_KEYS: Record<string, string> = {
    tag: 'views.ai_annotation.typeTag',
    summary: 'views.ai_annotation.typeSummary',
    type_id: 'views.ai_annotation.typeTypeId',
    seo_title: 'views.ai_annotation.typeSeoTitle',
    seo_description: 'views.ai_annotation.typeSeoDescription',
  }
  const STATUS_LABEL_KEYS: Record<string, string> = {
    pending: 'views.ai_annotation.k4a8a50',
    accepted: 'views.ai_annotation.k5dadca',
    rejected: 'views.ai_annotation.k81233d',
    reverted: 'views.ai_annotation.reverted',
    all: 'views.ai_annotation.statusAll',
  }
  const midLabel = (v: number) => (MID_LABEL_KEYS[v] ? t(MID_LABEL_KEYS[v]) : String(v))
  const typeLabel = (v: string) => (TYPE_LABEL_KEYS[v] ? t(TYPE_LABEL_KEYS[v]) : v)
  const statusLabel = (v: string) => (STATUS_LABEL_KEYS[v] ? t(STATUS_LABEL_KEYS[v]) : v)
  const statusColor = (v: string) =>
    ({ pending: 'blue', accepted: 'green', rejected: 'red', reverted: 'default' })[v] || 'default'

  const pageTitle = computed(() => t('views.ai_annotation.k651c36'))
  const loading = ref(false)
  const rows = ref<AiSuggestion[]>([])
  const selectedKeys = ref<number[]>([])
  const filters = reactive({
    mid: 1,
    type: undefined as string | undefined,
    // v10 列表默认只看待采纳（服务端不传 status 同样按 pending）
    status: 'pending' as string,
    rid: '',
  })
  const pager = reactive({ page: 1, limit: 20, total: 0 })

  /** 运行参数：`batch_size` 是入队上限，`revoke_window_minutes` 决定「撤销」入口是否出现 */
  const config = ref({ enabled: true, batch_size: 20, revoke_window_minutes: 60 })

  const midOptions = computed(() => AI_SUGGESTION_MIDS.map((m) => ({ label: midLabel(m), value: m })))
  const typeOptions = computed(() => AI_SUGGESTION_TYPES.map((v) => ({ label: typeLabel(v), value: v })))
  const statusOptions = computed(() => AI_SUGGESTION_STATUSES.map((v) => ({ label: statusLabel(v), value: v })))

  const columns = computed(() => [
    { title: 'ID', dataIndex: 'id', key: 'id', width: 72 },
    { title: t('views.ai_annotation.contentId'), key: 'content', width: 120 },
    { title: t('views.ai_annotation.fieldType'), key: 'type', width: 110 },
    { title: t('views.ai_annotation.currentValue'), key: 'original_value', width: 280 },
    { title: t('views.ai_annotation.k70c3a9'), key: 'suggested_value', width: 280 },
    { title: t('views.ai_annotation.confidence'), key: 'confidence', width: 90 },
    { title: t('views.common.status'), key: 'status', width: 100 },
    { title: t('views.ai_annotation.processingTime'), key: 'processed_at', width: 160 },
    { title: t('views.common.action'), key: 'action', width: 130, fixed: 'right' as const },
  ])

  const pagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.limit,
    total: pager.total,
    showSizeChanger: true,
    showTotal: (n) => t('views.ai_annotation.total', { n }),
  }))

  /** 只有「已产出建议的待采纳行」能进批量采纳：排队中或已处理的都不给勾 */
  const rowSelection = computed(() => ({
    selectedRowKeys: selectedKeys.value,
    onChange: (keys: (string | number)[]) => {
      selectedKeys.value = keys as number[]
    },
    getCheckboxProps: (record: AiSuggestion) => ({
      disabled: !(record.status === 'pending' && !!record.suggested_value),
    }),
  }))

  function formatTime(raw: string | null | undefined) {
    return raw ? String(raw).replace('T', ' ').slice(0, 19) : '—'
  }

  /** 置信度 0..1，只有分类建议与 v10 迁入的建议有值 */
  function formatConfidence(v: number | null | undefined) {
    return typeof v === 'number' ? `${Math.round(v * 100)}%` : '—'
  }

  function actionTime(record: AiSuggestion) {
    return record.reverted_at || record.processed_at || record.updated_at || null
  }

  /** 撤销必须落在窗口内（服务端也会判，这里只是别把过期入口摆出来） */
  function canRevoke(record: AiSuggestion) {
    if (record.status !== 'accepted' || !record.processed_at) return false
    const done = new Date(String(record.processed_at).replace(' ', 'T')).getTime()
    if (Number.isNaN(done)) return false
    return Date.now() - done <= config.value.revoke_window_minutes * 60000
  }

  async function loadConfig() {
    try {
      config.value = await fetchAiContentConfig()
    } catch {
      // 配置读不到不阻断队列页：用默认值（20 / 60）继续
    }
  }

  async function load() {
    loading.value = true
    try {
      const data = await fetchAiSuggestionList({
        page: pager.page,
        limit: pager.limit,
        mid: filters.mid,
        type: filters.type,
        status: filters.status,
        rid: filters.rid,
      })
      rows.value = data.list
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

  function reset() {
    filters.type = undefined
    filters.status = 'pending'
    filters.rid = ''
    search()
  }

  function onTableChange(p: TablePaginationConfig) {
    pager.page = p.current || 1
    pager.limit = p.pageSize || 20
    load()
  }

  /* 入队 */
  const enqueueOpen = ref(false)
  const enqueueLoading = ref(false)
  const enqueueModel = reactive({ mid: 1, types: [...AI_SUGGESTION_DEFAULT_GENERATE_TYPES] as AiSuggestionType[], rids: '' })

  function openEnqueue() {
    enqueueModel.mid = filters.mid
    enqueueModel.types = filters.type ? [filters.type as AiSuggestionType] : [...AI_SUGGESTION_DEFAULT_GENERATE_TYPES]
    enqueueModel.rids = filters.rid || ''
    enqueueOpen.value = true
  }

  function parseRids(raw: string) {
    return Array.from(
      new Set(
        raw
          .split(/[\s,，、]+/)
          .map((s) => Number(s.trim()))
          .filter((n) => Number.isFinite(n) && n > 0),
      ),
    )
  }

  async function submitEnqueue() {
    const rids = parseRids(enqueueModel.rids)
    if (!enqueueModel.types.length) {
      message.warning(t('views.ai_annotation.typesRequired'))
      return
    }
    if (rids.length > config.value.batch_size) {
      message.warning(t('views.ai_annotation.exceedBatchSize', { n: config.value.batch_size }))
      return
    }
    enqueueLoading.value = true
    try {
      const res = await generateAiSuggestions({ mid: enqueueModel.mid, types: enqueueModel.types, rids })
      enqueueOpen.value = false
      const skipped = res.skipped?.length ?? 0
      message.success(t('views.ai_annotation.enqueueDone', { ok: res.enqueued?.length ?? 0, skip: skipped }))
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.ai_annotation.generateFailed'))
    } finally {
      enqueueLoading.value = false
    }
  }

  /* 单条处理 */
  async function accept(record: AiSuggestion) {
    try {
      await acceptAiSuggestion(record.id)
      message.success(t('views.ai_annotation.ke4a6e2'))
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.ai_annotation.acceptFailed'))
    } finally {
      await load()
    }
  }

  async function regenerate(record: AiSuggestion) {
    try {
      await regenerateAiSuggestion(record.id)
      message.success(t('views.ai_annotation.regenerateDone'))
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.ai_annotation.generateFailed'))
    } finally {
      await load()
    }
  }

  async function reject(record: AiSuggestion) {
    try {
      await rejectAiSuggestion(record.id)
      message.success(t('views.ai_annotation.rejectDone'))
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
    } finally {
      await load()
    }
  }

  async function revoke(record: AiSuggestion) {
    try {
      await revokeAiSuggestion(record.id)
      message.success(t('views.ai_annotation.revokeDone'))
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
    } finally {
      await load()
    }
  }

  /* 批量采纳：令牌绑定这批建议当前内容，失配整批不改 → 必须重新拉列表再确认 */
  function confirmBatchAccept() {
    const picked = rows.value.filter((r) => selectedKeys.value.includes(r.id))
    Modal.confirm({
      title: t('views.ai_annotation.confirmBatchAccept', { n: picked.length }),
      content: t('views.ai_annotation.confirmBatchAcceptHint'),
      onOk: async () => {
        try {
          const res = await batchAcceptAiSuggestions(picked.map((r) => ({ id: r.id, confirmToken: r.confirm_token })))
          const failed = res.failed?.length ?? 0
          if (failed) {
            message.warning(t('views.ai_annotation.batchAcceptPartial', { ok: res.accepted?.length ?? 0, fail: failed }))
          } else {
            message.success(t('views.ai_annotation.batchAcceptDone', { n: res.accepted?.length ?? 0 }))
          }
        } catch (e) {
          // 409 令牌失配：整批未落库，重新拉列表让用户基于新内容再确认
          message.error(e instanceof Error ? e.message : t('views.ai_annotation.batchAcceptFailed'))
        } finally {
          await load()
        }
      },
    })
  }

  onMounted(async () => {
    await loadConfig()
    await load()
  })
</script>

<style lang="less" scoped>
  .mac-ai__toolbar {
    margin-bottom: 12px;
  }

  .mac-ai__actions {
    margin-top: 8px;
  }

  .mac-ai__banner {
    margin-bottom: 12px;
  }

  .mac-ai__sub,
  .mac-ai__pending,
  .mac-ai__hint {
    color: rgb(0 0 0 / 45%);
    font-size: 12px;
  }

  .mac-ai__value {
    display: -webkit-box;
    overflow: hidden;
    -webkit-line-clamp: 3;
    -webkit-box-orient: vertical;
    word-break: break-all;
  }

  .mac-ai__err,
  .mac-ai__danger {
    color: #ff4d4f;
  }
</style>
