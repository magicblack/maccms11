<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <div class="mac-sign-milestone__toolbar">
      <div class="mac-flex-wrap mac-sign-milestone__filters">
        <a-select
          v-model:value="filters.status"
          allow-clear
          :placeholder="$t('views.sign_milestone.selectStatus')"
          style="width: 120px"
          :options="statusOptions"
          data-testid="sign-milestone-filter-status"
        />
        <a-button type="primary" data-testid="sign-milestone-search-btn" @click="search">{{ $t('views.common.search') }}</a-button>
      </div>

      <div class="mac-flex-wrap mac-sign-milestone__actions">
        <a-button type="primary" data-testid="sign-milestone-add-btn" @click="openCreate">
          <template #icon><PlusOutlined /></template>
          {{ $t('views.common.add') }}
        </a-button>
        <a-button
          danger
          data-testid="sign-milestone-batch-del-btn"
          :disabled="!selectedKeys.length"
          @click="batchRemove"
        >
          {{ $t('views.sign_milestone.deleteCheck') }}
        </a-button>
        <a-dropdown :disabled="!selectedKeys.length">
          <a-button data-testid="sign-milestone-batch-status-btn">{{ $t('views.sign_milestone.batchStatus') }}</a-button>
          <template #overlay>
            <a-menu @click="onBatchStatusMenu">
              <a-menu-item key="1">{{ $t('views.sign_milestone.k30e8d1') }}</a-menu-item>
              <a-menu-item key="0">{{ $t('views.sign_milestone.ka724d9') }}</a-menu-item>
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
      row-key="milestone_id"
      size="small"
      :scroll="{ x: 900 }"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'milestone_days'">
          {{ $t('views.sign_milestone.kbc7616') }}{{ record.milestone_days }}{{ $t('views.sign_milestone.day') }}
        </template>
        <template v-else-if="column.key === 'milestone_points'">
          <a-tag color="green">+{{ record.milestone_points }}</a-tag>
        </template>
        <template v-else-if="column.key === 'milestone_status'">
          <a-tag :color="Number(record.milestone_status) === 1 ? 'green' : 'default'">
            {{ Number(record.milestone_status) === 1 ? $t('views.sign_milestone.kfd6e80') : $t('views.sign_milestone.statusDisabled') }}
          </a-tag>
        </template>
        <template v-else-if="column.key === 'milestone_time_add'">
          {{ formatTime(record.milestone_time_add) }}
        </template>
        <template v-else-if="column.key === 'action'">
          <a-space size="small">
            <a data-testid="sign-milestone-edit-link" @click="openEdit((record as EditableMilestone))">{{ $t('views.common.edit') }}</a>
            <a class="mac-sign-milestone__danger" @click="removeOne((record as EditableMilestone))">{{ $t('views.common.delete') }}</a>
          </a-space>
        </template>
      </template>
    </a-table>

    <a-drawer
      v-model:open="drawerOpen"
      :title="editModel.milestone_id ? $t('views.sign_milestone.editMilestone') : $t('views.sign_milestone.addMilestone')"
      width="520"
      destroy-on-close
      @close="resetDrawer"
    >
      <a-form layout="vertical" :model="editModel" data-testid="sign-milestone-edit-form">
        <a-form-item :label="$t('views.common.name')" required>
          <a-input
            v-model:value="editModel.milestone_name"
            :maxlength="100"
            :placeholder="$t('views.sign_milestone.kd8581c')"
            data-testid="sign-milestone-name"
          />
        </a-form-item>
        <a-form-item :label="$t('views.sign_milestone.k175553')" required>
          <a-input
            v-model:value="editModel.milestone_days"
            type="number"
            min="1"
            style="width: 160px"
            data-testid="sign-milestone-days"
          />
          <div class="mac-sign-milestone__hint">{{ $t('views.sign_milestone.k1d324a') }}</div>
        </a-form-item>
        <a-form-item :label="$t('views.sign_milestone.kd7e49f')" required>
          <a-input
            v-model:value="editModel.milestone_points"
            type="number"
            min="1"
            style="width: 160px"
            data-testid="sign-milestone-points"
          />
        </a-form-item>
        <a-form-item :label="$t('views.common.sort')">
          <a-input
            v-model:value="editModel.milestone_sort"
            type="number"
            min="0"
            style="width: 160px"
            data-testid="sign-milestone-sort"
          />
        </a-form-item>
        <a-form-item :label="$t('views.common.status')">
          <a-radio-group v-model:value="editModel.milestone_status" data-testid="sign-milestone-status">
            <a-radio :value="1">{{ $t('views.sign_milestone.kfd6e80') }}</a-radio>
            <a-radio :value="0">{{ $t('views.common.disable') }}</a-radio>
          </a-radio-group>
        </a-form-item>
      </a-form>
      <template #footer>
        <a-space>
          <a-button @click="drawerOpen = false">{{ $t('views.common.cancel') }}</a-button>
          <a-button
            type="primary"
            data-testid="sign-milestone-save-btn"
            :loading="saving"
            @click="submitDrawer"
          >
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
    MILESTONE_STATUS_OPTIONS,
    deleteSignMilestones,
    fetchSignMilestoneInfo,
    fetchSignMilestoneList,
    patchSignMilestoneStatus,
    saveSignMilestone,
    type SignMilestoneRow,
  } from '@/api/signMilestone'
  import { formatDate } from '@/utils/common'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'SignMilestoneIndexPage' })

  type EditableMilestone = SignMilestoneRow & {
    milestone_days: number
    milestone_points: number
    milestone_sort: number
    milestone_status: number
  }

  const pageTitle = computed(() => t('views.sign_milestone.k12ef6d'))
  const loading = ref(false)
  const saving = ref(false)
  const rows = ref<EditableMilestone[]>([])
  const selectedKeys = ref<number[]>([])
  const drawerOpen = ref(false)

  const filters = reactive({
    status: undefined as string | undefined,
  })

  const pager = reactive({
    page: 1,
    limit: 20,
    total: 0,
  })

  const editModel = reactive({
    milestone_id: 0,
    milestone_name: '',
    milestone_days: '1',
    milestone_points: '10',
    milestone_sort: '0',
    milestone_status: 1,
  })

  const statusOptions = MILESTONE_STATUS_OPTIONS

  const columns = computed(() => [
    { title: 'ID', dataIndex: 'milestone_id', key: 'milestone_id', width: 72 },
    { title: t('views.common.name'), dataIndex: 'milestone_name', key: 'milestone_name' },
    { title: t('views.sign_milestone.k175553'), key: 'milestone_days', width: 140 },
    { title: t('views.sign_milestone.kd7e49f'), key: 'milestone_points', width: 110 },
    { title: t('views.common.sort'), dataIndex: 'milestone_sort', key: 'milestone_sort', width: 80 },
    { title: t('views.common.status'), key: 'milestone_status', width: 90 },
    { title: t('views.sign_milestone.addTime'), key: 'milestone_time_add', width: 170 },
    { title: t('views.common.action'), key: 'action', width: 120, fixed: 'right' as const },
  ])

  const pagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.limit,
    total: pager.total,
    showSizeChanger: true,
    showTotal: (n) => t('views.sign_milestone.total', { n }),
  }))

  const rowSelection = computed(() => ({
    selectedRowKeys: selectedKeys.value,
    onChange: (keys: (string | number)[]) => {
      selectedKeys.value = keys.map((k) => Number(k))
    },
  }))

  function normalizeRow(row: SignMilestoneRow): EditableMilestone {
    return {
      ...row,
      milestone_days: Number(row.milestone_days || 0),
      milestone_points: Number(row.milestone_points || 0),
      milestone_sort: Number(row.milestone_sort || 0),
      milestone_status: Number(row.milestone_status ?? 1),
    }
  }

  function formatTime(ts: number | string | undefined) {
    const n = Number(ts || 0)
    if (!n) return '-'
    return formatDate(n * 1000)
  }

  async function load() {
    loading.value = true
    try {
      const data = await fetchSignMilestoneList({
        page: pager.page,
        limit: pager.limit,
        status: filters.status,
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
    editModel.milestone_id = 0
    editModel.milestone_name = ''
    editModel.milestone_days = '1'
    editModel.milestone_points = '10'
    editModel.milestone_sort = '0'
    editModel.milestone_status = 1
  }

  async function openCreate() {
    resetDrawer()
    try {
      const data = await fetchSignMilestoneInfo()
      Object.assign(editModel, normalizeRow({ ...(data.info as SignMilestoneRow), milestone_id: 0 }))
    } catch {
      /* 使用默认空表单 */
    }
    drawerOpen.value = true
  }

  async function openEdit(record: EditableMilestone) {
    resetDrawer()
    try {
      const data = await fetchSignMilestoneInfo(record.milestone_id)
      Object.assign(editModel, normalizeRow(data.info as SignMilestoneRow))
    } catch {
      Object.assign(editModel, { ...record })
    }
    drawerOpen.value = true
  }

  async function submitDrawer() {
    if (!String(editModel.milestone_name || '').trim()) {
      message.warning(t('views.sign_milestone.pleaseFillName'))
      return
    }
    if (Number(editModel.milestone_days) < 1) {
      message.warning(t('views.sign_milestone.k9ca982'))
      return
    }
    if (Number(editModel.milestone_points) < 1) {
      message.warning(t('views.sign_milestone.k3bd4bc'))
      return
    }
    saving.value = true
    try {
      await saveSignMilestone({ ...editModel })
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
      title: t('views.sign_milestone.k917553'),
      okType: 'danger',
      onOk: async () => {
        await deleteSignMilestones(ids)
        message.success(t('views.common.deleteSuccess'))
        await load()
      },
    })
  }

  function removeOne(record: EditableMilestone) {
    Modal.confirm({
      title: t('views.sign_milestone.confirmDeleteMilestone', {
        n: record.milestone_days,
      }),
      okType: 'danger',
      onOk: async () => {
        await deleteSignMilestones([record.milestone_id])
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
      await patchSignMilestoneStatus(ids, status)
      message.success(t('views.sign_milestone.setSuccess'))
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.sign_milestone.setFailed'))
    }
  }

  onMounted(load)
</script>

<style lang="less" scoped>
  .mac-sign-milestone__toolbar {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 12px;
  }

  .mac-sign-milestone__hint {
    margin-top: 6px;
    color: rgba(0, 0, 0, 0.45);
    font-size: 12px;
  }

  .mac-sign-milestone__danger {
    color: #ff4d4f;
  }
</style>
