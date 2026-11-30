<template>
  <div class="mac-warm" data-testid="page-cache-warm-panel">
    <a-form-item :label="$t('components.pageCacheWarm.typesRun')">
      <a-checkbox-group
        v-model:value="selectedTypes"
        :options="typeOptions"
        data-testid="page-cache-warm-types"
      />
      <p class="mac-warm__hint">{{ $t('components.pageCacheWarm.typesRunTip') }}</p>
    </a-form-item>

    <a-form-item :label="$t('components.pageCacheWarm.siteScope')">
      <a-select
        v-model:value="selectedSites"
        mode="multiple"
        allow-clear
        :max-tag-count="3"
        :options="siteOptions"
        :placeholder="$t('components.pageCacheWarm.siteScopePlaceholder')"
        data-testid="page-cache-warm-sites"
      />
      <p class="mac-warm__hint">{{ $t('components.pageCacheWarm.siteScopeTip') }}</p>
    </a-form-item>

    <a-form-item :label="$t('components.pageCacheWarm.forceRefresh')">
      <a-radio-group v-model:value="forceRefresh" data-testid="page-cache-warm-force">
        <a-radio value="1">{{ $t('components.configFields.open') }}</a-radio>
        <a-radio value="0">{{ $t('components.configFields.close') }}</a-radio>
      </a-radio-group>
      <p class="mac-warm__hint">{{ $t('components.pageCacheWarm.forceRefreshTip', { def: defaultForceRefresh ? $t('components.configFields.open') : $t('components.configFields.close') }) }}</p>
    </a-form-item>

    <a-space class="mac-warm__actions">
      <a-button
        type="primary"
        :loading="starting"
        :disabled="!selectedTypes.length || busy"
        data-testid="page-cache-warm-start"
        @click="start"
      >
        {{ $t('components.pageCacheWarm.start') }}
      </a-button>
      <a-button :loading="loading" data-testid="page-cache-warm-refresh" @click="load">{{ $t('views.common.refresh') }}</a-button>
    </a-space>

    <a-alert
      v-if="hint"
      type="warning"
      show-icon
      class="mac-warm__alert"
      :message="hint"
      data-testid="page-cache-warm-hint"
    />

    <a-descriptions
      v-if="current"
      :column="{ xs: 1, sm: 2, lg: 3 }"
      size="small"
      class="mac-warm__current"
      data-testid="page-cache-warm-current"
    >
      <a-descriptions-item :label="$t('components.pageCacheWarm.status')">
        <a-tag :color="statusColor">{{ statusText }}</a-tag>
      </a-descriptions-item>
      <a-descriptions-item :label="$t('components.pageCacheWarm.planned')">{{ dash(current.total_planned) }}</a-descriptions-item>
      <a-descriptions-item :label="$t('components.pageCacheWarm.success')">{{ dash(current.success_count) }}</a-descriptions-item>
      <a-descriptions-item :label="$t('components.pageCacheWarm.failed')">
        <span :class="(current.failed_count ?? 0) > 0 ? 'mac-warm__bad' : ''">{{ dash(current.failed_count) }}</span>
      </a-descriptions-item>
      <a-descriptions-item :label="$t('components.pageCacheWarm.siteScope')">
        <span data-testid="page-cache-warm-current-sites">{{ warmSiteScopeLabel(current, $t('components.pageCacheWarm.siteScopeAll'), $t('components.pageCacheWarm.siteScopeDefault')) }}</span>
      </a-descriptions-item>
      <a-descriptions-item v-if="current.wap_skip_reason" :label="$t('components.pageCacheWarm.wapSkipReason')" :span="2">
        <span data-testid="page-cache-warm-current-wap-skip">{{ wapSkipLabel(current.wap_skip_reason) }}</span>
      </a-descriptions-item>
      <a-descriptions-item :label="$t('components.pageCacheWarm.startedAt')">{{ dash(current.started_at) }}</a-descriptions-item>
      <a-descriptions-item :label="$t('components.pageCacheWarm.finishedAt')">{{ dash(current.finished_at) }}</a-descriptions-item>
    </a-descriptions>
    <p v-if="current?.error_message" class="mac-warm__hint">{{ current.error_message }}</p>

    <a-table
      v-if="rows.length"
      :columns="columns"
      :data-source="rows"
      :pagination="false"
      row-key="id"
      size="small"
      class="mac-warm__table"
      data-testid="page-cache-warm-list"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'status'">
          <a-tag :color="statusColorOf(record.status)">{{ statusLabelOf(record.status) }}</a-tag>
        </template>
        <template v-else-if="column.key === 'page_types'">
          {{ (record.page_types || []).map((t: string) => typeLabel(t)).join('、') }}
        </template>
        <template v-else-if="column.key === 'site_ids'">
          <span :data-testid="`page-cache-warm-row-sites-${record.id}`">{{ warmSiteScopeLabel(record as StaticWarmTask, $t('components.pageCacheWarm.siteScopeAll'), $t('components.pageCacheWarm.siteScopeDefault')) }}</span>
        </template>
      </template>
    </a-table>
  </div>
</template>

<script lang="ts" setup>
  import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
  import { message } from 'ant-design-vue'
  import { ApiError } from '@/adapters/http'
  import { useI18n } from '@/hooks/useI18n'
  import {
    PAGE_CACHE_WARM_TYPES,
    fetchWarmTask,
    fetchWarmTasks,
    isWarmBusy,
    startPageCacheWarm,
    warmSiteScopeLabel,
    type PageCacheWarmType,
    type StaticWarmTask,
  } from '@/api/pageCacheWarm'
  import { fetchSiteList } from '@/api/site'

  /** `force_refresh_default` 来自 `config.static`（本组由宿主页传入，避免重复读 scope） */
  const props = defineProps<{ defaultForceRefresh?: boolean }>()

  const { t } = useI18n()

  const loading = ref(false)
  const starting = ref(false)
  const rows = ref<StaticWarmTask[]>([])
  const current = ref<StaticWarmTask | null>(null)
  const selectedTypes = ref<string[]>(['home', 'type'])
  /** `[]`/未选 = 全部站点；`0` = 默认站点，其余为 site.id */
  const selectedSites = ref<number[]>([])
  const siteOptions = ref<{ label: string; value: number }[]>([])
  const forceRefresh = ref(props.defaultForceRefresh ? '1' : '0')
  const hint = ref('')
  let timer: ReturnType<typeof setInterval> | null = null

  const typeOptions = computed(() =>
    PAGE_CACHE_WARM_TYPES.map((value) => ({ label: t(`components.pageCacheWarm.types_.${value}`), value })),
  )

  const busy = computed(() => isWarmBusy(current.value?.status))

  const columns = computed(() => [
    { title: 'ID', dataIndex: 'id', key: 'id', width: 64 },
    { title: t('components.pageCacheWarm.types'), key: 'page_types' },
    { title: t('components.pageCacheWarm.siteScope'), key: 'site_ids', width: 140 },
    { title: t('components.pageCacheWarm.status'), key: 'status', width: 100 },
    { title: t('components.pageCacheWarm.planned'), dataIndex: 'total_planned', key: 'total_planned', width: 90 },
    { title: t('components.pageCacheWarm.success'), dataIndex: 'success_count', key: 'success_count', width: 80 },
    { title: t('components.pageCacheWarm.failed'), dataIndex: 'failed_count', key: 'failed_count', width: 80 },
    { title: t('components.pageCacheWarm.createdAt'), dataIndex: 'created_at', key: 'created_at', width: 170 },
  ])

  function dash(v: unknown) {
    return v === null || v === undefined ? '—' : String(v)
  }

  function typeLabel(key: string) {
    return t(`components.pageCacheWarm.types_.${key}`)
  }

  function statusLabelOf(status: string | undefined) {
    return t(`components.pageCacheWarm.statuses.${status || 'queued'}`)
  }

  /** 手机端预热被跳过的原因（18W-5 起绑定独立 WAP 域名会预热该域名，跳过只剩"完全没有手机呈现"） */
  function wapSkipLabel(reason: string): string {
    const key = `components.pageCacheWarm.wapSkip_.${reason}`
    const text = t(key)
    return text === key ? reason : text
  }

  function statusColorOf(status: string | undefined) {
    return status === 'done' ? 'green' : status === 'failed' ? 'red' : 'blue'
  }

  const statusText = computed(() => statusLabelOf(current.value?.status))
  const statusColor = computed(() => statusColorOf(current.value?.status))

  /** 站点下拉：默认站点固定排最前（作为 id 0），后面是真实 site 行 */
  async function loadSiteOptions() {
    try {
      const { items } = await fetchSiteList({ page: 1, per_page: 100 })
      siteOptions.value = [
        { label: t('components.pageCacheWarm.siteScopeDefault'), value: 0 },
        ...items.map((s0) => ({ label: `${s0.name}`, value: s0.id })),
      ]
    } catch {
      /* 拉不到站点清单就让下拉为空：默认语义仍是“全部站点” */
    }
  }

  async function load() {
    loading.value = true
    try {
      const { items } = await fetchWarmTasks({ page: 1, per_page: 10 })
      rows.value = items
      current.value = items[0] ?? null
      syncPolling()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  async function start() {
    starting.value = true
    hint.value = ''
    try {
      const task = await startPageCacheWarm({
        pageTypes: selectedTypes.value as PageCacheWarmType[],
        forceRefresh: forceRefresh.value === '1',
        siteIds: selectedSites.value,
      })
      current.value = task
      message.success(t('components.pageCacheWarm.started'))
      await load()
    } catch (e) {
      // 静态生成总开关关着是常规态（config.static.enabled=false）→ 给可读提示
      const disabled = e instanceof ApiError && e.error === 'static_disabled'
      hint.value = disabled
        ? t('components.pageCacheWarm.staticDisabled')
        : e instanceof Error
          ? e.message
          : t('components.pageCacheWarm.startFailed')
      message.warning(hint.value)
    } finally {
      starting.value = false
    }
  }

  function syncPolling() {
    const running = isWarmBusy(current.value?.status)
    if (running && !timer) {
      timer = setInterval(async () => {
        try {
          const id = current.value?.id
          if (id !== undefined) current.value = await fetchWarmTask(id)
        } catch {
          /* 轮询失败不打扰页面 */
        }
        if (!isWarmBusy(current.value?.status)) {
          stopPolling()
          load().catch(() => undefined)
        }
      }, 3000)
    } else if (!running) {
      stopPolling()
    }
  }

  function stopPolling() {
    if (timer) {
      clearInterval(timer)
      timer = null
    }
  }

  onMounted(() => {
    load()
    loadSiteOptions()
  })
  onBeforeUnmount(stopPolling)
</script>

<style scoped>
  .mac-warm__actions {
    margin-bottom: 12px;
  }

  .mac-warm__alert {
    margin-bottom: 12px;
  }

  .mac-warm__current {
    margin-bottom: 12px;
  }

  .mac-warm__hint {
    margin: 6px 0 0;
    color: rgba(0, 0, 0, 0.45);
    font-size: 12px;
  }

  .mac-warm__bad {
    color: #d4380d;
  }

  .mac-warm__table {
    margin-top: 4px;
  }
</style>
