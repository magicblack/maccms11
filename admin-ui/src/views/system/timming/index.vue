<template>
  <MacPageShell :title="$t('views.system.timming.k2e08f9')" :loading="loading" :show-footer="false">
    <div class="mac-timming__toolbar">
      <a-button data-testid="timming-refresh-btn" @click="load">{{ $t('views.common.refresh') }}</a-button>
      <span class="mac-timming__hint">{{ $t('views.system.timming.k975892') }}</span>
    </div>

    <a-table
      data-testid="timming-table"
      :columns="columns"
      :data-source="rows"
      :pagination="false"
      row-key="key"
      size="small"
      :scroll="{ x: 1000 }"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'frequency'">
          {{ formatFrequency(record.frequency) }}
        </template>
        <template v-else-if="column.key === 'next_run_at'">
          {{ formatTime(record.next_run_at) }}
        </template>
        <template v-else-if="column.key === 'last_run'">
          <template v-if="record.last_run">
            <a-tag :color="SCHEDULE_RUN_STATUS_COLOR[record.last_run.status]">
              {{ SCHEDULE_RUN_STATUS_TEXT[record.last_run.status] }}
            </a-tag>
            <span class="mac-timming__time">{{ formatTime(record.last_run.started_at) }}</span>
          </template>
          <span v-else class="mac-timming__muted">{{ $t('views.system.timming.k1a6b0e') }}</span>
        </template>
        <template v-else-if="column.key === 'enabled'">
          <a-switch
            v-if="asRow(record).toggleable"
            :checked="asRow(record).enabled"
            :disabled="!canToggle || togglingKey === asRow(record).key"
            :loading="togglingKey === asRow(record).key"
            size="small"
            :data-testid="`timming-toggle-${asRow(record).key}`"
            @change="(v: boolean) => toggle(asRow(record), v)"
          />
          <span v-else class="mac-timming__muted">{{ $t('views.system.timming.toggleNotSupported') }}</span>
        </template>
        <template v-else-if="column.key === 'action'">
          <a-space size="small">
            <a
              v-if="canRun(asRow(record))"
              data-testid="timming-run-link"
              @click="trigger(asRow(record))"
            >{{ $t('views.system.timming.k0cc990') }}</a>
            <a-tooltip v-else :title="$t('views.system.timming.runDisabledHint')">
              <span class="mac-timming__muted" data-testid="timming-run-disabled">{{ $t('views.system.timming.k0cc990') }}</span>
            </a-tooltip>
            <a data-testid="timming-runs-link" @click="openRuns(asRow(record))">{{ $t('views.system.timming.executeRecord') }}</a>
          </a-space>
        </template>
      </template>
    </a-table>

    <a-divider />

    <div class="mac-timming__toolbar">
      <span class="mac-timming__section-title">{{ $t('views.system.timming.customTitle') }}</span>
      <a-button type="primary" data-testid="custom-schedule-add-btn" @click="openCustomCreate">
        {{ $t('views.system.timming.customAdd') }}
      </a-button>
      <a-button :loading="customLoading" data-testid="custom-schedule-refresh-btn" @click="loadCustom">
        {{ $t('views.common.refresh') }}
      </a-button>
      <a-button :disabled="!customSelected.length" data-testid="custom-schedule-batch-enable-btn" @click="batchCustomStatus(1)">
        {{ $t('views.system.timming.customBatchEnable') }}
      </a-button>
      <a-button :disabled="!customSelected.length" data-testid="custom-schedule-batch-disable-btn" @click="batchCustomStatus(0)">
        {{ $t('views.system.timming.customBatchDisable') }}
      </a-button>
      <span class="mac-timming__hint">{{ $t('views.system.timming.customHint') }}</span>
    </div>

    <a-table
      v-if="customRows.length"
      data-testid="custom-schedule-table"
      :columns="customColumns"
      :data-source="customRows"
      :pagination="false"
      :row-selection="{ selectedRowKeys: customSelected, onChange: onCustomSelect }"
      row-key="id"
      size="small"
      :scroll="{ x: 1100 }"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'frequency'">
          {{ customFrequency(asCustom(record)) }}
        </template>
        <template v-else-if="column.key === 'next_run_at'">
          {{ formatTime(record.next_run_at) }}
        </template>
        <template v-else-if="column.key === 'last_run'">
          <template v-if="record.last_status !== null && record.last_status !== undefined">
            <a-tag :color="CUSTOM_RUN_STATUS_COLOR[Number(record.last_status)] || 'default'">
              {{ CUSTOM_RUN_STATUS_TEXT[Number(record.last_status)] || record.last_status }}
            </a-tag>
            <span class="mac-timming__time">{{ formatTime(record.last_run_at) }}</span>
            <a-tooltip v-if="record.last_error">
              <template #title>{{ record.last_error }}</template>
              <span class="mac-timming__muted">（{{ $t('views.system.timming.customHasError') }}）</span>
            </a-tooltip>
          </template>
          <span v-else class="mac-timming__muted">{{ $t('views.system.timming.k1a6b0e') }}</span>
        </template>
        <template v-else-if="column.key === 'status'">
          <a-switch
            :checked="Number(record.status) === 1"
            :loading="customToggling === record.id"
            data-testid="custom-schedule-status-switch"
            @change="(checked: unknown) => toggleCustom(asCustom(record), checked === true)"
          />
        </template>
        <template v-else-if="column.key === 'action'">
          <a-space size="small">
            <a data-testid="custom-schedule-run-link" @click="runCustom(asCustom(record))">
              {{ $t('views.system.timming.k0cc990') }}
            </a>
            <a data-testid="custom-schedule-edit-link" @click="openCustomEdit(asCustom(record))">
              {{ $t('views.common.edit') }}
            </a>
            <a class="mac-timming__danger" data-testid="custom-schedule-del-link" @click="removeCustom(asCustom(record))">
              {{ $t('views.common.delete') }}
            </a>
          </a-space>
        </template>
      </template>
    </a-table>
    <a-empty
      v-else-if="!customLoading"
      :description="$t('views.system.timming.customEmpty')"
      class="mac-timming__empty"
      data-testid="custom-schedule-empty"
    />

    <a-drawer
      v-model:open="customOpen"
      :title="customEditId ? $t('views.system.timming.customEdit', { id: customEditId }) : $t('views.system.timming.customAdd')"
      width="640"
      destroy-on-close
    >
      <a-form layout="vertical" :model="customForm" data-testid="custom-schedule-form">
        <a-form-item :label="$t('views.system.timming.customName')" required>
          <a-input v-model:value="customForm.name" :maxlength="64" data-testid="custom-schedule-name" />
        </a-form-item>
        <a-form-item :label="$t('views.system.timming.customActionType')" required>
          <a-select
            v-model:value="customForm.action_type"
            :options="actionTypeOptions"
            data-testid="custom-schedule-action-type"
          />
          <p class="mac-timming__hint">{{ selectedActionDesc }}</p>
        </a-form-item>
        <a-form-item v-if="customForm.action_type === 'cache_purge'" :label="$t('views.system.timming.cachePurgeMode')">
          <a-radio-group v-model:value="cachePurgeMode" data-testid="custom-schedule-cache-purge-mode">
            <a-radio value="full">{{ $t('views.system.timming.cachePurgeModeFull') }}</a-radio>
            <a-radio value="all">{{ $t('views.system.timming.cachePurgeModeAll') }}</a-radio>
            <a-radio value="tags">{{ $t('views.system.timming.cachePurgeModeTags') }}</a-radio>
          </a-radio-group>
        </a-form-item>
        <a-form-item :label="$t('views.system.timming.customParam')">
          <a-textarea
            v-model:value="customForm.paramText"
            :rows="4"
            :placeholder="$t('views.system.timming.customParamPlaceholder')"
            data-testid="custom-schedule-param"
          />
          <p class="mac-timming__hint">{{ $t('views.system.timming.customParamTip') }}</p>
        </a-form-item>
        <a-form-item :label="$t('views.system.timming.k6b6f80')">
          <a-radio-group v-model:value="customForm.schedule_type" data-testid="custom-schedule-type">
            <a-radio value="interval">{{ $t('views.system.timming.customTypeInterval') }}</a-radio>
            <a-radio value="weekly_hourly">{{ $t('views.system.timming.customTypeWeekly') }}</a-radio>
          </a-radio-group>
        </a-form-item>
        <a-form-item v-if="customForm.schedule_type === 'interval'" :label="$t('views.system.timming.customIntervalSec')">
          <a-input v-model:value="customForm.interval_sec" style="max-width: 200px" data-testid="custom-schedule-interval" />
          <p class="mac-timming__hint">{{ $t('views.system.timming.customIntervalTip') }}</p>
          <p v-if="intervalBelowMinute" class="mac-timming__hint" data-testid="custom-schedule-interval-sub-minute">
            {{ $t('views.system.timming.customIntervalSubMinute') }}
          </p>
        </a-form-item>
        <a-form-item v-if="customForm.schedule_type === 'interval'" :label="$t('views.system.timming.customWeeks')">
          <a-input v-model:value="customForm.weeks" placeholder="1,3" data-testid="custom-schedule-interval-weeks" />
          <p class="mac-timming__hint">{{ $t('views.system.timming.customIntervalWeeksTip') }}</p>
        </a-form-item>
        <template v-else>
          <a-form-item :label="$t('views.system.timming.customWeeks')">
            <a-input v-model:value="customForm.weeks" placeholder="1,3,5" data-testid="custom-schedule-weeks" />
            <p class="mac-timming__hint">{{ $t('views.system.timming.customWeeksTip') }}</p>
          </a-form-item>
          <a-form-item :label="$t('views.system.timming.customHours')">
            <a-input v-model:value="customForm.hours" placeholder="08,20" data-testid="custom-schedule-hours" />
            <p class="mac-timming__hint">{{ $t('views.system.timming.customHoursTip') }}</p>
          </a-form-item>
        </template>
        <a-form-item :label="$t('views.common.status')">
          <a-radio-group v-model:value="customForm.status" data-testid="custom-schedule-status">
            <a-radio value="1">{{ $t('views.system.domain.enabled') }}</a-radio>
            <a-radio value="0">{{ $t('views.system.domain.disabled') }}</a-radio>
          </a-radio-group>
          <p class="mac-timming__hint">{{ $t('views.system.timming.customStatusTip') }}</p>
        </a-form-item>
        <a-form-item :label="$t('views.system.timming.customDescription')">
          <a-input v-model:value="customForm.description" :maxlength="255" data-testid="custom-schedule-desc" />
        </a-form-item>
      </a-form>

      <template #footer>
        <a-space>
          <a-button @click="customOpen = false">{{ $t('views.common.cancel') }}</a-button>
          <a-button type="primary" :loading="customSaving" data-testid="custom-schedule-save-btn" @click="submitCustom">
            {{ $t('views.common.save') }}
          </a-button>
        </a-space>
      </template>
    </a-drawer>

    <a-drawer
      v-model:open="runsOpen"
      :title="$t('views.system.timming.runsDrawerTitle', { task: runsTitle })"
      width="720"
      destroy-on-close
    >
      <a-table
        data-testid="timming-runs-table"
        :columns="runColumns"
        :data-source="runs"
        :pagination="runsPagination"
        row-key="id"
        size="small"
        @change="onRunsTableChange"
      >
        <template #bodyCell="{ column, record }">
          <template v-if="column.key === 'status'">
            <a-tag :color="SCHEDULE_RUN_STATUS_COLOR[record.status]">
              {{ SCHEDULE_RUN_STATUS_TEXT[record.status] }}
            </a-tag>
          </template>
          <template v-else-if="column.key === 'started_at'">
            {{ formatTime(record.started_at) }}
          </template>
          <template v-else-if="column.key === 'finished_at'">
            {{ formatTime(record.finished_at) }}
          </template>
          <template v-else-if="column.key === 'output'">
            <span v-if="record.output" class="mac-timming__output" :title="record.output">
              {{ record.output }}
            </span>
            <span v-else class="mac-timming__muted">—</span>
          </template>
        </template>
      </a-table>
    </a-drawer>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import { Modal, message } from 'ant-design-vue'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import dayjs from 'dayjs'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import {
    SCHEDULE_RUN_STATUS_COLOR,
    SCHEDULE_RUN_STATUS_TEXT,
    fetchScheduleRuns,
    fetchSchedules,
    formatFrequency,
    runSchedule,
    setScheduleEnabled,
    type ScheduleEntry,
    type ScheduleRun,
  } from '@/api/schedules'
  import {
    CUSTOM_SCHEDULE_INTERVAL_MAX,
    CUSTOM_SCHEDULE_INTERVAL_MIN,
    createCustomScheduleTask,
    deleteCustomScheduleTask,
    fetchCustomScheduleActionTypes,
    fetchCustomScheduleTasks,
    parseCustomScheduleParam,
    runCustomScheduleTask,
    setCustomScheduleTasksStatus,
    updateCustomScheduleTask,
    type CustomScheduleActionType,
    type CustomScheduleTask,
  } from '@/api/customSchedule'
  import { ApiError } from '@/adapters/http'
  import { fetchCurrentAdmin } from '@/api/admin'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'SystemTimmingPage' })


  const loading = ref(false)
  const rows = ref<ScheduleEntry[]>([])
  const runsOpen = ref(false)
  const runsTitle = ref('')
  const runsKey = ref('')
  const runs = ref<ScheduleRun[]>([])
  const runsPager = reactive({ page: 1, limit: 20, total: 0 })

  const columns = computed(() => [
    { title: t('views.system.timming.task'), dataIndex: 'description', key: 'description', ellipsis: true },
    { title: t('views.system.timming.k6b6f80'), key: 'frequency', width: 200 },
    { title: t('views.system.timming.kaf0eeb'), key: 'next_run_at', width: 170 },
    { title: t('views.system.timming.k4e4b9e'), key: 'last_run', width: 220 },
    { title: t('views.system.timming.toggleColumn'), key: 'enabled', width: 110 },
    { title: t('views.common.action'), key: 'action', width: 190, fixed: 'right' as const },
  ])

  const runColumns = computed(() => [
    { title: t('views.system.timming.k858ac2'), key: 'started_at', width: 170 },
    { title: t('views.common.status'), key: 'status', width: 100 },
    { title: t('views.system.timming.doneTime'), key: 'finished_at', width: 170 },
    { title: t('views.system.timming.k8ba7c3'), key: 'output', ellipsis: true },
  ])

  const runsPagination = computed<TablePaginationConfig>(() => ({
    current: runsPager.page,
    pageSize: runsPager.limit,
    total: runsPager.total,
    showSizeChanger: true,
    showTotal: (count) => t('views.system.timming.totalCount', { total: count }),
  }))

  /** 表格插槽给出的 record 是宽松类型，这里收敛成行类型 */
  const asRow = (record: unknown) => record as ScheduleEntry

  function formatTime(value?: string | null) {
    if (!value) return '—'
    const d = dayjs(value)
    return d.isValid() ? d.format('YYYY-MM-DD HH:mm:ss') : value
  }

  async function load() {
    loading.value = true
    try {
      rows.value = await fetchSchedules()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  /** 触发是入队异步，轮询几次看它有没有跑完；不阻塞确认框关闭 */
  async function waitForRun(key: string) {
    for (let i = 0; i < 6; i += 1) {
      await new Promise((resolve) => setTimeout(resolve, 2500))
      await load()
      const last = rows.value.find((row) => row.key === key)?.last_run
      if (last && last.status !== 'running') {
        if (last.status === 'success') message.success(t('views.system.timming.executeDone'))
        else message.warning(t('views.system.timming.kdb2d7c'))
        return
      }
    }
    message.info(t('views.system.timming.k0f0eec'))
  }

  /**
   * 单任务启停：
   * - 只有 `toggleable=true` 的任务渲染开关；没有 `schedule.toggle` 权限时开关只读
   *   （权限口径照 #384 既有范式：取自身 `auth`，`*` 视为全部；拿不到就按无权处理）；
   * - 停用的任务不能手动执行（后端 422 `schedule_disabled`），入口先给出「请先启用」说明。
   */
  const canToggle = ref(false)
  const togglingKey = ref('')

  onMounted(async () => {
    try {
      const me = await fetchCurrentAdmin()
      canToggle.value = me.auth.includes('*') || me.auth.includes('schedule.toggle')
    } catch {
      /* 拿不到自身权限按无权处理；后端仍会校验 */
    }
  })

  function canRun(record: ScheduleEntry): boolean {
    return !record.toggleable || record.enabled
  }

  async function toggle(record: ScheduleEntry, next: boolean) {
    togglingKey.value = record.key
    try {
      const updated = await setScheduleEnabled(record.key, next)
      record.enabled = updated?.enabled ?? next
      message.success(next ? t('views.system.timming.toggleEnabled') : t('views.system.timming.toggleDisabled'))
    } catch (e) {
      const code = e instanceof ApiError ? e.error : ''
      if (code === 'schedule_not_toggleable') {
        message.error(t('views.system.timming.toggleNotToggleable'))
      } else {
        message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
      }
      await load().catch(() => {})
    } finally {
      togglingKey.value = ''
    }
  }

  function trigger(record: ScheduleEntry) {
    Modal.confirm({
      title: t('views.system.timming.confirmTrigger', { name: record.description }),
      onOk: async () => {
        try {
          await runSchedule(record.key)
          message.success(t('views.system.timming.k569ef9'))
        } catch (e) {
          const code = e instanceof ApiError ? e.error : ''
          message.error(
            code === 'schedule_disabled'
              ? t('views.system.timming.runScheduleDisabled')
              : e instanceof Error
                ? e.message
                : t('views.system.timming.k02b526'),
          )
          return
        }
        await load()
        void waitForRun(record.key)
      },
    })
  }

  async function loadRuns() {
    try {
      const data = await fetchScheduleRuns(runsKey.value, {
        page: runsPager.page,
        per_page: runsPager.limit,
      })
      runs.value = data.items
      runsPager.total = data.total
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.system.timming.k3a8372'))
    }
  }

  function openRuns(record: ScheduleEntry) {
    runsKey.value = record.key
    runsTitle.value = record.description
    runsPager.page = 1
    runsOpen.value = true
    loadRuns()
  }

  function onRunsTableChange(pag: TablePaginationConfig) {
    runsPager.page = pag.current || 1
    runsPager.limit = pag.pageSize || 20
    loadRuns()
  }

  /* ── 自定义定时任务（阶段 19，与上面内置调度是两条线） ── */

  /** 动作类型：`last_status` 语义与内置调度一致（0 失败 / 1 成功），沿用同一套文案色 */
  const CUSTOM_RUN_STATUS_TEXT: Record<number, string> = { ...SCHEDULE_RUN_STATUS_TEXT }
  const CUSTOM_RUN_STATUS_COLOR: Record<number, string> = { ...SCHEDULE_RUN_STATUS_COLOR }

  const customLoading = ref(false)
  const customSaving = ref(false)
  const customRows = ref<CustomScheduleTask[]>([])
  const customOpen = ref(false)
  const customEditId = ref<number | null>(null)
  const actionTypes = ref<CustomScheduleActionType[]>([])
  const customSelected = ref<number[]>([])
  const customToggling = ref<number | null>(null)

  const customForm = reactive({
    name: '',
    description: '',
    action_type: '',
    paramText: '',
    schedule_type: 'interval' as 'interval' | 'weekly_hourly',
    interval_sec: '3600',
    weeks: '',
    hours: '',
    status: '1',
  })

  const actionTypeOptions = computed(() =>
    actionTypes.value.map((item) => ({ label: item.action_type, value: item.action_type })),
  )

  // cache_purge 的清除范围：选中即改写参数 JSON；full 与后台「清除缓存」相同（v10 cache）。
  const cachePurgeMode = computed<string>({
    get() {
      try {
        const mode = parseCustomScheduleParam(customForm.paramText).mode
        return typeof mode === 'string' ? mode : ''
      } catch {
        return ''
      }
    },
    set(mode: string) {
      customForm.paramText = JSON.stringify(mode === 'tags' ? { mode, tags: [] } : { mode })
    },
  })

  const selectedActionDesc = computed(
    () => actionTypes.value.find((item) => item.action_type === customForm.action_type)?.description || '',
  )

  const customColumns = computed(() => [
    { title: t('views.system.timming.customName'), dataIndex: 'name', key: 'name', width: 180 },
    { title: t('views.system.timming.customActionType'), dataIndex: 'action_type', key: 'action_type', width: 170 },
    { title: t('views.system.timming.k6b6f80'), key: 'frequency', width: 190 },
    { title: t('views.system.timming.kaf0eeb'), key: 'next_run_at', width: 160 },
    { title: t('views.system.timming.k4e4b9e'), key: 'last_run', width: 220 },
    { title: t('views.common.status'), key: 'status', width: 90 },
    { title: t('views.common.action'), key: 'action', width: 170, fixed: 'right' as const },
  ])

  function asCustom(record: Record<string, unknown>): CustomScheduleTask {
    return record as unknown as CustomScheduleTask
  }

  const intervalBelowMinute = computed(() => {
    const sec = Number(customForm.interval_sec || 0)
    return Number.isInteger(sec) && sec >= 1 && sec < 60
  })

  function customFrequency(row: CustomScheduleTask): string {
    if (row.schedule_type === 'interval') {
      return row.weeks
        ? t('views.system.timming.customIntervalWeeksText', { sec: row.interval_sec ?? '—', weeks: row.weeks })
        : t('views.system.timming.customIntervalText', { sec: row.interval_sec ?? '—' })
    }
    return t('views.system.timming.customWeeklyText', { weeks: row.weeks || '—', hours: row.hours || '—' })
  }

  async function loadCustom() {
    customLoading.value = true
    try {
      const [{ items }, types] = await Promise.all([
        fetchCustomScheduleTasks({ page: 1, per_page: 100 }),
        fetchCustomScheduleActionTypes(),
      ])
      customRows.value = items
      actionTypes.value = types
      customSelected.value = customSelected.value.filter((id) => items.some((row) => row.id === id))
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      customLoading.value = false
    }
  }

  function resetCustomForm() {
    Object.assign(customForm, {
      name: '',
      description: '',
      action_type: actionTypes.value[0]?.action_type || '',
      paramText: '',
      schedule_type: 'interval',
      interval_sec: '3600',
      weeks: '',
      hours: '',
      status: '1',
    })
  }

  function openCustomCreate() {
    customEditId.value = null
    resetCustomForm()
    customOpen.value = true
  }

  function openCustomEdit(row: CustomScheduleTask) {
    customEditId.value = row.id
    Object.assign(customForm, {
      name: row.name || '',
      description: row.description || '',
      action_type: row.action_type || '',
      paramText: row.param && Object.keys(row.param).length ? JSON.stringify(row.param) : '',
      schedule_type: (row.schedule_type === 'weekly_hourly' ? 'weekly_hourly' : 'interval') as
        | 'interval'
        | 'weekly_hourly',
      interval_sec: row.interval_sec ? String(row.interval_sec) : '3600',
      weeks: row.weeks || '',
      hours: row.hours || '',
      status: String(row.status ?? 1),
    })
    customOpen.value = true
  }

  async function submitCustom() {
    if (!customForm.name.trim()) {
      message.warning(t('views.system.timming.customNameRequired'))
      return
    }
    if (!customForm.action_type) {
      message.warning(t('views.system.timming.customActionRequired'))
      return
    }
    let param: Record<string, unknown> = {}
    try {
      param = parseCustomScheduleParam(customForm.paramText)
    } catch {
      message.warning(t('views.system.timming.customParamInvalid'))
      return
    }
    const body: Record<string, unknown> = {
      name: customForm.name.trim(),
      description: customForm.description.trim(),
      action_type: customForm.action_type,
      param,
      schedule_type: customForm.schedule_type,
      status: Number(customForm.status) as 0 | 1,
    }
    if (customForm.schedule_type === 'interval') {
      const sec = Number(customForm.interval_sec || 0)
      if (!Number.isInteger(sec) || sec < CUSTOM_SCHEDULE_INTERVAL_MIN || sec > CUSTOM_SCHEDULE_INTERVAL_MAX) {
        message.warning(
          t('views.system.timming.customIntervalInvalid', {
            min: CUSTOM_SCHEDULE_INTERVAL_MIN,
            max: CUSTOM_SCHEDULE_INTERVAL_MAX,
          }),
        )
        return
      }
      body.interval_sec = sec
      // 另一组字段显式置空：编辑时从「按周几与小时」切过来，库里旧的 hours 不能参与校验。
      body.weeks = customForm.weeks.trim() || null
      body.hours = null
    } else {
      const weeks = customForm.weeks.trim()
      const hours = customForm.hours.trim()
      if (!weeks || !hours) {
        message.warning(t('views.system.timming.customWeeklyRequired'))
        return
      }
      body.interval_sec = null
      body.weeks = weeks
      body.hours = hours
    }
    customSaving.value = true
    try {
      if (customEditId.value) {
        await updateCustomScheduleTask(customEditId.value, body)
        message.success(t('views.system.timming.customUpdated'))
      } else {
        await createCustomScheduleTask(body)
        message.success(t('views.system.timming.customCreated'))
      }
      customOpen.value = false
      await loadCustom()
    } catch (e) {
      const dup = e instanceof ApiError && e.error === 'custom_schedule_task_name_duplicate'
      message.error(dup ? t('views.system.timming.customNameDuplicate') : e instanceof Error ? e.message : t('views.system.timming.customSaveFailed'))
    } finally {
      customSaving.value = false
    }
  }

  async function runCustom(row: CustomScheduleTask) {
    try {
      const res = await runCustomScheduleTask(row.id)
      message.success(
        res?.queued
          ? t('views.system.timming.customQueued')
          : t('views.system.timming.customRunFailed'),
      )
      await loadCustom()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.system.timming.customRunFailed'))
    }
  }

  function onCustomSelect(keys: (string | number)[]) {
    customSelected.value = keys.map((key) => Number(key))
  }

  async function batchCustomStatus(status: 0 | 1) {
    if (!customSelected.value.length) {
      return
    }
    try {
      const count = await setCustomScheduleTasksStatus(customSelected.value, status)
      message.success(t('views.system.timming.customBatchDone', { count }))
      await loadCustom()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
    }
  }

  async function toggleCustom(row: CustomScheduleTask, checked: boolean) {
    customToggling.value = row.id
    try {
      await setCustomScheduleTasksStatus([row.id], checked ? 1 : 0)
      await loadCustom()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
    } finally {
      customToggling.value = null
    }
  }

  function removeCustom(row: CustomScheduleTask) {
    Modal.confirm({
      title: t('views.common.delete'),
      content: t('views.system.timming.customConfirmDelete', { name: row.name }),
      okType: 'danger',
      onOk: async () => {
        try {
          await deleteCustomScheduleTask(row.id)
          message.success(t('views.common.deleteSuccess'))
          await loadCustom()
        } catch (e) {
          message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
        }
      },
    })
  }

  onMounted(() => {
    load()
    loadCustom()
  })
</script>

<style lang="less" scoped>
  .mac-timming__section-title {
    color: var(--mac-admin-ink);
    font-weight: 600;
    font-size: 14px;
  }

  .mac-timming__danger {
    color: #ff4d4f;
  }

  .mac-timming__empty {
    margin: 12px 0;
  }

  .mac-timming__toolbar {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    gap: 12px;
    margin-bottom: 12px;
  }

  .mac-timming__hint {
    color: var(--mac-admin-muted);
    font-size: var(--mac-admin-font-size-sm);
  }

  .mac-timming__time {
    margin-left: 8px;
    color: var(--mac-admin-muted);
    font-size: var(--mac-admin-font-size-sm);
  }

  .mac-timming__muted {
    color: var(--mac-admin-muted);
  }

  .mac-timming__output {
    display: inline-block;
    max-width: 100%;
    overflow: hidden;
    color: var(--mac-admin-muted);
    text-overflow: ellipsis;
    white-space: nowrap;
    vertical-align: bottom;
  }
</style>
