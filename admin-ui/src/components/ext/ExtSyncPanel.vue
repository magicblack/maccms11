<!--
  面板组件：原独立页面收敛而来，由宿主页面的按钮 + 抽屉打开（不再单独占菜单项）。
-->
<template>
  <div class="mac-panel">
    <div class="mac-ext-sync__toolbar">
      <a-button type="primary" data-testid="ext-sync-add-btn" @click="openCreate">
        {{ $t('components.panels.extSync.addTask') }}
      </a-button>
    </div>
    <a-table
      :columns="columns"
      :data-source="rows"
      :pagination="pagination"
      row-key="job_id"
      size="small"
      data-testid="ext-sync-table"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'status'">
          <a-tag :color="Number(record.status) === 1 ? 'green' : 'default'">
            {{ Number(record.status) === 1 ? $t('components.panels.common.enabled') : $t('components.panels.common.disabled') }}
          </a-tag>
        </template>
        <template v-else-if="column.key === 'action'">
          <a-space size="small">
            <a data-testid="ext-sync-edit-link" @click="openEdit((record as ExtSyncJobRow))">{{ $t('components.panels.common.edit') }}</a>
            <a class="mac-ext-sync__danger" @click="removeOne((record as ExtSyncJobRow))">{{ $t('components.panels.common.delete') }}</a>
          </a-space>
        </template>
      </template>
    </a-table>

    <a-drawer
      v-model:open="drawerOpen"
      :title="editModel.job_id ? $t('components.panels.extSync.editTask') : $t('components.panels.extSync.addTask')"
      width="520"
      destroy-on-close
    >
      <a-form layout="vertical" :model="editModel" data-testid="ext-sync-form">
        <a-form-item :label="$t('components.panels.extSync.providerCode')" required>
          <a-select
            v-model:value="editModel.provider_code"
            show-search
            :loading="providersLoading"
            :options="providerSelectOptions"
            :placeholder="$t('components.panels.extSync.providerSelectPlaceholder')"
            :filter-option="filterProviderOption"
            data-testid="ext-sync-provider-code"
          />
          <div v-if="!providersLoading && !providerRows.length" class="mac-ext-sync__hint">
            {{ $t('components.panels.extSync.providerSelectEmpty') }}
          </div>
          <div v-else class="mac-ext-sync__hint">
            {{ $t('components.panels.extSync.providerSelectHint') }}
          </div>
        </a-form-item>
        <a-form-item :label="$t('components.panels.extSync.jobType')">
          <a-input v-model:value="editModel.type" placeholder="feed_recent" data-testid="ext-sync-type" />
        </a-form-item>
        <a-form-item :label="$t('components.panels.extSync.intervalSec')">
          <a-input
              v-model:value="editModel.interval_sec"
              style="width: 160px"
              data-testid="ext-sync-interval"
              placeholder="60–2592000"
            />
        </a-form-item>
        <a-form-item :label="$t('components.panels.common.status')">
          <a-radio-group v-model:value="editModel.status" data-testid="ext-sync-status">
            <a-radio :value="1">{{ $t('components.panels.common.enabled') }}</a-radio>
            <a-radio :value="0">{{ $t('components.panels.common.disabled') }}</a-radio>
          </a-radio-group>
        </a-form-item>
        <a-form-item :label="$t('components.panels.extSync.paramJson')">
          <a-textarea v-model:value="editModel.param_json" :rows="4" data-testid="ext-sync-param" />
        </a-form-item>
      </a-form>
      <template #footer>
        <a-space>
          <a-button @click="drawerOpen = false">{{ $t('components.panels.common.cancel') }}</a-button>
          <a-button type="primary" data-testid="ext-sync-save-btn" :loading="saving" @click="submitDrawer">
            {{ $t('components.panels.common.save') }}
          </a-button>
        </a-space>
      </template>
    </a-drawer>
  </div>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import { Modal, message } from 'ant-design-vue'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import { deleteExtSyncJobs, fetchExtSyncJobList, saveExtSyncJob, type ExtSyncJobRow } from '@/api/extSync'
  import { fetchResourceHubProviders, type ResourceHubProviderRow } from '@/api/resourceHub'
  import { useI18n } from '@/hooks/useI18n'

  defineOptions({ name: 'ExtSyncPanel' })

  const { t } = useI18n()

  const loading = ref(false)
  const saving = ref(false)
  const providersLoading = ref(false)
  const providerRows = ref<ResourceHubProviderRow[]>([])
  const rows = ref<ExtSyncJobRow[]>([])
  const drawerOpen = ref(false)
  const pager = reactive({ page: 1, limit: 20, total: 0 })
  const editModel = reactive({
    job_id: 0,
    provider_code: '',
    type: 'feed_recent',
    status: 1,
    interval_sec: 3600,
    param_json: '',
  })
  const columns = computed(() => [
    { title: 'ID', dataIndex: 'job_id', key: 'job_id', width: 72 },
    { title: t('components.panels.extSync.colProvider'), dataIndex: 'provider_code', key: 'provider_code', width: 140 },
    { title: t('components.panels.common.type'), dataIndex: 'type', key: 'type', width: 120 },
    { title: t('components.panels.extSync.colInterval'), dataIndex: 'interval_sec', key: 'interval_sec', width: 100 },
    { title: t('components.panels.extSync.colRetry'), dataIndex: 'retry', key: 'retry', width: 72 },
    { title: t('components.panels.common.status'), key: 'status', width: 88 },
    { title: t('components.panels.common.action'), key: 'action', width: 120 },
  ])
  const pagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.limit,
    total: pager.total,
    showSizeChanger: true,
    showTotal: (total) => t('components.panels.common.totalCount', { n: total }),
  }))

  const providerSelectOptions = computed(() => {
    const opts = providerRows.value.map((p) => ({
      value: p.code,
      label: providerOptionLabel(p),
    }))
    const code = editModel.provider_code.trim()
    if (code && !opts.some((o) => o.value === code)) {
      opts.unshift({ value: code, label: t('components.panels.extSync.providerOrphan', { code }) })
    }
    return opts
  })

  function providerOptionLabel(p: ResourceHubProviderRow) {
    const disabled =
      Number(p.enabled) === 0
    const base = `${p.name} (${p.code})`
    return disabled ? `${base} · ${t('components.panels.common.disabled')}` : base
  }

  function filterProviderOption(input: string, option?: { label?: string; value?: string }) {
    const q = input.trim().toLowerCase()
    if (!q) return true
    const label = String(option?.label || '').toLowerCase()
    const value = String(option?.value || '').toLowerCase()
    return label.includes(q) || value.includes(q)
  }

  async function loadProviderOptions() {
    providersLoading.value = true
    try {
      const merged: ResourceHubProviderRow[] = []
      let page = 1
      const limit = 100
      for (;;) {
        const data = await fetchResourceHubProviders({ page, limit })
        merged.push(...data.list)
        if (merged.length >= data.total || data.list.length < limit) break
        page += 1
      }
      providerRows.value = merged
    } catch (e) {
      providerRows.value = []
      message.error(e instanceof Error ? e.message : t('components.panels.common.loadFailed'))
    } finally {
      providersLoading.value = false
    }
  }

  async function load() {
    loading.value = true
    try {
      const data = await fetchExtSyncJobList({ page: pager.page, limit: pager.limit })
      rows.value = data.list
      pager.total = data.total
      pager.page = data.page
      pager.limit = data.limit
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('components.panels.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  function onTableChange(pag: TablePaginationConfig) {
    pager.page = pag.current || 1
    pager.limit = pag.pageSize || 20
    load()
  }

  function resetEdit() {
    editModel.job_id = 0
    editModel.provider_code = ''
    editModel.type = 'feed_recent'
    editModel.status = 1
    editModel.interval_sec = 3600
    editModel.param_json = ''
  }

  async function openCreate() {
    resetEdit()
    drawerOpen.value = true
    await loadProviderOptions()
  }

  async function openEdit(record: ExtSyncJobRow) {
    Object.assign(editModel, { ...record })
    drawerOpen.value = true
    await loadProviderOptions()
  }

  async function submitDrawer() {
    if (!editModel.provider_code.trim()) {
      message.warning(t('components.panels.extSync.providerRequired'))
      return
    }
    saving.value = true
    try {
      await saveExtSyncJob({ ...editModel })
      message.success(t('components.panels.common.saveSuccess'))
      drawerOpen.value = false
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('components.panels.common.saveFailed'))
    } finally {
      saving.value = false
    }
  }

  function removeOne(record: ExtSyncJobRow) {
    Modal.confirm({
      title: t('components.panels.extSync.confirmDelete'),
      okType: 'danger',
      onOk: async () => {
        await deleteExtSyncJobs([record.job_id])
        message.success(t('components.panels.common.deleteSuccess'))
        await load()
      },
    })
  }

  onMounted(load)
</script>

<style lang="less" scoped>
  .mac-ext-sync__toolbar {
    margin-bottom: 12px;
  }

  .mac-ext-sync__danger {
    color: #ff4d4f;
  }

  .mac-ext-sync__hint {
    margin-top: 6px;
    color: rgba(0, 0, 0, 0.45);
    font-size: 12px;
    line-height: 1.5;
  }
</style>
