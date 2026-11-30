<template>
  <MacPageShell :title="$t('views.resource_hub.multi.title')" :loading="loading" :show-footer="false">
    <div class="mac-rh-multi__toolbar mac-flex-wrap">
      <a-button @click="goBack">{{ $t('views.resource_hub.multi.back') }}</a-button>
      <a-button type="primary" data-testid="rh-multi-add" @click="addWindow">
        {{ $t('views.resource_hub.multi.addWindow') }}
      </a-button>
    </div>
    <a-alert type="info" show-icon :message="$t('views.resource_hub.multi.hint')" class="mac-rh-multi__hint" />
    <a-alert
      v-if="!loading && !sites.length"
      type="warning"
      show-icon
      :message="$t('views.resource_hub.multi.noSites')"
      class="mac-rh-multi__hint"
    />

    <!--
      ：v10 `resourcehub/multi_collect.html` 每个窗口是一个跑采集页的 iframe；v11 采集是队列运行，
      每个面板启动一个 `collect_run` 并轮询它。同一资源站参数完全相同的第二个运行由服务端拒绝（422）。
    -->
    <div class="mac-rh-multi__grid">
      <a-card
        v-for="(win, index) in windows"
        :key="win.key"
        size="small"
        class="mac-rh-multi__panel"
        data-testid="rh-multi-panel"
        :title="$t('views.resource_hub.multi.window', { n: index + 1 })"
      >
        <template #extra>
          <a-button size="small" danger type="text" data-testid="rh-multi-close" @click="closeWindow(win)">
            {{ $t('views.resource_hub.multi.close') }}
          </a-button>
        </template>
        <a-form layout="vertical" size="small">
          <a-form-item :label="$t('views.resource_hub.multi.site')">
            <a-select
              v-model:value="win.collectId"
              :options="siteOptions"
              :placeholder="$t('views.resource_hub.multi.pickSite')"
              :disabled="isActive(win)"
              data-testid="rh-multi-site"
              @change="onSiteChange(win)"
            />
          </a-form-item>
          <a-form-item :label="$t('views.resource_hub.multi.mode')">
            <a-radio-group v-model:value="win.mode" :disabled="isActive(win)">
              <a-radio value="hours">{{ $t('views.resource_hub.multi.modeHours') }}</a-radio>
              <a-radio value="all">{{ $t('views.resource_hub.multi.modeAll') }}</a-radio>
            </a-radio-group>
          </a-form-item>
          <div class="mac-rh-multi__row">
            <a-form-item v-if="win.mode === 'hours'" :label="$t('views.resource_hub.multi.hours')">
              <a-input-number v-model:value="win.hours" :min="1" :max="8760" :disabled="isActive(win)" />
            </a-form-item>
            <a-form-item :label="$t('views.resource_hub.multi.startPage')">
              <a-input-number v-model:value="win.startPage" :min="1" :disabled="isActive(win)" />
            </a-form-item>
          </div>
          <a-form-item :label="$t('views.resource_hub.multi.remoteType')">
            <a-select
              v-model:value="win.remoteType"
              :options="typeOptions(win)"
              :loading="win.typesLoading"
              :disabled="isActive(win) || !win.collectId"
              data-testid="rh-multi-type"
            />
          </a-form-item>
        </a-form>

        <a-space>
          <a-button
            type="primary"
            :disabled="!win.collectId || isActive(win)"
            :loading="win.starting"
            data-testid="rh-multi-start"
            @click="start(win)"
          >
            {{ $t('views.resource_hub.multi.start') }}
          </a-button>
          <a-button v-if="isActive(win)" danger data-testid="rh-multi-stop" @click="stop(win)">
            {{ $t('views.resource_hub.multi.stop') }}
          </a-button>
        </a-space>

        <div v-if="win.run" class="mac-rh-multi__status" data-testid="rh-multi-status">
          <a-tag :color="statusColor(win.run.status)">#{{ win.run.id }} {{ statusLabel(win.run.status) }}</a-tag>
          {{
            $t('views.resource_hub.multi.progress', {
              page: win.run.current_page,
              total: win.run.total_pages || '?',
              s: win.run.success_count,
              k: win.run.skipped_count,
              f: win.run.failed_count,
            })
          }}
        </div>
      </a-card>
    </div>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, onUnmounted, reactive, ref } from 'vue'
  import { useRoute, useRouter } from 'vue-router'
  import { message } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import {
    cancelCollectRun,
    fetchCollectCategories,
    fetchCollectList,
    fetchCollectRun,
    startCollectRun,
    type CollectCategoryRow,
    type CollectRun,
  } from '@/api/collect'
  import { CollectRunStartRequestAc } from '@/api/generated/models/collectRunStartRequestAc'
  import type { CollectRunStartRequest } from '@/api/generated/models/collectRunStartRequest'
  import { useI18n } from '@/hooks/useI18n'

  defineOptions({ name: 'ResourceHubMultiCollectPage' })

  const { t } = useI18n()
  const route = useRoute()
  const router = useRouter()

  type CollectWindow = {
    key: number
    collectId: number | undefined
    mode: 'hours' | 'all'
    hours: number
    startPage: number
    /** 远端分类 id；空串 = 全部分类 */
    remoteType: string
    types: CollectCategoryRow[]
    typesLoading: boolean
    starting: boolean
    run: CollectRun | null
    timer: ReturnType<typeof setInterval> | null
  }

  /** v10 多窗口页默认打开 3 个窗口 */
  const DEFAULT_WINDOWS = 3
  const POLL_MS = 2000

  const loading = ref(false)
  const sites = ref<Array<{ id: number; name: string }>>([])
  const windows = ref<CollectWindow[]>([])
  let nextKey = 1

  const siteOptions = computed(() => sites.value.map((s) => ({ value: s.id, label: s.name })))

  function newWindow(): CollectWindow {
    return reactive({
      key: nextKey++,
      collectId: undefined,
      mode: 'hours',
      hours: 24,
      startPage: 1,
      remoteType: '',
      types: [],
      typesLoading: false,
      starting: false,
      run: null,
      timer: null,
    }) as CollectWindow
  }

  function addWindow() {
    windows.value.push(newWindow())
  }

  function stopPoll(win: CollectWindow) {
    if (win.timer) {
      clearInterval(win.timer)
      win.timer = null
    }
  }

  /** 关闭窗口只停止本页轮询，不取消服务端运行（v10 关 iframe 同样不影响已发出的采集） */
  function closeWindow(win: CollectWindow) {
    stopPoll(win)
    windows.value = windows.value.filter((w) => w.key !== win.key)
  }

  function isActive(win: CollectWindow) {
    return win.run?.status === 'queued' || win.run?.status === 'running'
  }

  function typeOptions(win: CollectWindow) {
    return [
      { value: '', label: t('views.resource_hub.multi.allTypes') },
      ...win.types.map((row) => ({ value: row.remote_id, label: `${row.name} (${row.remote_id})` })),
    ]
  }

  async function onSiteChange(win: CollectWindow) {
    win.remoteType = ''
    win.types = []
    win.run = null
    if (!win.collectId) return
    win.typesLoading = true
    try {
      win.types = await fetchCollectCategories(win.collectId)
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      win.typesLoading = false
    }
  }

  function statusLabel(status: string) {
    const map: Record<string, string> = {
      queued: t('views.collect.run.ke5ac1d'),
      running: t('views.collect.run.kd679ae'),
      done: t('views.collect.run.alreadyDone'),
      failed: t('views.collect.run.failed'),
      cancelled: t('views.collect.run.alreadyCancel'),
    }
    return map[status] || status
  }

  function statusColor(status: string) {
    if (status === 'done') return 'green'
    if (status === 'failed') return 'red'
    if (status === 'cancelled') return 'default'
    return 'blue'
  }

  function startPoll(win: CollectWindow) {
    stopPoll(win)
    if (!win.run) return
    const runId = win.run.id
    win.timer = setInterval(async () => {
      try {
        win.run = await fetchCollectRun(runId)
        if (!isActive(win)) stopPoll(win)
      } catch {
        stopPoll(win)
      }
    }, POLL_MS)
  }

  async function start(win: CollectWindow) {
    if (!win.collectId) return
    win.starting = true
    try {
      const body: CollectRunStartRequest =
        win.mode === 'all' ? { ac: CollectRunStartRequestAc.all } : { ac: CollectRunStartRequestAc.hours, h: win.hours }
      if (win.startPage > 1) body.start_page = win.startPage
      if (win.remoteType) body.t = Number(win.remoteType)
      win.run = await startCollectRun(win.collectId, body)
      message.success(t('views.resource_hub.multi.started'))
      startPoll(win)
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.collect.run.kefb08e'))
    } finally {
      win.starting = false
    }
  }

  async function stop(win: CollectWindow) {
    if (!win.run) return
    try {
      win.run = await cancelCollectRun(win.run.id)
      stopPoll(win)
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.collect.run.cancelFailed'))
    }
  }

  function goBack() {
    router.push(`/mac/${String(route.meta?.moduleKey || '9')}/resource_hub/index`)
  }

  async function loadSites() {
    loading.value = true
    try {
      const data = await fetchCollectList({ page: 1, limit: 100 })
      sites.value = data.list.map((row) => ({ id: Number(row.collect_id), name: String(row.collect_name) }))
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  onMounted(() => {
    for (let i = 0; i < DEFAULT_WINDOWS; i++) addWindow()
    loadSites()
  })
  onUnmounted(() => windows.value.forEach(stopPoll))
</script>

<style scoped>
  .mac-rh-multi__toolbar {
    gap: 8px;
    margin-bottom: 12px;
  }

  .mac-rh-multi__hint {
    margin-bottom: 12px;
  }

  .mac-rh-multi__grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(320px, 1fr));
    gap: 12px;
  }

  .mac-rh-multi__row {
    display: flex;
    gap: 12px;
  }

  .mac-rh-multi__status {
    margin-top: 12px;
    font-size: 12px;
  }
</style>
