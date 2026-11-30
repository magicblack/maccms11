<template>
  <MacPageShell :title="page.title || title" :loading="loading" :show-footer="false" data-testid="make-index-page">
    <a-card size="small">
      <a-space direction="vertical" size="large" style="width: 100%">
        <a-alert type="info" show-icon :message="$t('views.make.index.lastMakeTime', { time: page.last_make_time || '—' })" />

        <a-form layout="inline">
          <a-form-item :label="$t('views.make.index.k4722bc')">
            <a-radio-group v-model:value="wapMode" button-style="solid" data-testid="make-index-wap-toggle" @change="onWapChange">
              <a-radio-button :value="false">{{ $t('views.make.index.keb35b6') }}</a-radio-button>
              <a-radio-button :value="true">{{ $t('views.make.index.k740cc2') }}</a-radio-button>
            </a-radio-group>
          </a-form-item>
        </a-form>

        <div v-if="progressVisible" class="mac-make-index__progress">
          <div class="mac-make-index__progress-label">{{ $t('views.make.index.k623a9b') }}</div>
          <a-progress :percent="progress" :status="progress >= 100 ? 'success' : 'active'" />
          <div class="mac-make-index__progress-label">{{ progressText }}</div>
        </div>

        <a-space>
          <a-button type="primary" :loading="submitting" data-testid="make-index-run" @click="submit">{{ $t('views.make.index.startGenerate') }}</a-button>
          <a-button @click="load">{{ $t('views.make.index.refreshStatus') }}</a-button>
        </a-space>
      </a-space>
    </a-card>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
  import { useRoute, useRouter } from 'vue-router'
  import { message } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import { useI18n } from '@/hooks/useI18n'
  import { ApiError } from '@/adapters/http/types'
  import {
    createWarmTask,
    fetchLatestWarmTask,
    fetchWarmTask,
    isWarmTaskRunning,
    warmTaskPercent,
    type StaticWarmTask,
  } from '@/api/pageCache'

  type MakeIndexPage = {
    title?: string
    wap?: boolean
    last_make_time?: string
    progress?: number
  }

  const { t } = useI18n()

  defineOptions({ name: 'MakeIndexPage' })

  const route = useRoute()
  const router = useRouter()
  const isWap = computed(() => String(route.meta?.macAction || '').includes('ac2=wap'))
  const title = computed(() => (isWap.value ? t('views.make.index.generateWapHome') : t('views.make.index.generateHome')))

  const loading = ref(false)
  /** 建单请求在途中（只在这段时间禁用/转圈按钮，任务跑起来后按钮恢复可点） */
  const submitting = ref(false)
  /** 正在轮询某个任务（驱动进度区显示） */
  const polling = ref(false)
  const page = ref<MakeIndexPage>({})
  const progress = ref(0)
  const wapMode = ref(false)
  const task = ref<StaticWarmTask | null>(null)
  let timer: ReturnType<typeof setInterval> | null = null

  const progressVisible = computed(() => polling.value || progress.value > 0)
  const progressText = computed(() => {
    const current = task.value
    if (!current) return ''
    return t('views.make.opt.progress', {
      done: current.success_count + current.failed_count,
      total: current.total_planned ?? '—',
      ok: current.success_count,
      fail: current.failed_count,
    })
  })

  watch(isWap, (wap) => {
    wapMode.value = wap
  }, { immediate: true })

  function stopPolling() {
    if (timer) clearInterval(timer)
    timer = null
  }

  function applyTask(next: StaticWarmTask) {
    task.value = next
    progress.value = warmTaskPercent(next)
    if (next.finished_at) page.value.last_make_time = next.finished_at
  }

  function startPolling(id: number) {
    stopPolling()
    polling.value = true
    timer = setInterval(async () => {
      try {
        const next = await fetchWarmTask(id)
        applyTask(next)
        if (!isWarmTaskRunning(next)) {
          stopPolling()
          polling.value = false
          if (next.status === 'done') message.success(t('views.make.index.generateDone'))
          else message.error(next.error_message || t('views.make.index.generateFailed'))
        }
      } catch (e) {
        stopPolling()
        polling.value = false
        message.error(e instanceof Error ? e.message : t('views.make.index.generateFailed'))
      }
    }, 2000)
  }

  function reportWarmError(e: unknown) {
    if (e instanceof ApiError) {
      if (e.error === 'static_disabled') {
        message.warning(t('views.make.opt.staticDisabled'))
        return
      }
      if (e.error === 'static_warm_already_running') {
        message.warning(t('views.make.opt.warmRunning'))
        return
      }
      message.error(e.message)
      return
    }
    message.error(e instanceof Error ? e.message : t('views.make.index.generateFailed'))
  }

  async function load() {
    loading.value = true
    try {
      const latest = await fetchLatestWarmTask()
      if (!latest) {
        progress.value = 0
        return
      }
      applyTask(latest)
      if (isWarmTaskRunning(latest)) {
        startPolling(latest.id)
      } else {
        polling.value = false
      }
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  /**
   * 生成首页：PC 与 WAP 首页是同一页型的两个设备维度（v10 `ac2=wap`）。
   *
   * `submitting` 只圈住「建单请求在途」这一小段，任务跑起来后按钮恢复可点——
   * 再点一次会由服务端按「同一时间只允许一个预热任务」拒绝（422
   * `static_warm_already_running`），此时给出提示并可继续点，与验收第 ③ 条一致。
   */
  async function submit() {
    if (submitting.value) return
    submitting.value = true
    progress.value = 0
    try {
      const created = await createWarmTask({
        page_types: ['home'],
        devices: wapMode.value ? ['wap'] : ['pc'],
      })
      applyTask(created)
      message.success(t('views.make.opt.alreadySubmit'))
      startPolling(created.id)
    } catch (e) {
      polling.value = false
      reportWarmError(e)
    } finally {
      submitting.value = false
    }
  }

  function onWapChange() {
    const target = wapMode.value ? '/mac/8/make/index?ac2=wap' : '/mac/8/make/index'
    if (route.fullPath.replace(/^#/, '') !== target) {
      router.push(target)
    } else {
      load()
    }
  }

  onMounted(load)
  onBeforeUnmount(stopPolling)
</script>

<style lang="less" scoped>
  .mac-make-index__progress {
    max-width: 480px;
  }

  .mac-make-index__progress-label {
    margin-bottom: 8px;
    color: rgba(0, 0, 0, 0.65);
  }
</style>
