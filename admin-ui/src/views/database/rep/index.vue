<template>
  <MacPageShell :title="pageTitle" :show-footer="false" data-testid="database-rep-page">
    <a-card :title="$t('views.database.rep.ka409ef')" size="small" class="mac-rep__card" data-testid="database-rep-form-card">
      <a-form layout="vertical" :model="form" data-testid="database-rep-form">
        <a-row :gutter="16">
          <a-col :span="6">
            <a-form-item :label="$t('views.database.rep.ke92734')" required>
              <a-select
                v-model:value="form.table"
                :options="tableOptions"
                :placeholder="$t('views.database.rep.pleaseSelect')"
                data-testid="database-rep-table"
                @change="onTableChange"
              />
            </a-form-item>
          </a-col>
          <a-col :span="6">
            <a-form-item :label="$t('views.database.rep.k9caecd')" required>
              <a-select
                v-model:value="form.field"
                :options="fieldOptions"
                :placeholder="$t('views.database.rep.pleaseSelect')"
                data-testid="database-rep-field"
              />
            </a-form-item>
          </a-col>
          <a-col :span="12">
            <a-form-item :label="$t('views.database.rep.k078ab9')" required>
              <a-radio-group
                v-model:value="form.match_mode"
                :options="DATA_REPLACE_MATCH_OPTIONS"
                data-testid="database-rep-match-mode"
              />
            </a-form-item>
          </a-col>
        </a-row>

        <a-row :gutter="16">
          <a-col :span="12">
            <a-form-item :label="$t('views.database.rep.k30ea64')" required>
              <a-input
                v-model:value="form.search"
                allow-clear
                :placeholder="$t('views.database.rep.ka152d8')"
                data-testid="database-rep-search"
              />
            </a-form-item>
          </a-col>
          <a-col :span="12">
            <a-form-item :label="$t('views.database.rep.k160570')">
              <a-input
                v-model:value="form.replace"
                allow-clear
                :placeholder="$t('views.database.rep.k83cb4c')"
                data-testid="database-rep-replace"
              />
            </a-form-item>
          </a-col>
        </a-row>

        <a-row :gutter="16" data-testid="database-rep-filters">
          <a-col :span="4">
            <a-form-item :label="$t('views.database.rep.idMin')">
              <a-input-number v-model:value="filters.id_min" :min="1" :precision="0" class="mac-rep__num" data-testid="database-rep-id-min" />
            </a-form-item>
          </a-col>
          <a-col :span="4">
            <a-form-item :label="$t('views.database.rep.idMax')">
              <a-input-number v-model:value="filters.id_max" :min="1" :precision="0" class="mac-rep__num" data-testid="database-rep-id-max" />
            </a-form-item>
          </a-col>
          <a-col :span="4">
            <a-form-item :label="$t('views.database.rep.typeId')">
              <a-input-number v-model:value="filters.type_id" :min="1" :precision="0" class="mac-rep__num" data-testid="database-rep-type-id" />
            </a-form-item>
          </a-col>
          <a-col v-if="isSuper" :span="12">
            <a-form-item :label="$t('views.database.rep.where')" :extra="$t('views.database.rep.whereTip')">
              <a-input
                v-model:value="filters.where"
                allow-clear
                :maxlength="500"
                placeholder="AND id<10"
                data-testid="database-rep-where"
              />
            </a-form-item>
          </a-col>
        </a-row>

        <div class="mac-flex-wrap mac-rep__actions">
          <a-button
            type="primary"
            :loading="previewing"
            data-testid="database-rep-preview-btn"
            @click="runPreview"
          >
            {{ $t('views.database.rep.k81e2d7') }}
          </a-button>
          <a-button
            danger
            :disabled="!canSubmit"
            :loading="submitting"
            data-testid="database-rep-submit-btn"
            @click="runSubmit"
          >
            {{ $t('views.database.rep.k5bc892') }}
          </a-button>
          <a-button data-testid="database-rep-reset-btn" @click="resetForm">{{ $t('views.common.reset') }}</a-button>
          <span class="mac-rep__warning">{{ $t('views.database.rep.k156676') }}</span>
        </div>
      </a-form>
    </a-card>

    <a-card :title="$t('views.database.rep.k34bd5e')" size="small" class="mac-rep__card">
      <a-table
        :columns="scenarioColumns"
        :data-source="scenarios"
        :pagination="false"
        row-key="key"
        size="small"
        data-testid="database-rep-scenarios"
      >
        <template #bodyCell="{ column, record }">
          <template v-if="column.key === 'action'">
            <a data-testid="database-rep-scenario-fill" @click="fillScenario(record as Scenario)">
              {{ $t('views.database.rep.kff0fde') }}
            </a>
          </template>
        </template>
      </a-table>
    </a-card>

    <a-card v-if="preview" :title="$t('views.database.rep.k8cfdfd')" size="small" class="mac-rep__card" data-testid="database-rep-preview">
      <div class="mac-rep__summary">
        {{ $t('views.database.rep.k68ea25') }} <b>{{ preview.matched_count }}</b> {{ $t('views.database.rep.belowFront') }} {{ preview.sample.length }} {{ $t('views.database.rep.kcc1bac') }}
      </div>
      <a-table
        :columns="sampleColumns"
        :data-source="preview.sample"
        :pagination="false"
        row-key="id"
        size="small"
        data-testid="database-rep-sample"
      >
        <template #bodyCell="{ column, record }">
          <template v-if="column.key === 'value'">
            <span class="mac-rep__value">{{ record.value || $t('views.database.rep.emptyValue') }}</span>
          </template>
        </template>
      </a-table>
    </a-card>

    <a-card v-if="task" :title="$t('views.database.rep.k47572b')" size="small" class="mac-rep__card" data-testid="database-rep-task">
      <a-descriptions :column="3" size="small" bordered>
        <a-descriptions-item :label="$t('views.database.rep.taskNo')">{{ task.id }}</a-descriptions-item>
        <a-descriptions-item :label="$t('views.common.status')">
          <a-tag :color="DATA_REPLACE_STATUS_COLOR[task.status]" data-testid="database-rep-task-status">
            {{ DATA_REPLACE_STATUS_TEXT[task.status] }}
          </a-tag>
        </a-descriptions-item>
        <a-descriptions-item :label="$t('views.database.rep.k68ea25')">{{ task.matched_count }}</a-descriptions-item>
        <a-descriptions-item :label="$t('views.database.rep.k0aa475')">
          {{ task.replaced_count === null ? '—' : task.replaced_count }}
        </a-descriptions-item>
        <a-descriptions-item :label="$t('views.database.rep.k4a0854')">
          {{ task.skipped_count === null ? '—' : task.skipped_count }}
        </a-descriptions-item>
        <a-descriptions-item :label="$t('views.database.rep.submitTime')">{{ formatTime(task.created_at) }}</a-descriptions-item>
      </a-descriptions>

      <a-alert
        v-if="task.status === 'failed'"
        type="error"
        show-icon
        class="mac-rep__spaced"
        :message="task.error_message || $t('views.database.rep.replaceExecuteFailed')"
        data-testid="database-rep-task-error"
      />

      <a-table
        v-if="task.rows.length"
        :columns="rowColumns"
        :data-source="task.rows"
        :pagination="false"
        row-key="row_id"
        size="small"
        class="mac-rep__spaced"
        data-testid="database-rep-rows"
      >
        <template #bodyCell="{ column, record }">
          <template v-if="column.key === 'status'">
            {{ DATA_REPLACE_ROW_STATUS_TEXT[record.status as DataReplaceRowStatus] }}
          </template>
          <template v-else-if="column.key === 'old_value'">
            <span class="mac-rep__value">{{ record.old_value || $t('views.database.rep.emptyValue') }}</span>
          </template>
          <template v-else-if="column.key === 'current_value'">
            <span class="mac-rep__value">{{ record.current_value || '—' }}</span>
          </template>
        </template>
      </a-table>
      <div v-if="task.rows_truncated" class="mac-rep__more">
        {{ $t('views.database.rep.kfbd2b1') }} {{ task.rows_total }} {{ $t('views.database.rep.kba5032') }} {{ task.rows.length }} {{ $t('views.database.rep.kcc1bac') }}
      </div>
    </a-card>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, onUnmounted, reactive, ref, watch } from 'vue'
  import { message } from 'ant-design-vue'
  import dayjs from 'dayjs'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import { ApiError } from '@/adapters/http'
  import {
    DATA_REPLACE_MATCH_OPTIONS,
    DATA_REPLACE_ROW_STATUS_TEXT,
    DATA_REPLACE_STATUS_COLOR,
    DATA_REPLACE_STATUS_TEXT,
    DATA_REPLACE_TARGETS,
    fetchDataReplaceFields,
    fetchDataReplaceTask,
    isDataReplaceFinished,
    previewDataReplace,
    submitDataReplace,
    type DataReplaceFilters,
    type DataReplaceMatchMode,
    type DataReplacePreviewResult,
    type DataReplaceRowStatus,
    type DataReplaceTargetOption,
    type DataReplaceTask,
  } from '@/api/dataReplace'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'DatabaseRepPage' })

  type Scenario = {
    key: string
    title: string
    target: string
    field: string
    table: string
    fieldValue: string
  }

  const pageTitle = computed(() => t('views.database.rep.kb4c793'))
  const previewing = ref(false)
  const submitting = ref(false)
  const preview = ref<DataReplacePreviewResult | null>(null)
  const task = ref<DataReplaceTask | null>(null)

  const form = reactive({
    table: DATA_REPLACE_TARGETS[0].value,
    field: DATA_REPLACE_TARGETS[0].fields[0].value,
    match_mode: 'contains' as DataReplaceMatchMode,
    search: '',
    replace: '',
  })

  /** ：过滤条件（v10 `Database::rep()` 的附加条件）；`where` 只给超级管理员 */
  const filters = reactive<{ id_min: number | undefined; id_max: number | undefined; type_id: number | undefined; where: string }>({
    id_min: undefined,
    id_max: undefined,
    type_id: undefined,
    where: '',
  })
  /** 超级管理员才拿得到 `all_tables`，据此放开任意表与附加 WHERE */
  const allTables = ref<string[] | null>(null)
  const isSuper = computed(() => allTables.value !== null)

  function filterPayload(): DataReplaceFilters | undefined {
    const out: DataReplaceFilters = {}
    if (filters.id_min) out.id_min = filters.id_min
    if (filters.id_max) out.id_max = filters.id_max
    if (filters.type_id) out.type_id = filters.type_id
    if (isSuper.value && filters.where.trim()) out.where = filters.where.trim()
    return Object.keys(out).length ? out : undefined
  }
  /** 预览时用的过滤条件，提交必须原样带回 */
  const previewFilters = ref('')

  /** 场景与「数据表 / 字段」下拉同源，只列可替换的范围 */
  const scenarios = computed<Scenario[]>(() => [
    {
      key: 'vod_pic',
      title: t('views.database.rep.k66997f'),
      target: t('views.database.rep.video'),
      field: t('views.database.rep.cover'),
      table: 'vod',
      fieldValue: 'pic',
    },
    {
      key: 'vod_jump_url',
      title: t('views.database.rep.k8491a0'),
      target: t('views.database.rep.video'),
      field: t('views.database.rep.k7fa141'),
      table: 'vod',
      fieldValue: 'jump_url',
    },
    {
      key: 'art_pic',
      title: t('views.database.rep.k3b35ca'),
      target: t('views.database.rep.article'),
      field: t('views.database.rep.cover'),
      table: 'art',
      fieldValue: 'pic',
    },
    {
      key: 'manga_pic',
      title: t('views.database.rep.k5f8c1b'),
      target: t('views.database.rep.manga'),
      field: t('views.database.rep.cover'),
      table: 'manga',
      fieldValue: 'pic',
    },
    {
      key: 'website_logo',
      title: t('views.database.rep.kd8bf85'),
      target: t('views.database.rep.urlNav'),
      field: 'Logo',
      table: 'website',
      fieldValue: 'logo',
    },
    {
      key: 'link_url',
      title: t('views.database.rep.k2f8c0e'),
      target: t('views.database.rep.friendLink'),
      field: t('views.database.rep.linkAddress'),
      table: 'link',
      fieldValue: 'url',
    },
  ])

  const scenarioColumns = computed(() => [
    { title: t('views.database.rep.kc93165'), dataIndex: 'title', key: 'title' },
    { title: t('views.database.rep.ke92734'), dataIndex: 'target', key: 'target', width: 140 },
    { title: t('views.database.rep.k9caecd'), dataIndex: 'field', key: 'field', width: 140 },
    { title: t('views.common.action'), key: 'action', width: 90 },
  ])

  const sampleColumns = computed(() => [
    { title: 'ID', dataIndex: 'id', key: 'id', width: 100 },
    { title: t('views.database.rep.currentContent'), key: 'value' },
  ])

  const rowColumns = computed(() => [
    { title: 'ID', dataIndex: 'row_id', key: 'row_id', width: 100 },
    { title: t('views.database.rep.result'), key: 'status', width: 100 },
    { title: t('views.database.rep.k653f0c'), key: 'old_value' },
    { title: t('views.database.rep.currentValue'), key: 'current_value' },
  ])

  /**
   * 表与字段来自 `GET /admin/data-replace/fields`（服务端白名单，比内置常量多：
   * vod/art/manga 的全部文本列 + 播放/下载地址子表）；拉取失败回落内置常量，
   * 页面不会因为接口不可用而不可用。
   */
  const targets = ref<DataReplaceTargetOption[]>(DATA_REPLACE_TARGETS)
  const tableOptions = computed(() => {
    const listed = targets.value.map((item) => ({ label: item.label, value: item.value }))
    const known = new Set(listed.map((item) => item.value))
    const others = (allTables.value || []).filter((name) => !known.has(name)).map((name) => ({ label: name, value: name }))
    return [...listed, ...others]
  })

  const fieldOptions = computed(() => {
    const target = targets.value.find((item) => item.value === form.table)
    return (target?.fields || []).map((item) => ({ label: item.label, value: item.value }))
  })

  /** 预览时的条件与当前表单一致，才允许提交（指纹覆盖的是那一批行） */
  const previewStale = computed(() => {
    if (!preview.value) return true
    return (
      preview.value.table !== form.table ||
      preview.value.field !== form.field ||
      preview.value.match_mode !== form.match_mode ||
      preview.value.search !== form.search ||
      previewFilters.value !== JSON.stringify(filterPayload() || {})
    )
  })

  const canSubmit = computed(
    () => !!preview.value && !previewStale.value && preview.value.matched_count > 0 && !submitting.value,
  )

  async function onTableChange() {
    let target = targets.value.find((item) => item.value === form.table)
    // 超级管理员选了白名单外的表：现取它的文本列
    if (!target && isSuper.value) {
      try {
        const { targets: one } = await fetchDataReplaceFields(form.table)
        if (one.length) {
          targets.value = [...targets.value, one[0]]
          target = one[0]
        }
      } catch (e) {
        message.error(e instanceof Error ? e.message : t('views.database.rep.k6a3a5e'))
      }
    }
    if (target && !target.fields.some((item) => item.value === form.field)) {
      form.field = target.fields[0]?.value ?? ''
    }
  }

  function fillScenario(record: Scenario) {
    form.table = record.table
    form.field = record.fieldValue
  }

  function formatTime(value?: string | null) {
    if (!value) return '—'
    const d = dayjs(value)
    return d.isValid() ? d.format('YYYY-MM-DD HH:mm:ss') : value
  }

  function resetForm() {
    form.table = DATA_REPLACE_TARGETS[0].value
    form.field = DATA_REPLACE_TARGETS[0].fields[0].value
    form.match_mode = 'contains'
    form.search = ''
    form.replace = ''
    filters.id_min = undefined
    filters.id_max = undefined
    filters.type_id = undefined
    filters.where = ''
    preview.value = null
    task.value = null
    stopPolling()
  }

  /** 条件改动后旧指纹作废，避免带着过期条件执行 */
  watch(
    () => [form.table, form.field, form.match_mode, form.search, filters.id_min, filters.id_max, filters.type_id, filters.where],
    () => {
      preview.value = null
    },
  )

  async function loadTargets() {
    try {
      const { targets: list, allTables: tablesForSuper } = await fetchDataReplaceFields()
      if (list.length) targets.value = list
      allTables.value = tablesForSuper
    } catch {
      /* 回落内置常量，不打断页面 */
    }
  }

  onMounted(loadTargets)

  async function runPreview() {
    if (!form.search) {
      message.warning(t('views.database.rep.kfe3e13'))
      return
    }
    previewing.value = true
    try {
      const payloadFilters = filterPayload()
      preview.value = await previewDataReplace({
        table: form.table,
        field: form.field,
        match_mode: form.match_mode,
        search: form.search,
        filters: payloadFilters,
      })
      previewFilters.value = JSON.stringify(payloadFilters || {})
      if (!preview.value.matched_count) message.info(t('views.database.rep.kfe9d49'))
    } catch (e) {
      preview.value = null
      message.error(e instanceof Error ? e.message : t('views.database.rep.k6a3a5e'))
    } finally {
      previewing.value = false
    }
  }

  async function runSubmit() {
    if (!preview.value || previewStale.value) return
    submitting.value = true
    try {
      const created = await submitDataReplace({
        table: preview.value.table,
        field: preview.value.field,
        match_mode: preview.value.match_mode,
        search: preview.value.search,
        replace: form.replace,
        fingerprint: preview.value.fingerprint,
        filters: filterPayload(),
      })
      task.value = created
      message.success(t('views.database.rep.kd536d0'))
      startPolling(created.id)
    } catch (e) {
      if (e instanceof ApiError && e.error === 'data_replace_fingerprint_stale') {
        preview.value = null
        message.error(t('views.database.rep.k37a564'))
      } else {
        message.error(e instanceof Error ? e.message : t('views.database.rep.submitFailed'))
      }
    } finally {
      submitting.value = false
    }
  }

  let pollTimer: ReturnType<typeof setInterval> | null = null

  function stopPolling() {
    if (pollTimer !== null) {
      clearInterval(pollTimer)
      pollTimer = null
    }
  }

  function startPolling(id: number) {
    stopPolling()
    pollTimer = setInterval(() => {
      void refreshTask(id)
    }, 2000)
  }

  async function refreshTask(id: number) {
    try {
      const latest = await fetchDataReplaceTask(id)
      task.value = latest
      if (isDataReplaceFinished(latest.status)) {
        stopPolling()
        if (latest.status === 'done') message.success(t('views.database.rep.k312fcc'))
      }
    } catch (e) {
      stopPolling()
      message.error(e instanceof Error ? e.message : t('views.database.rep.k78553e'))
    }
  }

  onUnmounted(stopPolling)
</script>

<style lang="less" scoped>
  .mac-rep__card {
    margin-bottom: 16px;
  }

  .mac-rep__actions {
    align-items: center;
    margin-bottom: 0;
  }

  .mac-rep__warning {
    color: #ff5722;
    font-size: 12px;
  }

  .mac-rep__num {
    width: 100%;
  }

  .mac-rep__summary {
    margin-bottom: 12px;
  }

  .mac-rep__spaced {
    margin-top: 12px;
  }

  .mac-rep__value {
    color: var(--mac-admin-muted, #64748b);
    font-size: 12px;
    word-break: break-all;
  }

  .mac-rep__more {
    margin-top: 8px;
    color: var(--mac-admin-muted, #64748b);
    font-size: 12px;
  }
</style>
