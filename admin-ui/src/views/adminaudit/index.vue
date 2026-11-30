<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <div class="mac-audit__toolbar">
      <div class="mac-flex-wrap">
        <a-input v-model:value="filters.keyword" allow-clear :placeholder="$t('views.adminaudit.keywordPlaceholder')" style="width: 220px" data-testid="adminaudit-filter-keyword" @press-enter="search" />
        <a-select v-model:value="filters.method" allow-clear :placeholder="$t('views.adminaudit.method')" style="width: 110px" :options="methodOptions" data-testid="adminaudit-filter-method" />
        <a-input v-model:value="filters.action" allow-clear :placeholder="$t('views.adminaudit.actionPlaceholder')" style="width: 200px" data-testid="adminaudit-filter-action" @press-enter="search" />
        <a-input v-model:value="filters.adminId" allow-clear :placeholder="$t('views.adminaudit.adminIdPlaceholder')" style="width: 180px" data-testid="adminaudit-filter-admin" @press-enter="search" />
        <a-select v-model:value="filters.success" allow-clear :placeholder="$t('views.adminaudit.result')" style="width: 110px" :options="resultOptions" data-testid="adminaudit-filter-result" />
        <span data-testid="adminaudit-filter-range"><a-range-picker v-model:value="filters.range" value-format="YYYY-MM-DD" :placeholder="[$t('views.adminaudit.from'), $t('views.adminaudit.to')]" @change="search" /></span>
        <a-button type="primary" data-testid="adminaudit-search-btn" @click="search">{{ $t('views.common.search') }}</a-button>
        <a-button data-testid="adminaudit-reset-btn" @click="reset">{{ $t('views.common.reset') }}</a-button>
      </div>
    </div>

    <a-table
      data-testid="adminaudit-table"
      :columns="columns"
      :data-source="rows" :pagination="pagination" row-key="id" size="small" :scroll="{ x: 1360 }" @change="onTableChange">
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'admin'">
          <div>{{ record.admin_username || '—' }}</div>
          <div class="mac-audit__sub">#{{ record.admin_id }}</div>
        </template>
        <template v-else-if="column.key === 'target'">{{ auditTargetLabel(record) || '—' }}</template>
        <template v-else-if="column.key === 'result'">
          <a-tag :color="record.success ? 'green' : 'red'">{{ record.success ? $t('views.adminaudit.success') : $t('views.adminaudit.failed') }}</a-tag>
          <div v-if="record.error_code" class="mac-audit__sub">{{ record.error_code }}</div>
        </template>
        <template v-else-if="column.key === 'request'">
          <div><a-tag v-if="record.method">{{ record.method }}</a-tag><span v-if="record.http_code" class="mac-audit__sub">{{ record.http_code }}</span></div>
          <div class="mac-audit__uri" :title="record.uri || ''">{{ record.uri || '—' }}</div>
        </template>
        <template v-else-if="column.key === 'created_at'">{{ formatTime(record.created_at) }}</template>
        <template v-else-if="column.key === 'action'">
          <a data-testid="adminaudit-detail-link" @click="openDetail(record as AdminAudit)">{{ $t('views.common.detail') }}</a>
        </template>
      </template>
    </a-table>

    <a-drawer v-model:open="drawerOpen" :title="$t('views.adminaudit.k3ffbfd')" width="560" destroy-on-close>
      <a-descriptions v-if="detail" bordered size="small" :column="1" data-testid="adminaudit-detail">
        <a-descriptions-item label="ID">{{ detail.id }}</a-descriptions-item>
        <a-descriptions-item :label="$t('views.adminaudit.admin')">
          [{{ detail.admin_id }}] {{ detail.admin_username }}
        </a-descriptions-item>
        <a-descriptions-item :label="$t('views.adminaudit.time')">{{ formatTime(detail.created_at) }}</a-descriptions-item>
        <a-descriptions-item :label="$t('views.adminaudit.opAction')">{{ detail.action }}</a-descriptions-item>
        <a-descriptions-item :label="$t('views.adminaudit.method')">{{ detail.method || '—' }}</a-descriptions-item>
        <a-descriptions-item :label="$t('views.adminaudit.uri')"><span class="mac-audit__break" data-testid="adminaudit-detail-uri">{{ detail.uri || '—' }}</span></a-descriptions-item>
        <a-descriptions-item :label="$t('views.adminaudit.httpCode')">{{ detail.http_code ?? '—' }}</a-descriptions-item>
        <a-descriptions-item :label="$t('views.adminaudit.target')">{{ auditTargetLabel(detail) || '—' }}</a-descriptions-item>
        <a-descriptions-item :label="$t('views.adminaudit.result')">
          {{ detail.success ? $t('views.adminaudit.success') : $t('views.adminaudit.failed') }}
          <span v-if="detail.error_code">（{{ detail.error_code }}）</span>
        </a-descriptions-item>
        <a-descriptions-item :label="$t('views.adminaudit.ipTruncated')">{{ detail.ip_truncated || '—' }}</a-descriptions-item>
        <a-descriptions-item :label="$t('views.adminaudit.uaCategory')">{{ uaCategoryLabel(detail.ua_category) }}</a-descriptions-item>
        <a-descriptions-item :label="$t('views.adminaudit.requestSummary')">
          <pre class="mac-audit__payload">{{ summaryText(detail.request_summary) }}</pre>
        </a-descriptions-item>
      </a-descriptions>
    </a-drawer>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import { message } from 'ant-design-vue'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import {
    ADMIN_AUDIT_METHODS,
    auditTargetLabel,
    fetchAdminAuditDetail,
    fetchAdminAuditList,
    type AdminAudit,
  } from '@/api/adminAudit'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'AdminauditIndexPage' })

  const pageTitle = computed(() => t('views.adminaudit.k0df848'))
  const loading = ref(false)
  const rows = ref<AdminAudit[]>([])
  const drawerOpen = ref(false)
  const detail = ref<AdminAudit | null>(null)
  const filters = reactive({
    keyword: '',
    method: undefined as string | undefined,
    action: '',
    adminId: '',
    success: undefined as string | undefined,
    range: undefined as [string, string] | undefined,
  })
  const pager = reactive({ page: 1, limit: 20, total: 0 })

  const methodOptions = ADMIN_AUDIT_METHODS.map((value) => ({ label: value, value }))

  const resultOptions = computed(() => [
    { label: t('views.adminaudit.success'), value: '1' },
    { label: t('views.adminaudit.failed'), value: '0' },
  ])

  const columns = computed(() => [
    { title: 'ID', dataIndex: 'id', key: 'id', width: 72 },
    { title: t('views.adminaudit.admin'), key: 'admin', width: 140 },
    { title: t('views.adminaudit.opAction'), dataIndex: 'action', key: 'opAction', width: 180 },
    { title: t('views.adminaudit.request'), key: 'request', width: 260 },
    { title: t('views.adminaudit.target'), key: 'target', width: 160 },
    { title: t('views.adminaudit.result'), key: 'result', width: 120 },
    { title: t('views.adminaudit.ipTruncated'), dataIndex: 'ip_truncated', key: 'ip_truncated', width: 130 },
    { title: t('views.adminaudit.time'), key: 'created_at', width: 160 },
    { title: t('views.common.action'), key: 'action', width: 80, fixed: 'right' as const },
  ])

  const pagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.limit,
    total: pager.total,
    showSizeChanger: true,
    showTotal: (n) => t('views.adminaudit.totalCount', { n }),
  }))

  function formatTime(raw: string | null | undefined) {
    return raw ? String(raw).replace('T', ' ').slice(0, 19) : '—'
  }

  function uaCategoryLabel(value: string | null | undefined) {
    if (!value) return '—'
    return t(`views.adminaudit.ua.${value}`)
  }

  function summaryText(summary: unknown) {
    if (!summary) return '—'
    try {
      return JSON.stringify(summary, null, 2)
    } catch {
      return String(summary)
    }
  }

  async function load() {
    loading.value = true
    try {
      const data = await fetchAdminAuditList({
        page: pager.page,
        limit: pager.limit,
        keyword: filters.keyword,
        method: filters.method,
        action: filters.action,
        adminId: filters.adminId,
        success: filters.success,
        startDate: filters.range?.[0],
        endDate: filters.range?.[1],
      })
      rows.value = data.list
      pager.total = data.total
      pager.page = data.page
      pager.limit = data.limit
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
    filters.keyword = ''
    filters.method = undefined
    filters.action = ''
    filters.adminId = ''
    filters.success = undefined
    filters.range = undefined
    search()
  }

  function onTableChange(p: TablePaginationConfig) {
    pager.page = p.current || 1
    pager.limit = p.pageSize || 20
    load()
  }

  async function openDetail(record: AdminAudit) {
    try {
      detail.value = await fetchAdminAuditDetail(record.id)
      drawerOpen.value = true
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    }
  }

  onMounted(load)
</script>

<style lang="less" scoped>
  .mac-audit__toolbar {
    margin-bottom: 12px;
  }

  .mac-audit__sub {
    color: rgb(0 0 0 / 45%);
    font-size: 12px;
  }

  .mac-audit__uri {
    max-width: 240px;
    overflow: hidden;
    color: rgb(0 0 0 / 65%);
    font-size: 12px;
    white-space: nowrap;
    text-overflow: ellipsis;
  }

  .mac-audit__break {
    word-break: break-all;
  }

  .mac-audit__payload {
    margin: 0;
    white-space: pre-wrap;
    word-break: break-all;
    font-size: 12px;
  }
</style>
