<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <div class="mac-collect-run__toolbar mac-flex-wrap mac-flex-wrap--8">
      <a-button @click="goBack">{{ $t('views.collect.run.backApiList') }}</a-button>
      <div class="mac-collect-run__actions mac-flex-wrap mac-flex-wrap--8">
        <a-button type="primary" data-testid="collect-run-all" :loading="starting" @click="startRun('all')">
          {{ $t('views.collect.run.collectAll') }}
        </a-button>
        <a-button data-testid="collect-run-day" :loading="starting" @click="startRun('hours', 24)">
          {{ $t('views.collect.run.kd19ac5') }}
        </a-button>
        <a-button data-testid="collect-run-week" :loading="starting" @click="startRun('hours', 168)">
          {{ $t('views.collect.run.k1e78b1') }}
        </a-button>
      </div>
    </div>

    <a-card
      v-if="activeRun"
      ref="activeCardRef"
      size="small"
      class="mac-collect-run__active"
      :title="activeRunCardTitle"
    >
      <a-descriptions :column="2" size="small">
        <a-descriptions-item label="Run ID">{{ activeRun.id }}</a-descriptions-item>
        <a-descriptions-item :label="$t('views.common.status')">{{ statusLabel(activeRun.status) }}</a-descriptions-item>
        <a-descriptions-item :label="$t('views.collect.run.kc7bff7')">
          {{ $t('views.collect.run.kac0077') }} {{ activeRun.current_page }} / {{ activeRun.total_pages || '?' }} {{ $t('views.collect.run.k5fccd0') }}
        </a-descriptions-item>
        <a-descriptions-item :label="$t('views.collect.run.kc0674f')">
          {{ activeRun.success_count }} / {{ activeRun.skipped_count }} / {{ activeRun.failed_count }}
        </a-descriptions-item>
      </a-descriptions>
      <p v-if="activeRun.last_error" class="mac-collect-run__err">
        {{ formatError(activeRun.last_error) }}
      </p>
      <a-space>
        <a-button
          v-if="activeRun.status === 'queued' || activeRun.status === 'running'"
          danger
          :loading="acting"
          @click="doCancel"
        >
          {{ $t('views.common.cancel') }}
        </a-button>
        <a-button
          v-if="activeRun.status === 'failed' || activeRun.status === 'cancelled'"
          type="primary"
          :loading="acting"
          @click="doResume"
        >
          {{ $t('views.collect.run.k08c574') }}
        </a-button>
      </a-space>
    </a-card>

    <a-table
      class="mac-collect-run__history"
      size="small"
      :columns="historyColumns"
      :data-source="history"
      row-key="id"
      :pagination="false"
      :row-class-name="historyRowClass"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'status'">
          {{ statusLabel(record.status) }}
        </template>
        <template v-else-if="column.key === 'param'">
          {{ formatParam(record.param) }}
        </template>
        <template v-else-if="column.key === 'action'">
          <a @click.prevent="watchRun(record.id)">{{ $t('views.collect.run.view') }}</a>
        </template>
      </template>
    </a-table>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, nextTick, onMounted, onUnmounted, ref } from 'vue'
  import { useRoute, useRouter } from 'vue-router'
  import { message } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import {
    cancelCollectRun,
    fetchCollectInfo,
    fetchCollectRun,
    fetchCollectRunHistory,
    resumeCollectRun,
    startCollectRun,
    type CollectRun,
  } from '@/api/collect'
  import { CollectRunStartRequestAc } from '@/api/generated/models/collectRunStartRequestAc'
  import { useI18n, transformI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'CollectRunPage' })

  const route = useRoute()
  const router = useRouter()
  const loading = ref(false)
  const starting = ref(false)
  const acting = ref(false)
  const collectName = ref('')
  const activeRun = ref<CollectRun | null>(null)
  const selectedRunId = ref<number | null>(null)
  const watchingRunId = ref<number | null>(null)
  const activeCardRef = ref<{ $el?: HTMLElement } | null>(null)
  const history = ref<CollectRun[]>([])
  let pollTimer: ReturnType<typeof setInterval> | null = null

  const collectId = computed(() => Number(route.query.id || 0))
  const pageTitle = computed(
    () =>
      `${transformI18n(route.meta?.title as string) || t('views.collect.run.collectTask')}${collectName.value ? ` · ${collectName.value}` : ''}`,
  )

  const activeRunCardTitle = computed(() => {
    const status = activeRun.value?.status
    if (status === 'queued' || status === 'running') {
      return t('views.collect.run.k346010')
    }
    return t('views.collect.run.runDetail')
  })

  function historyRowClass(record: CollectRun) {
    return record.id === selectedRunId.value ? 'mac-collect-run__row--selected' : ''
  }

  function scrollToActiveCard() {
    nextTick(() => {
      const el = activeCardRef.value?.$el ?? null
      el?.scrollIntoView?.({ behavior: 'smooth', block: 'nearest' })
    })
  }

  const historyColumns = computed(() => [
    { title: 'ID', dataIndex: 'id', key: 'id', width: 72 },
    { title: t('views.common.status'), key: 'status', width: 100 },
    { title: t('views.collect.run.param'), key: 'param' },
    { title: t('views.collect.run.success'), dataIndex: 'success_count', key: 'success_count', width: 72 },
    { title: t('views.collect.run.time'), dataIndex: 'created_at', key: 'created_at', width: 168 },
    { title: t('views.common.action'), key: 'action', width: 72 },
  ])

  function moduleBase() {
    return `/mac/${String(route.meta?.moduleKey || '9')}`
  }

  function goBack() {
    router.push(`${moduleBase()}/collect/index`)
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

  function formatParam(raw: CollectRun['param']) {
    // 契约里 param 是无固定属性的对象，实际内容是采集命令的参数（ac / h / ids）
    const param = raw as { ac?: string; h?: number | string; ids?: unknown[] } | null | undefined
    if (!param) return '—'
    const ac = param.ac || 'all'
    if (ac === 'hours' && param.h) return t('views.collect.run.recentHours', { h: param.h })
    if (ac === 'ids') return t('views.collect.run.specifiedIds', { n: (param.ids || []).length })
    return t('views.common.all')
  }

  function formatError(err: CollectRun['last_error']) {
    if (!err) return ''
    if (typeof err === 'string') return err
    if (typeof err === 'object' && err && 'message' in err) return String((err as { message?: string }).message)
    return JSON.stringify(err)
  }

  function stopPoll() {
    if (pollTimer) {
      clearInterval(pollTimer)
      pollTimer = null
    }
  }

  function startPoll(runId: number) {
    stopPoll()
    pollTimer = setInterval(async () => {
      try {
        const run = await fetchCollectRun(runId)
        activeRun.value = run
        if (run.status === 'done' || run.status === 'failed' || run.status === 'cancelled') {
          stopPoll()
          await loadHistory()
        }
      } catch {
        stopPoll()
      }
    }, 2000)
  }

  async function watchRun(runId: number) {
    watchingRunId.value = runId
    stopPoll()
    try {
      const run = await fetchCollectRun(runId)
      activeRun.value = run
      selectedRunId.value = runId
      scrollToActiveCard()
      if (run.status === 'queued' || run.status === 'running') {
        startPoll(runId)
      }
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      watchingRunId.value = null
    }
  }

  async function loadHistory() {
    if (!collectId.value) return
    const data = await fetchCollectRunHistory(collectId.value, 1, 15)
    history.value = data.list
    const active = data.list.find((r) => r.status === 'queued' || r.status === 'running')
    if (active && !pollTimer) {
      activeRun.value = active
      selectedRunId.value = active.id
      startPoll(active.id)
    }
  }

  async function load() {
    if (!collectId.value) {
      message.warning(t('views.collect.run.ke3a2ef'))
      return
    }
    loading.value = true
    try {
      const info = await fetchCollectInfo(collectId.value)
      collectName.value = String(info.info.collect_name || '')
      await loadHistory()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  async function startRun(mode: 'all' | 'hours', hours?: number) {
    if (!collectId.value) return
    starting.value = true
    try {
      const body =
        mode === 'all'
          ? { ac: CollectRunStartRequestAc.all }
          : { ac: CollectRunStartRequestAc.hours, h: hours }
      const run = await startCollectRun(collectId.value, body)
      activeRun.value = run
      selectedRunId.value = run.id
      message.success(t('views.collect.run.k5fc3f6'))
      startPoll(run.id)
      scrollToActiveCard()
      await loadHistory()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.collect.run.kefb08e'))
    } finally {
      starting.value = false
    }
  }

  async function doCancel() {
    if (!activeRun.value) return
    acting.value = true
    try {
      activeRun.value = await cancelCollectRun(activeRun.value.id)
      stopPoll()
      message.success(t('views.collect.run.alreadyCancel'))
      await loadHistory()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.collect.run.cancelFailed'))
    } finally {
      acting.value = false
    }
  }

  async function doResume() {
    if (!activeRun.value) return
    acting.value = true
    try {
      activeRun.value = await resumeCollectRun(activeRun.value.id)
      message.success(t('views.collect.run.k3bda80'))
      startPoll(activeRun.value.id)
      await loadHistory()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.collect.run.kee059a'))
    } finally {
      acting.value = false
    }
  }

  onMounted(load)
  onUnmounted(stopPoll)
</script>

<style scoped>
  .mac-collect-run__toolbar {
    justify-content: space-between;
    margin-bottom: 14px;
  }

  .mac-collect-run__actions {
    margin-left: auto;
  }

  .mac-collect-run__active {
    margin-bottom: 16px;
  }

  .mac-collect-run__err {
    color: #cf1322;
    font-size: 12px;
    margin: 8px 0;
  }

  .mac-collect-run__history {
    margin-top: 8px;
  }

  :deep(.mac-collect-run__row--selected > td) {
    background: #e6f4ff !important;
  }
</style>
