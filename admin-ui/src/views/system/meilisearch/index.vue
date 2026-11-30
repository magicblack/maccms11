<template>
  <MacPageShell :title="pageTitle" :loading="loading" :saving="saving" wide @save="save" @reset="reloadAll">
    <a-alert
      :type="statusAlertType"
      show-icon
      class="mac-sys-form__banner"
      :message="statusMessage"
    />

    <a-card size="small" class="mac-meili-ops" :title="$t('views.system.meilisearch.k2fb998')">
      <a-descriptions size="small" :column="2" bordered class="mac-meili-ops__desc">
        <a-descriptions-item :label="$t('views.system.meilisearch.kb96130')">{{ status?.enabled ? $t('views.system.meilisearch.alreadyEnable') : $t('views.system.meilisearch.unEnable') }}</a-descriptions-item>
        <a-descriptions-item :label="$t('views.system.meilisearch.k3bf3e3')">{{ status?.index_uid || '—' }}</a-descriptions-item>
        <a-descriptions-item :label="$t('views.system.meilisearch.k67df5b')">
          <a-tag :color="status?.health?.ok ? 'success' : 'error'">
            {{ status?.health?.ok ? $t('views.system.meilisearch.stateOk') : $t('views.system.meilisearch.stateUnreachable') }}
          </a-tag>
          <span v-if="status?.health?.message" class="mac-meili-ops__muted">{{ status.health.message }}</span>
        </a-descriptions-item>
        <a-descriptions-item :label="$t('views.system.meilisearch.k6bbc64')">
          {{ status?.stats?.number_of_documents ?? '—' }}
          <a-tag v-if="status?.stats?.is_indexing" color="processing" style="margin-left: 8px">{{ $t('views.system.meilisearch.k94ce46') }}</a-tag>
          <a-tag v-if="status?.reindexing" color="warning" style="margin-left: 8px">{{ $t('views.system.meilisearch.k83dd8f') }}</a-tag>
        </a-descriptions-item>
        <a-descriptions-item :label="$t('views.system.meilisearch.ke53eec')" :span="2">
          {{ status?.orphan_index_count == null ? '—' : status.orphan_index_count }}
          <span class="mac-meili-ops__muted">{{ $t('views.system.meilisearch.k7bd023') }}</span>
        </a-descriptions-item>
        <a-descriptions-item :label="$t('views.system.meilisearch.apiKey')">
          <span data-testid="meili-key-info">{{ keyInfoText }}</span>
        </a-descriptions-item>
        <a-descriptions-item :label="$t('views.system.meilisearch.settingsCheck')">
          <span data-testid="meili-settings-check">
            <template v-if="!status?.settings_check">—</template>
            <a-tag v-else-if="status.settings_check.ok" color="success">{{ $t('views.system.meilisearch.settingsOk') }}</a-tag>
            <a-typography-text v-else type="danger">{{ settingsMissingText(status.settings_check) }}</a-typography-text>
          </span>
        </a-descriptions-item>
      </a-descriptions>

      <a-space wrap class="mac-meili-ops__actions">
        <a-button data-testid="meili-refresh-status" :loading="statusLoading" @click="refreshStatus">
          {{ $t('views.system.meilisearch.refreshStatus') }}
        </a-button>
        <a-button type="primary" data-testid="meili-reindex-btn" :loading="reindexing" :disabled="busy" @click="onReindex">
          {{ $t('views.system.meilisearch.ke9bfc7') }}
        </a-button>
        <a-button danger data-testid="meili-clear-btn" :loading="clearing" :disabled="busy" @click="onClear">
          {{ $t('views.system.meilisearch.kc748e9') }}
        </a-button>
        <a-button data-testid="meili-orphans-btn" :loading="orphansLoading" :disabled="busy" @click="loadOrphans">
          {{ $t('views.system.meilisearch.k149c4e') }}
        </a-button>
        <a-input
          v-model:value="sampleWd"
          data-testid="meili-selfcheck-wd"
          allow-clear
          style="width: 180px"
          :maxlength="100"
          :placeholder="$t('views.system.meilisearch.sampleWd')"
        />
        <a-button data-testid="meili-selfcheck-btn" :loading="selfchecking" @click="onSelfcheck">
          {{ $t('views.system.meilisearch.selfcheckBtn') }}
        </a-button>
        <a-button data-testid="meili-setup-btn" :loading="settingUp" :disabled="busy" @click="onSetup">
          {{ $t('views.system.meilisearch.setupBtn') }}
        </a-button>
      </a-space>

      <a-card v-if="selfcheck" size="small" data-testid="meili-selfcheck-result" class="mac-meili-ops__result" :title="$t('views.system.meilisearch.selfcheckTitle')">
        <a-alert v-if="!selfcheck.cfg.enabled" type="info" show-icon class="mac-meili-ops__tip" :message="$t('views.system.meilisearch.disabledNoRequest')" />
        <a-descriptions size="small" :column="1" bordered>
          <a-descriptions-item :label="$t('views.system.meilisearch.k67df5b')">
            <a-tag :color="selfcheck.health.ok ? 'success' : 'error'">
              {{ selfcheck.health.ok ? $t('views.system.meilisearch.stateOk') : $t('views.system.meilisearch.stateUnreachable') }}
            </a-tag>
            <span v-if="selfcheck.health.message" class="mac-meili-ops__muted">{{ selfcheck.health.message }}</span>
          </a-descriptions-item>
          <a-descriptions-item :label="$t('views.system.meilisearch.settingsCheck')">
            <template v-if="!selfcheck.settings_check">—</template>
            <a-tag v-else-if="selfcheck.settings_check.ok" color="success">{{ $t('views.system.meilisearch.settingsOk') }}</a-tag>
            <a-typography-text v-else type="danger">{{ settingsMissingText(selfcheck.settings_check) }}</a-typography-text>
          </a-descriptions-item>
          <a-descriptions-item :label="$t('views.system.meilisearch.indexStats')">
            <template v-if="selfcheck.index_stats.ok">{{ $t('views.system.meilisearch.k6bbc64') }} {{ selfcheck.index_stats.number_of_documents }}</template>
            <span v-else class="mac-meili-ops__muted">{{ selfcheck.index_stats.error || '—' }}</span>
          </a-descriptions-item>
          <a-descriptions-item :label="$t('views.system.meilisearch.chineseVariants')">
            {{ S2T_SAMPLE }} → {{ selfcheck.chinese_variants.sample_s2t }}；{{ T2S_SAMPLE }} → {{ selfcheck.chinese_variants.sample_t2s }}
          </a-descriptions-item>
          <a-descriptions-item :label="$t('views.system.meilisearch.sampleQuery')">{{ selfcheck.sample_query }}</a-descriptions-item>
          <a-descriptions-item :label="$t('views.system.meilisearch.sampleSearch')">{{ probeText(selfcheck.sample_search) }}</a-descriptions-item>
          <a-descriptions-item :label="$t('views.system.meilisearch.filteredSearch')">
            {{ probeText(selfcheck.filtered_search) }}
            <span class="mac-meili-ops__muted">{{ selfcheck.filtered_search.filter }}</span>
          </a-descriptions-item>
        </a-descriptions>
      </a-card>

      <a-card v-if="setupResult" size="small" data-testid="meili-setup-result" class="mac-meili-ops__result" :title="$t('views.system.meilisearch.setupTitle')">
        <a-alert
          :type="setupResult.ok ? 'success' : 'warning'"
          show-icon
          class="mac-meili-ops__tip"
          :message="setupResult.ok ? $t('views.system.meilisearch.setupOk') : $t('views.system.meilisearch.setupFailedMsg', { message: setupResult.message })"
        />
        <a-table size="small" row-key="step" :pagination="false" :columns="setupColumns" :data-source="setupRows" />
      </a-card>

      <a-alert
        v-if="lastOpTip"
        type="info"
        show-icon
        class="mac-meili-ops__tip"
        :message="lastOpTip"
      />

      <div v-if="orphansVisible" class="mac-meili-ops__orphans">
        <div class="mac-meili-ops__orphans-head">
          <strong>{{ $t('views.system.meilisearch.ke53eec') }}</strong>
          <a-button
            danger
            size="small"
            data-testid="meili-orphans-delete-btn"
            :disabled="!selectedOrphanUids.length || busy"
            :loading="deletingOrphans"
            @click="onDeleteOrphans"
          >
            {{ $t('views.system.meilisearch.deleteCheck', { count: selectedOrphanUids.length }) }}
          </a-button>
        </div>
        <a-table
          data-testid="meili-orphans-table"
          size="small"
          row-key="uid"
          :columns="orphanColumns"
          :data-source="orphans"
          :pagination="false"
          :row-selection="orphanSelection"
          :loading="orphansLoading"
        />
      </div>
    </a-card>

    <a-divider />

    <SystemConfigFields :fields="meiliFields" :config="config" @update="setVal" />
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, ref } from 'vue'
  import { Modal, message } from 'ant-design-vue'
  import { set } from 'lodash-es'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import SystemConfigFields from '@/components/mac/SystemConfigFields.vue'
  import {
    MEILISEARCH_FIELDS,
    V11_MEILISEARCH_FIELDS,
    fieldsToPayload,
  } from '@/composables/useConfigFieldHelpers'
  import { useSystemConfigPage } from '@/composables/useSystemConfigPage'
  import {
    clearMeiliIndex,
    deleteMeiliOrphanIndexes,
    fetchMeiliOrphanIndexes,
    fetchMeiliStatus,
    reindexMeili,
    fetchMeiliSelfcheck,
    setupMeili,
    type MeiliOrphanIndex,
    type MeiliSelfcheck,
    type MeiliSetupResult,
    type MeiliStatus,
  } from '@/api/meiliConfig'
  import { useI18n } from '@/hooks/useI18n'

  /** 繁简转换自检的固定样例词：输入就是中文，与界面语言无关 */
  const S2T_SAMPLE = '软件' // i18n-ignore：繁简转换自检样例
  const T2S_SAMPLE = '軟件' // i18n-ignore：繁简转换自检样例

  const { t } = useI18n()

  defineOptions({ name: 'SystemMeilisearchPage' })

  const { loading, saving, config, meta, pageTitle, load, save: saveForm } = useSystemConfigPage('meilisearch', 'index', {
    payloadRoot: 'meilisearch',
  })

  const meiliFields = computed(() =>
    meta.value.v11_meili ? V11_MEILISEARCH_FIELDS : MEILISEARCH_FIELDS,
  )

  const status = ref<MeiliStatus | null>(null)
  const statusLoading = ref(false)
  const reindexing = ref(false)
  const clearing = ref(false)
  const orphansLoading = ref(false)
  const deletingOrphans = ref(false)
  const orphansVisible = ref(false)
  const orphans = ref<MeiliOrphanIndex[]>([])
  const selectedOrphanUids = ref<string[]>([])
  const lastOpTip = ref('')
  const sampleWd = ref('')
  const selfchecking = ref(false)
  const selfcheck = ref<MeiliSelfcheck | null>(null)
  const settingUp = ref(false)
  const setupResult = ref<MeiliSetupResult | null>(null)

  const keyInfoText = computed(() => {
    const info = status.value?.api_key
    if (!info) return '—'
    if (info.source === 'env') return t('views.system.meilisearch.apiKeySourceEnv', { tail: info.tail })
    if (info.source === 'config') return t('views.system.meilisearch.apiKeySourceConfig', { tail: info.tail })
    return t('views.system.meilisearch.apiKeySourceNone')
  })

  function settingsMissingText(check: { missing_filterable: string[]; missing_searchable: string[] }) {
    return t('views.system.meilisearch.settingsMissing', {
      filterable: check.missing_filterable.join(', ') || t('views.system.meilisearch.none'),
      searchable: check.missing_searchable.join(', ') || t('views.system.meilisearch.none'),
    })
  }

  function probeText(probe: { ok: boolean; estimated_total_hits: number; error: string }) {
    return probe.ok
      ? t('views.system.meilisearch.hitsCount', { count: probe.estimated_total_hits })
      : `${t('views.system.meilisearch.failed')}${probe.error ? `：${probe.error}` : ''}`
  }

  const setupColumns = computed(() => [
    { title: t('views.system.meilisearch.step'), dataIndex: 'step', key: 'step', width: 200 },
    { title: t('views.system.meilisearch.result'), dataIndex: 'state', key: 'state', width: 100 },
    { title: '', dataIndex: 'detail', key: 'detail' },
  ])

  const setupRows = computed(() =>
    Object.entries(setupResult.value?.steps ?? {}).map(([step, value]) => {
      const { ok, ...rest } = value as Record<string, unknown>
      return {
        step,
        state: ok === false ? t('views.system.meilisearch.failed') : t('views.system.meilisearch.passed'),
        detail: JSON.stringify(rest),
      }
    }),
  )

  async function onSelfcheck() {
    selfchecking.value = true
    try {
      selfcheck.value = await fetchMeiliSelfcheck(sampleWd.value.trim())
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.system.meilisearch.selfcheckFailed'))
    } finally {
      selfchecking.value = false
    }
  }

  function onSetup() {
    Modal.confirm({
      title: t('views.system.meilisearch.setupConfirmTitle'),
      content: t('views.system.meilisearch.setupConfirmContent'),
      onOk: async () => {
        settingUp.value = true
        try {
          setupResult.value = await setupMeili()
          await refreshStatus()
        } catch (e) {
          message.error(e instanceof Error ? e.message : t('views.system.meilisearch.setupFailed'))
        } finally {
          settingUp.value = false
        }
      },
    })
  }

  const busy = computed(
    () => reindexing.value || clearing.value || deletingOrphans.value || !!status.value?.reindexing,
  )

  const statusAlertType = computed(() => {
    if (!status.value) return 'info'
    if (!status.value.health.ok) return 'error'
    if (status.value.orphan_index_count && status.value.orphan_index_count > 0) return 'warning'
    if (status.value.enabled && status.value.health.ok) return 'success'
    return 'info'
  })

  const statusMessage = computed(() => {
    if (!status.value) return t('views.system.meilisearch.k5ca363')
    const s = status.value
    if (!s.health.ok) {
      return t('views.system.meilisearch.unreachableMsg', {
        message: s.health.message || t('views.system.meilisearch.checkHostPort'),
      })
    }
    if (!s.enabled) {
      return t('views.system.meilisearch.connectedDisabled', { index: s.index_uid })
    }
    const docs = s.stats?.number_of_documents ?? 0
    const orphan = s.orphan_index_count ?? 0
    return orphan > 0
      ? t('views.system.meilisearch.indexHealthyOrphan', { index: s.index_uid, docs, orphan })
      : t('views.system.meilisearch.indexHealthy', { index: s.index_uid, docs })
  })

  const orphanColumns = computed(() => [
    { title: 'UID', dataIndex: 'uid', key: 'uid' },
    { title: t('views.system.meilisearch.k475cdf'), dataIndex: 'primary_key', key: 'primary_key', width: 120 },
    { title: t('views.system.meilisearch.createTime'), dataIndex: 'created_at', key: 'created_at', width: 200 },
    { title: t('views.system.meilisearch.updateTime'), dataIndex: 'updated_at', key: 'updated_at', width: 200 },
  ])

  const orphanSelection = computed(() => ({
    selectedRowKeys: selectedOrphanUids.value,
    onChange: (keys: (string | number)[]) => {
      selectedOrphanUids.value = keys.map(String)
    },
  }))

  function setVal(key: string, value: unknown) {
    set(config.value, key, value)
  }

  async function refreshStatus() {
    statusLoading.value = true
    try {
      status.value = await fetchMeiliStatus()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.system.meilisearch.k185637'))
    } finally {
      statusLoading.value = false
    }
  }

  async function reloadAll() {
    await load()
    await refreshStatus()
  }

  async function save() {
    await saveForm('meilisearch/index', fieldsToPayload(config.value, meiliFields.value))
    await refreshStatus()
  }

  function onReindex() {
    Modal.confirm({
      title: t('views.system.meilisearch.kaef040'),
      content: t('views.system.meilisearch.kcd15d9'),
      okText: t('views.system.meilisearch.k2fda83'),
      onOk: async () => {
        reindexing.value = true
        lastOpTip.value = ''
        try {
          const result = await reindexMeili(500)
          const failed = result.modules.filter((m) => m.failed)
          const doneArgs = {
            index: result.index_uid,
            total: result.total_processed,
            ms: result.elapsed_ms,
          }
          lastOpTip.value = failed.length
            ? t('views.system.meilisearch.reindexDoneFailed', {
                ...doneArgs,
                modules: failed.map((m) => m.table).join(', '),
              })
            : t('views.system.meilisearch.reindexDone', doneArgs)
          message.success(t('views.system.meilisearch.ke71603'))
          await refreshStatus()
        } catch (e) {
          message.error(e instanceof Error ? e.message : t('views.system.meilisearch.k4b85a2'))
        } finally {
          reindexing.value = false
        }
      },
    })
  }

  function onClear() {
    Modal.confirm({
      title: t('views.system.meilisearch.k89ff25'),
      content: t('views.system.meilisearch.ke4bba8'),
      okType: 'danger',
      okText: t('views.system.meilisearch.clear'),
      onOk: async () => {
        clearing.value = true
        lastOpTip.value = ''
        try {
          const result = await clearMeiliIndex()
          lastOpTip.value = t('views.system.meilisearch.clearedIndex', { index: result.index_uid })
          message.success(t('views.system.meilisearch.kb3d221'))
          await refreshStatus()
        } catch (e) {
          message.error(e instanceof Error ? e.message : t('views.system.meilisearch.clearFailed'))
        } finally {
          clearing.value = false
        }
      },
    })
  }

  async function loadOrphans() {
    orphansVisible.value = true
    orphansLoading.value = true
    selectedOrphanUids.value = []
    try {
      const data = await fetchMeiliOrphanIndexes()
      orphans.value = data.items || []
      if (!orphans.value.length) message.info(t('views.system.meilisearch.k003fb7'))
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.system.meilisearch.k0a61cb'))
    } finally {
      orphansLoading.value = false
    }
  }

  function onDeleteOrphans() {
    const uids = [...selectedOrphanUids.value]
    if (!uids.length) return
    Modal.confirm({
      title: t('views.system.meilisearch.confirmDeleteOrphans', { count: uids.length }),
      content: t('views.system.meilisearch.k8f5ff2'),
      okType: 'danger',
      onOk: async () => {
        deletingOrphans.value = true
        try {
          const result = await deleteMeiliOrphanIndexes(uids)
          lastOpTip.value = t('views.system.meilisearch.deletedSkipped', {
            deleted: result.deleted.join(', ') || t('views.system.meilisearch.none'),
            skipped: result.skipped.length,
          })
          message.success(t('views.system.meilisearch.deletedOrphans', { count: result.deleted.length }))
          selectedOrphanUids.value = []
          await loadOrphans()
          await refreshStatus()
        } catch (e) {
          message.error(e instanceof Error ? e.message : t('views.common.deleteFailed'))
        } finally {
          deletingOrphans.value = false
        }
      },
    })
  }

  onMounted(async () => {
    await refreshStatus()
  })
</script>

<style lang="less" scoped>
  @import '@/styles/system-config-form.less';

  .mac-sys-form__banner {
    margin-bottom: 16px;
  }

  .mac-meili-ops {
    margin-bottom: 8px;
  }

  .mac-meili-ops__desc {
    margin-bottom: 12px;
  }

  .mac-meili-ops__actions {
    margin-bottom: 12px;
  }

  .mac-meili-ops__tip {
    margin-bottom: 12px;
  }

  .mac-meili-ops__result {
    margin-bottom: 12px;

    :deep(td) {
      word-break: break-all;
    }
  }

  .mac-meili-ops__muted {
    margin-left: 8px;
    color: rgba(0, 0, 0, 0.45);
    font-size: 12px;
  }

  .mac-meili-ops__orphans-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin: 8px 0 12px;
  }
</style>
