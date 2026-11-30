<template>
  <MacPageShell :loading="appsLoading" :show-footer="false" wide>
    <!-- ：v10 本页是内嵌 Swagger UI 的「API 文档」；第三方应用管理（阶段 15）挪到第二个 tab，内容不变 -->
    <a-tabs v-model:active-key="activeTab" data-testid="apidoc-tabs">
      <a-tab-pane key="doc" :tab="$t('views.system.apidoc.docTab')">
        <ApiDocViewer v-if="activeTab === 'doc'" />
      </a-tab-pane>
      <a-tab-pane key="apps" :tab="$t('views.system.apidoc.appsTab')" />
    </a-tabs>
    <template v-if="activeTab === 'apps'">
    <div class="mac-apidoc__section-title">{{ $t('views.system.apidoc.k869537') }}</div>
    <div class="mac-apidoc__toolbar">
      <a-select
        v-model:value="statusFilter"
        allow-clear
        :placeholder="$t('views.common.status')"
        style="width: 120px"
        :options="appStatusOptions"
        data-testid="openapp-status-filter"
        @change="search"
      />
      <div class="mac-apidoc__retention-row">
        <div class="mac-flex-wrap mac-apidoc__retention">
          <span class="mac-apidoc__retention-label">{{ $t('views.system.apidoc.k5525e6') }}</span>
          <a-input
            v-model:value="retainDays"
            style="width: 88px"
            data-testid="openapp-retention-input"
          />
          <a-button :loading="retentionSaving" data-testid="openapp-retention-save" @click="saveRetention">
            {{ $t('views.common.save') }}
          </a-button>
          <span class="mac-apidoc__hint">{{ $t('views.system.apidoc.retentionHint') }}</span>
        </div>
        <a-button type="primary" data-testid="openapp-add-btn" @click="openCreate">
          <template #icon><PlusOutlined /></template>
          {{ $t('views.system.apidoc.k6638ca') }}
        </a-button>
      </div>
    </div>

    <a-table
      :columns="columns"
      :data-source="rows"
      :pagination="pagination"
      row-key="id"
      size="small"
      :scroll="{ x: 1100 }"
      data-testid="openapp-table"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'app_key'">
          <span class="mac-apidoc__key" :title="record.app_key">{{ record.app_key }}</span>
        </template>
        <template v-else-if="column.key === 'scope'">
          <a-space :size="4">
            <a-tag v-for="s in record.scope" :key="s" color="blue">{{ permissionLabel(s) }}</a-tag>
          </a-space>
        </template>
        <template v-else-if="column.key === 'status'">
          <a-tag :color="Number(record.status) === 1 ? 'green' : 'default'">
            {{ Number(record.status) === 1 ? $t('views.common.enable') : $t('views.common.disable') }}
          </a-tag>
        </template>
        <template v-else-if="column.key === 'daily_quota'">
          {{ Number(record.daily_quota) === 0 ? $t('views.system.apidoc.unlimited') : record.daily_quota }}
        </template>
        <template v-else-if="column.key === 'last_called_at'">
          {{ record.last_called_at || '—' }}
        </template>
        <template v-else-if="column.key === 'action'">
          <a-space size="small">
            <a :data-testid="`openapp-row-${record.id}-edit`" @click="openEdit(asRow(record))">{{ $t('views.common.edit') }}</a>
            <a :data-testid="`openapp-row-${record.id}-usage`" @click="openUsage(asRow(record))">{{ $t('views.system.apidoc.usage') }}</a>
            <a
              :data-testid="`openapp-row-${record.id}-toggle`"
              @click="toggleStatus(asRow(record))"
            >{{ Number(record.status) === 1 ? $t('views.common.disable') : $t('views.common.enable') }}</a>
            <a :data-testid="`openapp-row-${record.id}-reset`" @click="resetSecret(asRow(record))">{{ $t('views.system.apidoc.resetSecret') }}</a>
            <a class="mac-apidoc__danger" :data-testid="`openapp-row-${record.id}-delete`" @click="removeOne(asRow(record))">{{ $t('views.common.delete') }}</a>
          </a-space>
        </template>
      </template>
    </a-table>
    </template>

    <a-modal
      v-model:open="editOpen"
      :title="editModel.id ? $t('views.system.apidoc.editApp') : $t('views.system.apidoc.k6638ca')"
      :width="520"
      destroy-on-close
    >
      <a-form layout="vertical" :model="editModel" data-testid="openapp-form">
        <a-form-item :label="$t('views.common.name')" required>
          <a-input
            v-model:value="editModel.name"
            :maxlength="APP_NAME_MAX_LENGTH"
            :placeholder="$t('views.system.apidoc.k7deb93')"
            data-testid="openapp-name"
          />
        </a-form-item>
        <a-form-item :label="$t('views.system.apidoc.allowAction')" required>
          <a-checkbox-group v-model:value="editModel.scope" data-testid="openapp-perm">
            <a-checkbox v-for="opt in permissionOptions" :key="opt.value" :value="opt.value" :data-testid="`openapp-perm-${opt.value}`">
              {{ opt.label }}
            </a-checkbox>
          </a-checkbox-group>
        </a-form-item>
        <a-form-item :label="$t('views.system.apidoc.k6c91b2')" :extra="$t('views.system.apidoc.k022736')">
          <a-input v-model:value="editModel.daily_quota" style="width: 140px" data-testid="openapp-quota" />
        </a-form-item>
        <a-form-item :label="$t('views.common.remark')">
          <a-textarea
            v-model:value="editModel.remark"
            :maxlength="APP_REMARK_MAX_LENGTH"
            :rows="3"
            :placeholder="$t('views.system.apidoc.k72333f')"
            data-testid="openapp-remark"
          />
        </a-form-item>
      </a-form>
      <template #footer>
        <a-space>
          <a-button @click="editOpen = false">{{ $t('views.common.cancel') }}</a-button>
          <a-button type="primary" data-testid="openapp-save-btn" :loading="saving" @click="submitForm">{{ $t('views.common.save') }}</a-button>
        </a-space>
      </template>
    </a-modal>

    <a-modal
      v-model:open="plainOpen"
      :title="plainTitle"
      :width="560"
      :footer="null"
      destroy-on-close
    >
      <div data-testid="openapp-secret-modal">
        <a-alert
          type="warning"
          show-icon
          :message="$t('views.system.apidoc.k716766')"
          class="mac-apidoc__plain-alert"
        />
        <div class="mac-apidoc__plain-row">
          <span class="mac-apidoc__plain-label">AppKey</span>
          <span class="mac-apidoc__key" data-testid="openapp-appkey-value">{{ plainAppKey }}</span>
          <a-button size="small" data-testid="openapp-appkey-copy" @click="copyValue(plainAppKey)">{{ $t('views.system.apidoc.copy') }}</a-button>
        </div>
        <div class="mac-apidoc__plain-row">
          <span class="mac-apidoc__plain-label">AppSecret</span>
          <span class="mac-apidoc__key" data-testid="openapp-secret-value">{{ plainSecret }}</span>
          <a-button size="small" type="primary" data-testid="openapp-secret-copy" @click="copyValue(plainSecret)">{{ $t('views.system.apidoc.copy') }}</a-button>
        </div>
        <a-button class="mac-apidoc__plain-close" data-testid="openapp-secret-close" @click="plainOpen = false">{{ $t('views.system.apidoc.kf76d08') }}</a-button>
      </div>
    </a-modal>

    <a-modal
      v-model:open="usageOpen"
      :title="usageTitle"
      :width="520"
      :footer="null"
      destroy-on-close
    >
      <div data-testid="openapp-usage-modal">
        <a-radio-group
          v-model:value="usageDays"
          class="mac-apidoc__usage-days"
          data-testid="openapp-usage-days"
          @change="loadUsage"
        >
          <a-radio-button
            v-for="d in APP_USAGE_DAYS_OPTIONS"
            :key="d"
            :value="d"
            :data-testid="`openapp-usage-days-${d}`"
          >{{ $t('views.system.apidoc.usageLastDays', { days: d }) }}</a-radio-button>
        </a-radio-group>
        <a-table
          :columns="usageColumns"
          :data-source="usageRows"
          :loading="usageLoading"
          :pagination="false"
          row-key="date"
          size="small"
          class="mac-apidoc__usage-table"
          data-testid="openapp-usage-table"
        >
          <template #bodyCell="{ column, record }">
            <template v-if="column.key === 'date'">{{ formatUsageDate(record.date) }}</template>
          </template>
        </a-table>
      </div>
    </a-modal>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import { Modal, message } from 'ant-design-vue'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import { PlusOutlined } from '@ant-design/icons-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import ApiDocViewer from '@/components/apidoc/ApiDocViewer.vue'
  import {
    APP_NAME_MAX_LENGTH,
    APP_PERMISSION_OPTIONS,
    APP_REMARK_MAX_LENGTH,
    APP_STATUS_OPTIONS,
    APP_USAGE_DAYS_OPTIONS,
    APP_USAGE_DAYS_DEFAULT,
    createOpenApp,
    deleteOpenApp,
    fetchOpenAppList,
    fetchOpenAppLogConfig,
    fetchOpenAppUsage,
    resetOpenAppSecret,
    saveOpenAppLogConfig,
    updateOpenApp,
    updateOpenAppStatus,
    type OpenAppItem,
    type OpenAppUsagePoint,
  } from '@/api/openapp'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()
  defineOptions({ name: 'SystemApiDocPage' })

  const appsLoading = ref(false)
  const activeTab = ref<'doc' | 'apps'>('doc')

  const rows = ref<OpenAppItem[]>([])
  const statusFilter = ref<number | undefined>(undefined)
  const pager = reactive({ page: 1, limit: 20, total: 0 })

  const retainDays = ref('90')
  const retentionSaving = ref(false)

  const editOpen = ref(false)
  const saving = ref(false)
  const editModel = reactive<{ id: number; name: string; scope: string[]; daily_quota: string; remark: string }>({
    id: 0,
    name: '',
    scope: ['content:read'],
    daily_quota: '0',
    remark: '',
  })

  const plainOpen = ref(false)
  const plainTitle = ref('')
  const plainAppKey = ref('')
  const plainSecret = ref('')

  const usageOpen = ref(false)
  const usageDays = ref<number>(APP_USAGE_DAYS_DEFAULT)
  const usageRows = ref<OpenAppUsagePoint[]>([])
  const usageLoading = ref(false)
  const usageApp = ref<OpenAppItem | null>(null)
  const usageTitle = computed(() =>
    usageApp.value ? t('views.system.apidoc.usageTitle', { name: usageApp.value.name }) : t('views.system.apidoc.usage'),
  )

  const columns = computed(() => [
    { title: 'ID', dataIndex: 'id', key: 'id', width: 72 },
    { title: t('views.common.name'), dataIndex: 'name', key: 'name', width: 160 },
    { title: 'AppKey', key: 'app_key', width: 220 },
    { title: t('views.system.apidoc.permission'), key: 'scope', width: 180 },
    { title: t('views.common.status'), key: 'status', width: 90 },
    { title: t('views.system.apidoc.k6c91b2'), key: 'daily_quota', width: 120 },
    { title: t('views.system.apidoc.ka4f23d'), key: 'last_called_at', width: 170 },
    { title: t('views.common.action'), key: 'action', width: 260, fixed: 'right' as const },
  ])

  const usageColumns = computed(() => [
    { title: t('views.system.apidoc.usageDate'), dataIndex: 'date', key: 'date', width: 140 },
    { title: t('views.system.apidoc.usageCalls'), dataIndex: 'used', key: 'used' },
    { title: t('views.system.apidoc.usageRejected'), dataIndex: 'rejected', key: 'rejected' },
  ])

  const pagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.limit,
    total: pager.total,
    showSizeChanger: true,
    showTotal: (count) => t('views.system.apidoc.totalCount', { total: count }),
  }))

  const asRow = (record: unknown) => record as OpenAppItem

  /** 选项常量来自 api 层（后端契约），文案在本组件按当前语言渲染 */
  const APP_PERM_LABEL_KEYS: Record<string, string> = {
    'content:read': 'views.system.apidoc.permContentRead',
    'content:ingest': 'views.system.apidoc.permContentIngest',
  }

  function permissionLabel(value: string): string {
    const key = APP_PERM_LABEL_KEYS[value]
    if (key) return t(key)
    return APP_PERMISSION_OPTIONS.find((o) => o.value === value)?.label || value
  }

  const permissionOptions = computed(() =>
    APP_PERMISSION_OPTIONS.map((o) => ({ value: o.value, label: permissionLabel(o.value) })),
  )

  const appStatusOptions = computed(() =>
    APP_STATUS_OPTIONS.map((o) => ({
      value: o.value,
      label: Number(o.value) === 1 ? t('views.common.enable') : t('views.common.disable'),
    })),
  )

  async function loadApps() {
    appsLoading.value = true
    try {
      const params: { page: number; per_page: number; status?: number } = {
        page: pager.page,
        per_page: pager.limit,
      }
      if (statusFilter.value !== undefined && statusFilter.value !== null) {
        params.status = statusFilter.value
      }
      const data = await fetchOpenAppList(params)
      rows.value = data.items
      pager.total = data.total
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      appsLoading.value = false
    }
  }

  function search() {
    pager.page = 1
    loadApps()
  }

  function onTableChange(pag: TablePaginationConfig) {
    pager.page = pag.current || 1
    pager.limit = pag.pageSize || 20
    loadApps()
  }

  async function loadRetention() {
    try {
      const cfg = await fetchOpenAppLogConfig()
      retainDays.value = String(cfg.log_retain_days)
    } catch {
      // 配置读取失败不阻塞列表，保持默认回显
    }
  }

  async function saveRetention() {
    const days = Number(retainDays.value)
    if (!Number.isInteger(days) || days < 0 || days > 3650) {
      message.warning(t('views.system.apidoc.k8f52b3'))
      return
    }
    retentionSaving.value = true
    try {
      await saveOpenAppLogConfig(days)
      message.success(t('views.system.apidoc.alreadySave'))
      await loadRetention()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
    } finally {
      retentionSaving.value = false
    }
  }

  function resetForm() {
    editModel.id = 0
    editModel.name = ''
    editModel.scope = ['content:read']
    editModel.daily_quota = '0'
    editModel.remark = ''
  }

  function openCreate() {
    resetForm()
    editOpen.value = true
  }

  function openEdit(record: OpenAppItem) {
    editModel.id = record.id
    editModel.name = record.name
    editModel.scope = [...record.scope]
    editModel.daily_quota = String(record.daily_quota)
    editModel.remark = record.remark
    editOpen.value = true
  }

  async function submitForm() {
    const name = editModel.name.trim()
    if (!name) {
      message.warning(t('views.system.apidoc.pleaseFillName'))
      return
    }
    if (!editModel.scope.length) {
      message.warning(t('views.system.apidoc.k98060b'))
      return
    }
    const quota = Number(editModel.daily_quota)
    if (!Number.isInteger(quota) || quota < 0) {
      message.warning(t('views.system.apidoc.ke877c4'))
      return
    }
    saving.value = true
    try {
      const payload = { name, scope: editModel.scope, daily_quota: quota, remark: editModel.remark.trim() }
      const result = editModel.id ? await updateOpenApp(editModel.id, payload) : await createOpenApp(payload)
      editOpen.value = false
      if (!editModel.id && result) {
        showPlain(t('views.system.apidoc.kdcd110'), result)
      }
      resetForm()
      await loadApps()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
    } finally {
      saving.value = false
    }
  }

  function showPlain(title: string, app: OpenAppItem) {
    plainTitle.value = title
    plainAppKey.value = app.app_key
    plainSecret.value = app.app_secret
    plainOpen.value = true
  }

  async function copyValue(value: string) {
    try {
      await navigator.clipboard.writeText(value)
      message.success(t('views.system.apidoc.k4fb42e'))
    } catch {
      message.error(t('views.system.apidoc.k9b2d71'))
    }
  }

  function toggleStatus(record: OpenAppItem) {
    const enabled = Number(record.status) === 1
    const next = enabled ? 0 : 1
    if (enabled) {
      Modal.confirm({
        title: t('views.system.apidoc.confirmDisableApp', { name: record.name }),
        content: t('views.system.apidoc.k8893eb'),
        onOk: async () => {
          await updateOpenAppStatus(record.id, next)
          message.success(t('views.system.apidoc.alreadyDisable'))
          await loadApps()
        },
      })
      return
    }
    void (async () => {
      await updateOpenAppStatus(record.id, next)
      message.success(t('views.system.apidoc.alreadyEnable'))
      await loadApps()
    })()
  }

  function resetSecret(record: OpenAppItem) {
    Modal.confirm({
      title: t('views.system.apidoc.confirmResetSecret', { name: record.name }),
      content: t('views.system.apidoc.kf6545f'),
      okType: 'danger',
      onOk: async () => {
        const result = await resetOpenAppSecret(record.id)
        showPlain(t('views.system.apidoc.secretAlreadyReset'), result)
        await loadApps()
      },
    })
  }

  function removeOne(record: OpenAppItem) {
    Modal.confirm({
      title: t('views.system.apidoc.confirmDeleteApp', { name: record.name }),
      content: t('views.system.apidoc.k2e8a11'),
      okType: 'danger',
      onOk: async () => {
        await deleteOpenApp(record.id)
        message.success(t('views.common.deleteSuccess'))
        await loadApps()
      },
    })
  }

  function formatUsageDate(date: string): string {
    const s = String(date)
    return s.length === 8 ? `${s.slice(0, 4)}-${s.slice(4, 6)}-${s.slice(6, 8)}` : s
  }

  function openUsage(record: OpenAppItem) {
    usageApp.value = record
    usageDays.value = APP_USAGE_DAYS_DEFAULT
    usageRows.value = []
    usageOpen.value = true
    void loadUsage()
  }

  async function loadUsage() {
    if (!usageApp.value) return
    usageLoading.value = true
    try {
      usageRows.value = await fetchOpenAppUsage(usageApp.value.id, usageDays.value)
    } catch (e) {
      usageRows.value = []
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      usageLoading.value = false
    }
  }

  async function init() {
    await Promise.all([loadApps(), loadRetention()])
  }

  onMounted(init)
</script>

<style scoped>
  .mac-apidoc__section-title {
    margin: 0 0 12px;
    font-size: 15px;
    font-weight: 600;
    color: #1f1f1f;
  }

  .mac-apidoc__toolbar {
    display: flex;
    flex-direction: column;
    gap: 12px;
    margin-bottom: 12px;
  }

  .mac-apidoc__retention-row {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
  }

  .mac-apidoc__retention {
    align-items: center;
    gap: 8px;
  }

  .mac-apidoc__retention-label {
    font-size: 13px;
    color: #666;
  }

  .mac-apidoc__hint {
    font-size: 12px;
    color: #999;
  }

  .mac-apidoc__key {
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 12px;
    word-break: break-all;
  }

  .mac-apidoc__danger {
    color: #ff4d4f;
  }

  .mac-apidoc__usage-days {
    margin-bottom: 12px;
  }

  .mac-apidoc__plain-alert {
    margin-bottom: 16px;
  }

  .mac-apidoc__plain-row {
    display: flex;
    align-items: center;
    gap: 12px;
    margin-bottom: 12px;
  }

  .mac-apidoc__plain-label {
    flex: none;
    width: 80px;
    color: #666;
    font-size: 13px;
  }

  .mac-apidoc__plain-row .mac-apidoc__key {
    flex: 1;
  }

  .mac-apidoc__plain-close {
    margin-top: 4px;
  }
</style>
