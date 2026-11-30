<!--
  面板组件：原独立页面收敛而来，由宿主页面的按钮 + 抽屉打开（不再单独占菜单项）。
-->
<template>
  <div class="mac-panel">
    <div class="mac-maillog__toolbar">
      <div class="mac-flex-wrap">
        <a-input
          v-model:value="filters.target"
          allow-clear
          :placeholder="$t('components.panels.mailLog.targetPlaceholder')"
          style="width: 220px"
          data-testid="maillog-filter-target"
          @press-enter="search"
        />
        <a-select
          v-model:value="filters.scene"
          allow-clear
          :placeholder="$t('components.panels.mailLog.scene')"
          style="width: 140px"
          :options="sceneOptions"
          data-testid="maillog-filter-scene"
        />
        <a-select
          v-model:value="filters.type"
          allow-clear
          :placeholder="$t('components.panels.common.type')"
          style="width: 120px"
          :options="typeOptions"
          data-testid="maillog-filter-type"
        />
        <a-select
          v-model:value="filters.status"
          allow-clear
          :placeholder="$t('components.panels.common.status')"
          style="width: 140px"
          :options="statusOptions"
          data-testid="maillog-filter-status"
        />
        <a-range-picker
          v-model:value="filters.range"
          value-format="YYYY-MM-DD"
          style="width: 240px"
          data-testid="maillog-filter-range"
        />
        <a-button type="primary" data-testid="maillog-search-btn" @click="search">
          {{ $t('components.panels.common.search') }}
        </a-button>
      </div>
      <div class="mac-maillog__hint">
        {{ $t('components.panels.mailLog.hint') }}
      </div>
    </div>

    <a-table
      data-testid="maillog-table"
      :columns="columns"
      :data-source="rows"
      :pagination="pagination"
      row-key="id"
      size="small"
      :scroll="{ x: 1000 }"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'user'">
          {{ Number(record.user_id) > 0 ? `[${record.user_id}]` : '—' }}
        </template>
        <template v-else-if="column.key === 'type'">{{ typeLabel(record.type) }}</template>
        <template v-else-if="column.key === 'scene'">{{ sceneLabel(record.scene) }}</template>
        <template v-else-if="column.key === 'status'">
          <a-tag :color="Number(record.status) === 1 ? 'green' : 'orange'">
            {{ statusLabel(record.status) }}
          </a-tag>
        </template>
        <template v-else-if="column.key === 'created_ts'">{{ formatTime(record.created_ts) }}</template>
      </template>
    </a-table>
  </div>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import { message } from 'ant-design-vue'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import {
    MAIL_LOG_STATUS_OPTIONS,
    MAIL_LOG_TYPE_OPTIONS,
    MAIL_SCENE_OPTIONS,
    fetchMailLogList,
    type MailLogRow,
  } from '@/api/mail'
  import { useI18n } from '@/hooks/useI18n'

  defineOptions({ name: 'MailLogPanel' })

  const { t } = useI18n()

  const SCENE_LABEL_KEYS: Record<string, string> = {
    register: 'components.panels.mailLog.sceneRegister',
    find_password: 'components.panels.mailLog.sceneFindPassword',
  }
  const TYPE_LABEL_KEYS: Record<string, string> = {
    0: 'components.panels.mailLog.typeMail',
    1: 'components.panels.mailLog.typeSms',
  }
  const STATUS_LABEL_KEYS: Record<string, string> = {
    0: 'components.panels.mailLog.statusPending',
    1: 'components.panels.mailLog.statusSent',
  }

  const sceneLabel = (v: string | null | undefined) => {
    if (!v) return '—'
    const key = SCENE_LABEL_KEYS[v]
    return key ? t(key) : MAIL_SCENE_OPTIONS.find((o) => o.value === v)?.label ?? v
  }
  const typeLabel = (v: number | string | undefined) => {
    const key = TYPE_LABEL_KEYS[String(v)]
    return key ? t(key) : Number(v) === 1 ? t('components.panels.mailLog.typeSms') : t('components.panels.mailLog.typeMail')
  }
  const statusLabel = (v: number | string | undefined) => {
    const key = STATUS_LABEL_KEYS[String(v)]
    return key ? t(key) : String(v ?? '—')
  }

  const loading = ref(false)
  const rows = ref<MailLogRow[]>([])
  const filters = reactive({
    target: '',
    scene: undefined as string | undefined,
    type: undefined as number | undefined,
    status: undefined as number | undefined,
    range: undefined as [string, string] | undefined,
  })
  const pager = reactive({ page: 1, limit: 20, total: 0 })

  const sceneOptions = computed(() =>
    MAIL_SCENE_OPTIONS.map((o) => ({ ...o, label: t(SCENE_LABEL_KEYS[String(o.value)] ?? '') || o.label })),
  )
  const typeOptions = computed(() =>
    MAIL_LOG_TYPE_OPTIONS.map((o) => ({ ...o, label: t(TYPE_LABEL_KEYS[String(o.value)] ?? '') || o.label })),
  )
  const statusOptions = computed(() =>
    MAIL_LOG_STATUS_OPTIONS.map((o) => ({ ...o, label: t(STATUS_LABEL_KEYS[String(o.value)] ?? '') || o.label })),
  )

  const columns = computed(() => [
    { title: 'ID', dataIndex: 'id', key: 'id', width: 72 },
    { title: t('components.panels.common.member'), key: 'user', width: 80 },
    { title: t('components.panels.common.type'), key: 'type', width: 80 },
    { title: t('components.panels.mailLog.scene'), key: 'scene', width: 100 },
    { title: t('components.panels.common.status'), key: 'status', width: 100 },
    { title: t('components.panels.mailLog.colTarget'), dataIndex: 'target', key: 'target', width: 200 },
    { title: t('components.panels.mailLog.colContent'), dataIndex: 'content', key: 'content' },
    { title: t('components.panels.common.time'), key: 'created_ts', width: 170 },
  ])

  const pagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.limit,
    total: pager.total,
    showSizeChanger: true,
    showTotal: (total) => t('components.panels.common.totalCount', { n: total }),
  }))

  function formatTime(ts: number | string) {
    const n = Number(ts)
    if (!n) return '—'
    const d = new Date(n * 1000)
    const pad = (v: number) => String(v).padStart(2, '0')
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}:${pad(d.getSeconds())}`
  }

  async function load() {
    loading.value = true
    try {
      const data = await fetchMailLogList({
        page: pager.page,
        limit: pager.limit,
        target: filters.target.trim() || undefined,
        scene: filters.scene,
        type: filters.type,
        status: filters.status,
        from: filters.range?.[0],
        to: filters.range?.[1],
      })
      rows.value = data.list || []
      pager.total = data.total || 0
      pager.page = data.page || pager.page
      pager.limit = data.limit || pager.limit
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

  function onTableChange(p: TablePaginationConfig) {
    pager.page = p.current || 1
    pager.limit = p.pageSize || 20
    load()
  }

  onMounted(load)
</script>

<style lang="less" scoped>
  .mac-maillog__toolbar {
    margin-bottom: 12px;
  }

  .mac-maillog__hint {
    margin-top: 8px;
    color: rgb(0 0 0 / 45%);
    font-size: 12px;
    line-height: 1.5;
  }
</style>
