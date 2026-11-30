<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <div class="mac-flex-wrap mac-aifeedback__filters">
      <a-select
        v-model:value="filters.kind"
        allow-clear
        :placeholder="$t('views.ai_feedback.kind')"
        style="width: 140px"
        :options="kindOptions"
        data-testid="aifeedback-filter-kind"
        @change="search"
      />
      <a-select
        v-model:value="filters.rating"
        allow-clear
        :placeholder="$t('views.ai_feedback.rating')"
        style="width: 120px"
        :options="ratingOptions"
        data-testid="aifeedback-filter-rating"
        @change="search"
      />
      <a-input
        v-model:value="filters.response_id"
        allow-clear
        :placeholder="$t('views.ai_feedback.responseId')"
        style="width: 280px"
        data-testid="aifeedback-filter-response"
        @press-enter="search"
      />
      <a-button type="primary" data-testid="aifeedback-search-btn" @click="search">{{ $t('views.common.search') }}</a-button>
    </div>

    <a-table
      data-testid="aifeedback-table"
      :columns="columns"
      :data-source="rows"
      :pagination="pagination"
      row-key="id"
      size="small"
      :scroll="{ x: 1100 }"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'kind'">
          <a-tag :color="record.kind === 'bug_report' ? 'red' : 'blue'">
            {{ record.kind === 'bug_report' ? $t('views.ai_feedback.bugReport') : $t('views.ai_feedback.feedback') }}
          </a-tag>
        </template>
        <template v-else-if="column.key === 'rating'">
          <span v-if="record.rating === 'up'">{{ $t('views.ai_feedback.up') }}</span>
          <span v-else-if="record.rating === 'down'">{{ $t('views.ai_feedback.down') }}</span>
          <span v-else>—</span>
        </template>
        <template v-else-if="column.key === 'user'">
          {{ record.user_id > 0 ? record.user_id : $t('views.ai_feedback.guest') }}
        </template>
        <template v-else-if="column.key === 'detail'">
          <code v-if="Object.keys(record.detail || {}).length">{{ JSON.stringify(record.detail) }}</code>
          <span v-else>—</span>
        </template>
        <template v-else-if="column.key === 'updated_at'">
          {{ formatTime(record.updated_at) }}
        </template>
      </template>
    </a-table>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import { message } from 'ant-design-vue'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import dayjs from 'dayjs'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import { fetchAiFeedbackList, type AiFeedbackKind, type AiFeedbackRating, type AiFeedbackRow } from '@/api/aiFeedback'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'AiFeedbackIndexPage' })

  const pageTitle = computed(() => t('views.ai_feedback.title'))
  const loading = ref(false)
  const rows = ref<AiFeedbackRow[]>([])

  const filters = reactive({
    kind: undefined as AiFeedbackKind | undefined,
    rating: undefined as AiFeedbackRating | undefined,
    response_id: '',
  })

  const kindOptions = computed(() => [
    { label: t('views.ai_feedback.feedback'), value: 'feedback' },
    { label: t('views.ai_feedback.bugReport'), value: 'bug_report' },
  ])
  const ratingOptions = computed(() => [
    { label: t('views.ai_feedback.up'), value: 'up' },
    { label: t('views.ai_feedback.down'), value: 'down' },
  ])

  const pager = reactive({ page: 1, limit: 20, total: 0 })

  const columns = computed(() => [
    { title: 'ID', dataIndex: 'id', key: 'id', width: 72 },
    { title: t('views.ai_feedback.kind'), key: 'kind', width: 100 },
    { title: t('views.ai_feedback.rating'), key: 'rating', width: 80 },
    { title: t('views.ai_feedback.reason'), dataIndex: 'reason', key: 'reason', width: 220, ellipsis: true },
    { title: t('views.ai_feedback.answer'), dataIndex: 'answer', key: 'answer', width: 260, ellipsis: true },
    { title: t('views.ai_feedback.detail'), key: 'detail', width: 180, ellipsis: true },
    { title: t('views.ai_feedback.user'), key: 'user', width: 90 },
    { title: t('views.ai_feedback.responseId'), dataIndex: 'response_id', key: 'response_id', width: 250 },
    { title: t('views.ai_feedback.updatedAt'), key: 'updated_at', width: 150 },
  ])

  const pagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.limit,
    total: pager.total,
    showSizeChanger: true,
    showTotal: (n) => t('views.ai_feedback.totalCount', { n }),
  }))

  function formatTime(value?: string | null) {
    if (!value) return '—'
    const d = dayjs(value)
    return d.isValid() ? d.format('YYYY-MM-DD HH:mm') : value
  }

  async function load() {
    loading.value = true
    try {
      const data = await fetchAiFeedbackList({
        page: pager.page,
        per_page: pager.limit,
        kind: filters.kind,
        rating: filters.rating,
        response_id: filters.response_id,
      })
      rows.value = data.items
      pager.total = data.total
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

  onMounted(() => load())
</script>

<style lang="less" scoped>
  .mac-aifeedback__filters {
    margin-bottom: 12px;
  }
</style>
