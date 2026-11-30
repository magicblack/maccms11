<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <div class="mac-task__toolbar">
      <div class="mac-flex-wrap mac-task__filters">
        <a-select
          v-model:value="filters.status"
          allow-clear
          :placeholder="$t('views.common.status')"
          style="width: 120px"
          :options="statusOptions"
          data-testid="task-filter-status"
        />
        <a-select
          v-model:value="filters.type"
          allow-clear
          :placeholder="$t('views.task.taskType')"
          style="width: 120px"
          :options="typeOptions"
          data-testid="task-filter-type"
        />
        <a-input
          v-model:value="filters.wd"
          allow-clear
          :placeholder="$t('views.task.kda66bc')"
          style="width: 220px"
          data-testid="task-search-input"
          @press-enter="search"
        />
        <a-button type="primary" data-testid="task-search-btn" @click="search">{{ $t('views.common.search') }}</a-button>
      </div>

      <div class="mac-flex-wrap mac-task__actions">
        <a-button type="primary" data-testid="task-add-btn" @click="openCreate">
          <template #icon><PlusOutlined /></template>
          {{ $t('views.common.add') }}
        </a-button>
        <a-button
          danger
          data-testid="task-batch-del-btn"
          :disabled="!selectedKeys.length"
          @click="batchRemove"
        >
          {{ $t('views.task.deleteCheck') }}
        </a-button>
        <a-dropdown :disabled="!selectedKeys.length">
          <a-button data-testid="task-batch-status-btn">{{ $t('views.task.batchStatus') }}</a-button>
          <template #overlay>
            <a-menu @click="onBatchStatusMenu">
              <a-menu-item key="1">{{ $t('views.task.k30e8d1') }}</a-menu-item>
              <a-menu-item key="0">{{ $t('views.task.ka724d9') }}</a-menu-item>
            </a-menu>
          </template>
        </a-dropdown>
      </div>
    </div>

    <a-table
      :columns="columns"
      :data-source="rows"
      :pagination="pagination"
      :row-selection="rowSelection"
      row-key="task_id"
      size="small"
      :scroll="{ x: 980 }"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'task_type'">
          <a-tag :color="Number(record.task_type) === 1 ? 'blue' : 'orange'">
            {{ Number(record.task_type) === 1 ? $t('views.task.typeDaily') : $t('views.task.typeNovice') }}
          </a-tag>
        </template>
        <template v-else-if="column.key === 'task_action'">
          <code>{{ record.task_action }}</code>
        </template>
        <template v-else-if="column.key === 'task_status'">
          <a-tag :color="Number(record.task_status) === 1 ? 'green' : 'default'">
            {{ Number(record.task_status) === 1 ? $t('views.task.kfd6e80') : $t('views.common.disable') }}
          </a-tag>
        </template>
        <template v-else-if="column.key === 'action'">
          <a-space size="small">
            <a data-testid="task-edit-link" @click="openEdit((record as EditableTask))">{{ $t('views.common.edit') }}</a>
            <a class="mac-task__danger" @click="removeOne((record as EditableTask))">{{ $t('views.common.delete') }}</a>
          </a-space>
        </template>
      </template>
    </a-table>

    <a-drawer
      v-model:open="drawerOpen"
      :title="editModel.task_id ? $t('views.task.editTask') : $t('views.task.addTask')"
      width="640"
      destroy-on-close
      @close="resetDrawer"
    >
      <a-form layout="vertical" :model="editModel" data-testid="task-edit-form">
        <a-form-item :label="$t('views.task.taskType')" required>
          <div data-testid="task-type" :data-option-labels="typeOptions.map((o) => o.label).join('|')">
            <a-select v-model:value="editModel.task_type" :options="typeOptions" style="width: 100%" />
          </div>
        </a-form-item>
        <a-form-item :label="$t('views.task.ka0d9d4')" required>
          <a-input
            v-model:value="editModel.task_action"
            :readonly="!!editModel.task_id"
            :placeholder="$t('views.task.k856dad')"
            data-testid="task-action"
          />
          <div class="mac-task__hint">{{ $t('views.task.kfe3de9') }}</div>
        </a-form-item>
        <a-form-item :label="$t('views.task.taskName')" required>
          <a-input v-model:value="editModel.task_name" data-testid="task-name" />
        </a-form-item>
        <a-form-item :label="$t('views.task.taskDesc')">
          <a-input v-model:value="editModel.task_desc" data-testid="task-desc" />
        </a-form-item>
        <a-row :gutter="12">
          <a-col :span="8">
            <a-form-item :label="$t('views.task.kd7e49f')">
              <a-input-number
                v-model:value="editModel.task_points"
                :min="0"
                style="width: 100%"
                data-testid="task-points"
              />
            </a-form-item>
          </a-col>
          <a-col :span="8">
            <a-form-item :label="$t('views.task.k880e46')">
              <a-input-number
                v-model:value="editModel.task_target"
                :min="1"
                style="width: 100%"
                data-testid="task-target"
              />
            </a-form-item>
          </a-col>
          <a-col :span="8">
            <a-form-item :label="$t('views.common.sort')">
              <a-input-number
                v-model:value="editModel.task_sort"
                :min="0"
                style="width: 100%"
                data-testid="task-sort"
              />
            </a-form-item>
          </a-col>
        </a-row>
        <a-form-item :label="$t('views.common.status')">
          <a-radio-group v-model:value="editModel.task_status" data-testid="task-status">
            <a-radio :value="1">{{ $t('views.task.kfd6e80') }}</a-radio>
            <a-radio :value="0">{{ $t('views.common.disable') }}</a-radio>
          </a-radio-group>
        </a-form-item>
        <template v-if="i18nLangs.length">
          <a-divider orientation="left">{{ $t('views.task.i18nTitle') }}</a-divider>
          <div class="mac-task__hint">{{ $t('views.task.i18nTip') }}</div>
          <a-tabs v-model:active-key="i18nLang" size="small" data-testid="task-i18n-tabs">
            <a-tab-pane v-for="lang in i18nLangs" :key="lang.code" :tab="lang.label">
              <a-form-item :label="$t('views.task.taskName')">
                <a-input v-model:value="i18nDraft[lang.code].name" :maxlength="100" :data-testid="`task-i18n-name-${lang.code}`" />
              </a-form-item>
              <a-form-item :label="$t('views.task.taskDesc')">
                <a-input v-model:value="i18nDraft[lang.code].description" :maxlength="255" :data-testid="`task-i18n-desc-${lang.code}`" />
              </a-form-item>
            </a-tab-pane>
          </a-tabs>
        </template>
      </a-form>
      <template #footer>
        <a-space>
          <a-button @click="drawerOpen = false">{{ $t('views.common.cancel') }}</a-button>
          <a-button type="primary" data-testid="task-save-btn" :loading="saving" @click="submitDrawer">
            {{ $t('views.common.save') }}
          </a-button>
        </a-space>
      </template>
    </a-drawer>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import { Modal, message } from 'ant-design-vue'
  import type { MenuInfo } from 'ant-design-vue/es/menu/src/interface'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import { PlusOutlined } from '@ant-design/icons-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import {
    TASK_STATUS_OPTIONS,
    TASK_TYPE_OPTIONS,
    deleteTasks,
    fetchTaskInfo,
    fetchTaskList,
    patchTaskStatus,
    saveTask,
    type TaskI18nEntry,
    type TaskRow,
  } from '@/api/task'
  import { TYPE_I18N_LANGS } from '@/api/type'
  import { fetchContentLangs } from '@/api/vodConfig'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'TaskIndexPage' })

  type EditableTask = TaskRow & {
    task_type: number
    task_points: number
    task_target: number
    task_sort: number
    task_status: number
  }

  const pageTitle = computed(() => t('views.task.taskManage'))
  const loading = ref(false)
  const saving = ref(false)
  const rows = ref<EditableTask[]>([])
  const selectedKeys = ref<number[]>([])
  const drawerOpen = ref(false)

  const filters = reactive({
    status: undefined as string | undefined,
    type: undefined as string | undefined,
    wd: '',
  })

  const editModel = reactive({
    task_id: 0,
    task_type: 1,
    task_name: '',
    task_desc: '',
    task_icon: '',
    task_action: '',
    task_points: 0,
    task_target: 1,
    task_sort: 0,
    task_status: 1,
  })

  /** 译文语言：站点已启用的内容语言里除默认语言外的（v10 `content_lang_enabled`，默认语言以主表为准） */
  const i18nLangs = ref<{ code: string; label: string }[]>([])
  const i18nLang = ref('')
  const i18nDraft = reactive<Record<string, TaskI18nEntry>>(
    Object.fromEntries(TYPE_I18N_LANGS.map((l) => [l.code, { name: '', description: '' }])),
  )

  async function loadI18nLangs() {
    const cfg = await fetchContentLangs()
    i18nLangs.value = TYPE_I18N_LANGS.filter((l) => l.code !== cfg.default && cfg.enabled.includes(l.code)).map((l) => ({ ...l }))
    i18nLang.value = i18nLangs.value[0]?.code || ''
  }

  function resetI18nDraft(src: Record<string, TaskI18nEntry> = {}) {
    for (const l of TYPE_I18N_LANGS) {
      i18nDraft[l.code] = { name: src[l.code]?.name || '', description: src[l.code]?.description || '' }
    }
  }

  const pager = reactive({
    page: 1,
    limit: 20,
    total: 0,
  })

  const statusOptions = computed(() =>
    TASK_STATUS_OPTIONS.map((o) => ({ ...o, label: o.value === '1' ? t('views.task.kfd6e80') : t('views.common.disable') })),
  )
  const typeOptions = computed(() =>
    TASK_TYPE_OPTIONS.map((o) => ({
      label: Number(o.value) === 1 ? t('views.task.typeDaily') : t('views.task.typeNovice'),
      value: Number(o.value),
    })),
  )

  const columns = computed(() => [
    { title: 'ID', dataIndex: 'task_id', key: 'task_id', width: 72 },
    { title: t('views.task.type'), key: 'task_type', width: 100 },
    { title: t('views.common.name'), dataIndex: 'task_name', key: 'task_name' },
    { title: t('views.task.k45235f'), key: 'task_action', width: 140 },
    { title: t('views.task.points'), dataIndex: 'task_points', key: 'task_points', width: 80 },
    { title: t('views.task.k73e825'), dataIndex: 'task_target', key: 'task_target', width: 80 },
    { title: t('views.common.sort'), dataIndex: 'task_sort', key: 'task_sort', width: 72 },
    { title: t('views.common.status'), key: 'task_status', width: 88 },
    { title: t('views.common.action'), key: 'action', width: 120, fixed: 'right' as const },
  ])

  const pagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.limit,
    total: pager.total,
    showSizeChanger: true,
    showTotal: (n) => t('views.task.totalCount', { n }),
  }))

  const rowSelection = computed(() => ({
    selectedRowKeys: selectedKeys.value,
    onChange: (keys: (string | number)[]) => {
      selectedKeys.value = keys.map((k) => Number(k))
    },
  }))

  function normalizeRow(row: TaskRow): EditableTask {
    return {
      ...row,
      task_id: Number(row.task_id),
      task_type: Number(row.task_type || 1),
      task_name: String(row.task_name || ''),
      task_desc: String(row.task_desc || ''),
      task_action: String(row.task_action || ''),
      task_points: Number(row.task_points || 0),
      task_target: Number(row.task_target || 1),
      task_sort: Number(row.task_sort || 0),
      task_status: Number(row.task_status ?? 1),
    }
  }

  async function load() {
    loading.value = true
    try {
      const data = await fetchTaskList({
        page: pager.page,
        limit: pager.limit,
        status: filters.status,
        type: filters.type,
        wd: filters.wd.trim(),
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

  function onTableChange(pag: TablePaginationConfig) {
    pager.page = pag.current || 1
    pager.limit = pag.pageSize || 20
    load()
  }

  function resetDrawer() {
    resetI18nDraft()
    editModel.task_id = 0
    editModel.task_type = 1
    editModel.task_name = ''
    editModel.task_desc = ''
    editModel.task_icon = ''
    editModel.task_action = ''
    editModel.task_points = 0
    editModel.task_target = 1
    editModel.task_sort = 0
    editModel.task_status = 1
  }

  function openCreate() {
    resetDrawer()
    drawerOpen.value = true
  }

  async function openEdit(record: EditableTask) {
    resetDrawer()
    try {
      const data = await fetchTaskInfo(record.task_id)
      const info = normalizeRow(data.info as TaskRow)
      resetI18nDraft(data.i18n)
      Object.assign(editModel, {
        task_id: info.task_id,
        task_type: info.task_type,
        task_name: info.task_name,
        task_desc: info.task_desc,
        task_icon: String(info.task_icon || ''),
        task_action: info.task_action,
        task_points: info.task_points,
        task_target: info.task_target,
        task_sort: info.task_sort,
        task_status: info.task_status,
      })
    } catch {
      Object.assign(editModel, record)
    }
    drawerOpen.value = true
  }

  async function submitDrawer() {
    if (!String(editModel.task_name || '').trim()) {
      message.warning(t('views.task.pleaseFillTaskName'))
      return
    }
    if (!String(editModel.task_action || '').trim()) {
      message.warning(t('views.task.k98f1b4'))
      return
    }
    saving.value = true
    try {
      const i18n = Object.fromEntries(i18nLangs.value.map((l) => [l.code, i18nDraft[l.code]]))
      await saveTask({
        task_id: editModel.task_id || undefined,
        task_type: editModel.task_type,
        task_name: editModel.task_name,
        task_desc: editModel.task_desc,
        task_icon: editModel.task_icon,
        task_action: editModel.task_action,
        task_points: editModel.task_points,
        task_target: editModel.task_target,
        task_sort: editModel.task_sort,
        task_status: editModel.task_status,
      }, i18n)
      message.success(t('views.common.saveSuccess'))
      drawerOpen.value = false
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
    } finally {
      saving.value = false
    }
  }

  function batchRemove() {
    const ids = [...selectedKeys.value]
    if (!ids.length) return
    Modal.confirm({
      title: t('views.task.confirmDeleteSelectedTask'),
      okType: 'danger',
      onOk: async () => {
        await deleteTasks(ids)
        message.success(t('views.common.deleteSuccess'))
        await load()
      },
    })
  }

  function removeOne(record: EditableTask) {
    Modal.confirm({
      title: t('views.task.keee9dd'),
      okType: 'danger',
      onOk: async () => {
        await deleteTasks([record.task_id])
        message.success(t('views.common.deleteSuccess'))
        await load()
      },
    })
  }

  async function onBatchStatusMenu(info: MenuInfo) {
    const status = String(info.key) as '0' | '1'
    const ids = [...selectedKeys.value]
    if (!ids.length) return
    try {
      await patchTaskStatus(ids, status)
      message.success(t('views.common.operateSuccess'))
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
    }
  }

  onMounted(() => {
    load()
    loadI18nLangs()
  })
</script>

<style lang="less" scoped>
  .mac-task__toolbar {
    display: flex;
    flex-wrap: wrap;
    gap: 12px;
    justify-content: space-between;
    margin-bottom: 12px;
  }

  .mac-task__danger {
    color: #ff4d4f;
  }

  .mac-task__hint {
    margin-top: 4px;
    color: rgb(0 0 0 / 45%);
    font-size: 12px;
  }
</style>
