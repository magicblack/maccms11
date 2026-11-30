<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <div class="mac-cj-col-content__toolbar">
      <a-button @click="goBack">{{ $t('views.cj.colContent.k5f2358') }}</a-button>
      <a-button
        type="primary"
        :loading="running"
        data-testid="cj-col-content-run"
        @click="runBatch"
      >
        {{ running ? $t('views.cj.colContent.collecting') : $t('views.cj.colContent.startCollect') }}
      </a-button>
    </div>

    <a-alert
      type="info"
      show-icon
      class="mac-cj-col-content__tip"
      :message="$t('views.cj.colContent.kd8e65b')"
    />

    <div v-if="logs.length" class="mac-cj-col-content__logs" data-testid="cj-col-content-logs">
      <div v-for="(line, idx) in logs" :key="idx">{{ line }}</div>
    </div>

    <a-result v-if="done" status="success" :title="$t('views.cj.colContent.collectDone')" :sub-title="$t('views.cj.colContent.kb795db')" />
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, ref } from 'vue'
  import { useRoute, useRouter } from 'vue-router'
  import { message } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import { runCjColContent } from '@/api/cj'
  import { useI18n, transformI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'CjColContentPage' })

  const route = useRoute()
  const router = useRouter()
  const loading = ref(false)
  const running = ref(false)
  const done = ref(false)
  const logs = ref<string[]>([])

  const nodeId = computed(() => Number(route.query.id || 0))
  const pageTitle = computed(() => transformI18n(route.meta?.title as string) || t('views.cj.collectContent'))

  function moduleBase() {
    const mod = String(route.meta?.moduleKey || '9')
    return `/mac/${mod}`
  }

  function goBack() {
    router.push(`${moduleBase()}/cj/index`)
  }

  async function runBatch() {
    if (!nodeId.value) {
      message.warning(t('views.cj.colContent.kc909ba'))
      return
    }
    running.value = true
    done.value = false
    logs.value = []
    try {
      // v11 取内容是一次投递到队列（`POST /admin/cj-nodes/{id}/fetch-content`），没有 v10 的分批翻页；进度以日志里的投递条数为准
      const data = await runCjColContent({ id: nodeId.value })
      logs.value.push(...(data.logs || []))
      done.value = true
      message.success(t('views.cj.colContent.collectDone'))
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.cj.colContent.collectFailed'))
    } finally {
      running.value = false
    }
  }

  onMounted(() => {
    loading.value = false
  })
</script>

<style scoped>
  .mac-cj-col-content__toolbar {
    display: flex;
    gap: 8px;
    margin-bottom: 12px;
  }

  .mac-cj-col-content__tip {
    margin-bottom: 12px;
  }

  .mac-cj-col-content__logs {
    max-height: 320px;
    overflow: auto;
    padding: 12px;
    background: #fafafa;
    border: 1px solid #f0f0f0;
    border-radius: 4px;
    font-size: 12px;
    line-height: 22px;
  }
</style>
