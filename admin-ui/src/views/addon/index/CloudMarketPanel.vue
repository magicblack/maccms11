<template>
  <div data-testid="addon-cloud-panel">
    <a-alert
      v-if="!enabled"
      type="warning"
      show-icon
      :message="$t('views.addon.index.k02c481')"
      class="mac-addon-cloud__alert"
      data-testid="addon-cloud-disabled"
    />
    <template v-else>
      <a-alert
        v-if="mock"
        type="info"
        show-icon
        :message="$t('views.addon.cloud.mockHint')"
        class="mac-addon-cloud__alert"
        data-testid="addon-cloud-mock"
      />
      <a-alert
        v-else-if="catalogError"
        type="error"
        show-icon
        :message="catalogErrorText"
        class="mac-addon-cloud__alert"
        data-testid="addon-cloud-error"
      />
      <div class="mac-addon-cloud__toolbar">
        <a-input-search
          v-model:value="keyword"
          :placeholder="$t('views.addon.index.searchAddon')"
          style="max-width: 320px"
          allow-clear
          data-testid="addon-cloud-search"
          @search="load"
        />
        <a-button :loading="refreshing" :disabled="mock" data-testid="addon-cloud-refresh" @click="refresh">
          {{ $t('views.addon.index.k2b9206') }}
        </a-button>
      </div>

      <a-row :gutter="[16, 16]" data-testid="addon-cloud-list">
        <a-col v-for="item in items" :key="item.id ?? item.slug" :xs="24" :sm="12" :md="8" :lg="6">
          <a-card size="small" class="mac-addon-cloud__card" data-testid="addon-cloud-item" :data-slug="item.slug">
            <div class="mac-addon-cloud__title">
              {{ item.title }}
              <a-tooltip v-if="!item.compat_ok" :title="item.compat_msg">
                <a-tag color="red" data-testid="addon-cloud-incompat">{{ $t('views.addon.index.kf731cc') }}</a-tag>
              </a-tooltip>
              <a-tag v-if="item.local_cmp === -1" color="blue" data-testid="addon-cloud-upgradable">
                {{ $t('views.addon.index.kcb9ddd') }}
              </a-tag>
              <a-tag v-else-if="item.installed" color="gold">{{ $t('views.addon.index.k9d5bf2') }}</a-tag>
              <a-tag v-if="item.in_catalog === false">{{ $t('views.addon.cloud.notInCatalog') }}</a-tag>
            </div>
            <p class="mac-addon-cloud__meta">{{ item.slug }} · v{{ item.version }}</p>
            <p v-if="item.installed && item.local_version" class="mac-addon-cloud__meta">
              {{ $t('views.addon.cloud.localVersion') }}v{{ item.local_version }}
            </p>
            <p v-if="item.author" class="mac-addon-cloud__meta">{{ $t('views.addon.index.author') }}{{ item.author }}</p>
            <p class="mac-addon-cloud__intro">{{ item.intro || '—' }}</p>
            <p v-if="!item.compat_ok" class="mac-addon-cloud__compat">{{ item.compat_msg }}</p>
            <div class="mac-addon-cloud__actions">
              <a-button
                v-if="!item.installed && item.id && !mock"
                size="small"
                type="primary"
                :disabled="!item.compat_ok"
                data-testid="addon-cloud-install"
                @click="install(item)"
              >
                {{ $t('views.addon.index.ke655a4') }}
              </a-button>
              <a-button
                v-if="item.installed && item.local_cmp === -1 && item.id && !mock"
                size="small"
                type="primary"
                :disabled="!item.compat_ok"
                data-testid="addon-cloud-upgrade"
                @click="upgrade(item)"
              >
                {{ $t('views.addon.index.ke643c7') }}
              </a-button>
              <a-button v-if="item.installed" size="small" data-testid="addon-cloud-versions" @click="openVersions(item)">
                {{ $t('views.addon.cloud.versions') }}
              </a-button>
            </div>
          </a-card>
        </a-col>
        <a-col v-if="!items.length" :span="24">
          <a-empty :description="$t('views.addon.index.k5b94bc')" />
        </a-col>
      </a-row>

      <div class="mac-addon-cloud__audit" data-testid="addon-cloud-audit">
        <h4>{{ $t('views.addon.index.k35d7aa') }}</h4>
        <a-table
          :columns="auditColumns"
          :data-source="auditRows"
          :pagination="false"
          :locale="{ emptyText: $t('views.addon.index.auditEmpty') }"
          row-key="id"
          size="small"
        />
      </div>
    </template>

    <a-modal
      v-model:open="versionsOpen"
      :title="$t('views.addon.cloud.versionsOf', { name: versionsTarget?.title || '' })"
      :footer="null"
      :width="760"
    >
      <a-table
        :columns="versionColumns"
        :data-source="versionRows"
        :loading="versionsLoading"
        :pagination="false"
        row-key="version"
        size="small"
        data-testid="addon-cloud-versions-table"
      >
        <template #bodyCell="{ column, record }">
          <template v-if="column.key === 'signature'">
            <a-tag :color="record.signature_verified ? 'green' : 'orange'">
              {{ record.signature_verified ? $t('views.addon.cloud.signed') : $t('views.addon.cloud.unsigned') }}
            </a-tag>
          </template>
          <template v-else-if="column.key === 'action'">
            <a-tag v-if="record.is_current" color="green">{{ $t('views.addon.cloud.current') }}</a-tag>
            <a-button v-else size="small" type="link" data-testid="addon-cloud-switch" @click="switchVersion(record.version)">
              {{ $t('views.addon.cloud.switch') }}
            </a-button>
          </template>
        </template>
      </a-table>
    </a-modal>
  </div>
</template>

<script lang="ts" setup>
  import { computed, ref } from 'vue'
  import { Modal, message } from 'ant-design-vue'
  import { ApiError } from '@/adapters/http'
  import { useI18n } from '@/hooks/useI18n'
  import { fetchAdminAuditList, type AdminAudit } from '@/api/adminAudit'
  import { adminPluginInstall } from '@/api/generated/endpoints/admin-plugin'
  import {
    adminPluginMarketIndex,
    adminPluginMarketInstall,
    adminPluginMarketRefresh,
    adminPluginMarketRollback,
    adminPluginMarketVersions,
  } from '@/api/generated/endpoints/admin-plugin-market'
  import type { AdminPluginMarketIndex200AllOfData } from '@/api/generated/models/adminPluginMarketIndex200AllOfData'
  import type { AdminPluginMarketIndex200AllOfDataItemsItem } from '@/api/generated/models/adminPluginMarketIndex200AllOfDataItemsItem'
  import type { AdminPluginMarketInstall200AllOfData } from '@/api/generated/models/adminPluginMarketInstall200AllOfData'
  import type { AdminPluginMarketRefresh200AllOfData } from '@/api/generated/models/adminPluginMarketRefresh200AllOfData'
  import type { AdminPluginMarketVersions200AllOfData } from '@/api/generated/models/adminPluginMarketVersions200AllOfData'
  import type { AdminPluginMarketVersions200AllOfDataVersionsItem } from '@/api/generated/models/adminPluginMarketVersions200AllOfDataVersionsItem'

  type CloudItem = AdminPluginMarketIndex200AllOfDataItemsItem & { in_catalog?: boolean }

  const emit = defineEmits<{ (e: 'changed'): void }>()

  const { t } = useI18n()

  const enabled = ref(true)
  const mock = ref(false)
  const catalogError = ref<string | null>(null)
  const items = ref<CloudItem[]>([])
  const keyword = ref('')
  const refreshing = ref(false)
  const auditRows = ref<AdminAudit[]>([])

  const versionsOpen = ref(false)
  const versionsLoading = ref(false)
  const versionsTarget = ref<CloudItem | null>(null)
  const versionRows = ref<AdminPluginMarketVersions200AllOfDataVersionsItem[]>([])

  const catalogErrorText = computed(() =>
    catalogError.value === 'signature' ? t('views.addon.cloud.errorSignature') : t('views.addon.cloud.errorFetch'),
  )

  const auditColumns = computed(() => [
    { title: t('views.addon.index.auditTime'), dataIndex: 'created_at', key: 'created_at', width: 170 },
    { title: t('views.addon.index.auditAdmin'), dataIndex: 'admin_username', key: 'admin_username', width: 120 },
    { title: t('views.addon.cloud.auditTarget'), key: 'target', customRender: ({ record }: { record: AdminAudit }) => auditTarget(record) },
    { title: t('views.addon.index.auditResult'), key: 'result', customRender: ({ record }: { record: AdminAudit }) => auditResult(record) },
  ])

  const versionColumns = computed(() => [
    { title: t('views.addon.cloud.storeVersion'), dataIndex: 'version', key: 'version', width: 150 },
    { title: t('views.addon.index.version'), dataIndex: 'manifest_version', key: 'manifest_version', width: 110 },
    { title: t('views.addon.cloud.signature'), key: 'signature', width: 100 },
    { title: t('views.addon.index.auditTime'), dataIndex: 'created_at', key: 'created_at' },
    { title: '', key: 'action', width: 100 },
  ])

  function summary(record: AdminAudit): Record<string, unknown> {
    try {
      const parsed = JSON.parse(String((record as { request_summary?: unknown }).request_summary ?? '{}'))
      return parsed && typeof parsed === 'object' ? parsed : {}
    } catch {
      return {}
    }
  }

  function auditTarget(record: AdminAudit): string {
    const s = summary(record)
    return [s.slug || s.catalog_item_id, s.version].filter(Boolean).join(' @ ')
  }

  function auditResult(record: AdminAudit): string {
    const result = String(summary(record).result ?? '')
    if (result === 'success') return t('views.addon.index.resultOk')
    if (result === 'denied_compat') return t('views.addon.cloud.deniedCompat')
    return result || (Number(record.success) === 1 ? t('views.addon.index.resultOk') : t('views.addon.index.resultFail'))
  }

  function errorText(e: unknown, fallback: string): string {
    return e instanceof ApiError ? e.message : fallback
  }

  async function loadAudit() {
    try {
      auditRows.value = (await fetchAdminAuditList({ targetResource: 'plugin_market', limit: 5 })).list
    } catch {
      // 没有审计读取权限时静默不显示（照 v10 只是页面附带信息）
      auditRows.value = []
    }
  }

  async function load() {
    try {
      const data = (await adminPluginMarketIndex(
        keyword.value.trim() ? { search: keyword.value.trim() } : undefined,
      )) as unknown as AdminPluginMarketIndex200AllOfData
      enabled.value = data.enabled
      mock.value = !!data.mock
      catalogError.value = data.error ?? null
      items.value = (data.items || []) as CloudItem[]
      if (data.enabled) await loadAudit()
    } catch (e) {
      message.error(errorText(e, t('views.addon.index.kec65c9')))
    }
  }

  async function refresh() {
    refreshing.value = true
    try {
      const data = (await adminPluginMarketRefresh()) as unknown as AdminPluginMarketRefresh200AllOfData
      if (data.error) message.warning(data.error === 'signature' ? t('views.addon.cloud.errorSignature') : t('views.addon.cloud.errorFetch'))
      else message.success(t('views.addon.cloud.refreshOk', { count: data.count }))
      await load()
    } catch (e) {
      message.error(errorText(e, t('views.addon.index.operateFailed')))
    } finally {
      refreshing.value = false
    }
  }

  /** 照 v10：安装后登记为已安装、默认不启用 */
  function install(item: CloudItem) {
    if (!item.id) return
    const id = item.id
    Modal.confirm({
      title: t('views.addon.cloud.installConfirm'),
      onOk: async () => {
        try {
          const pkg = (await adminPluginMarketInstall({ id })) as unknown as AdminPluginMarketInstall200AllOfData
          await adminPluginInstall(pkg.slug, { source: 'market', version: pkg.version })
          message.success(t('views.addon.cloud.installOk'))
          emit('changed')
          await load()
        } catch (e) {
          message.error(errorText(e, t('views.addon.index.k6f5b5e')))
          await loadAudit()
        }
      },
    })
  }

  /** 照 v10 升级：下载新版本 → 切到新版本，切换后插件停用，须检查后重新启用 */
  function upgrade(item: CloudItem) {
    if (!item.id) return
    const id = item.id
    Modal.confirm({
      title: t('views.addon.cloud.upgradeConfirm'),
      onOk: async () => {
        try {
          const pkg = (await adminPluginMarketInstall({ id })) as unknown as AdminPluginMarketInstall200AllOfData
          await adminPluginMarketRollback(pkg.slug, { version: pkg.version })
          message.success(t('views.addon.cloud.upgradeOk'))
          emit('changed')
          await load()
        } catch (e) {
          message.error(errorText(e, t('views.addon.index.operateFailed')))
          await loadAudit()
        }
      },
    })
  }

  async function openVersions(item: CloudItem) {
    versionsTarget.value = item
    versionsOpen.value = true
    versionsLoading.value = true
    try {
      const data = (await adminPluginMarketVersions(item.slug)) as unknown as AdminPluginMarketVersions200AllOfData
      versionRows.value = data.versions || []
    } catch (e) {
      versionRows.value = []
      message.error(errorText(e, t('views.common.loadFailed')))
    } finally {
      versionsLoading.value = false
    }
  }

  function switchVersion(version: string) {
    const target = versionsTarget.value
    if (!target) return
    Modal.confirm({
      title: t('views.addon.cloud.switchConfirm', { version }),
      onOk: async () => {
        try {
          await adminPluginMarketRollback(target.slug, { version })
          message.success(t('views.addon.cloud.upgradeOk'))
          emit('changed')
          await openVersions(target)
          await load()
        } catch (e) {
          message.error(errorText(e, t('views.addon.index.operateFailed')))
        }
      },
    })
  }

  defineExpose({ load })
</script>

<style lang="less" scoped>
  .mac-addon-cloud__alert {
    margin-bottom: 16px;
  }

  .mac-addon-cloud__toolbar {
    display: flex;
    flex-wrap: wrap;
    gap: 12px;
    margin-bottom: 16px;
  }

  .mac-addon-cloud__card {
    height: 100%;
  }

  .mac-addon-cloud__title {
    font-weight: 600;
    margin-bottom: 6px;
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px;
  }

  .mac-addon-cloud__meta {
    margin: 0 0 4px;
    font-size: 12px;
    color: rgba(0, 0, 0, 0.55);
  }

  .mac-addon-cloud__intro {
    margin: 6px 0;
    min-height: 36px;
    font-size: 13px;
  }

  .mac-addon-cloud__compat {
    color: #cf1322;
    font-size: 12px;
    margin: 0 0 6px;
  }

  .mac-addon-cloud__actions {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
  }

  .mac-addon-cloud__audit {
    margin-top: 24px;
  }
</style>
