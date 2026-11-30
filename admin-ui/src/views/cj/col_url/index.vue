<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <div class="mac-cj-col-url__toolbar">
      <a-button @click="goBack">{{ $t('views.cj.colUrl.k5f2358') }}</a-button>
      <a-button type="primary" :loading="starting" data-testid="cj-col-url-start" @click="startFetch">
        {{ $t('views.cj.colUrl.kb85fb0') }}
      </a-button>
      <a-button :loading="loading" data-testid="cj-col-url-refresh" @click="load">
        {{ $t('views.cj.colUrl.refreshList') }}
      </a-button>
    </div>

    <a-card v-if="summary" size="small" class="mac-cj-col-url__summary">
      <div><strong>{{ $t('views.cj.colUrl.list') }}</strong>{{ summary.url_list }}</div>
      <div>
        {{ $t('views.cj.colUrl.kfbd2b1') }} {{ summary.total }} {{ $t('views.cj.colUrl.k57c072') }} {{ summary.re }} {{ $t('views.cj.colUrl.k031571') }}
        {{ summary.total - summary.re }} {{ $t('views.cj.colUrl.k7c8248') }} {{ summary.page }}/{{ summary.total_page }} {{ $t('views.cj.colUrl.k1c09ed') }}
      </div>
    </a-card>

    <a-table
      data-testid="cj-col-url-table"
      :columns="columns"
      :data-source="rows"
      :pagination="pagination"
      row-key="url"
      size="small"
      :scroll="{ x: 720 }"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record, index }">
        <template v-if="column.key === 'index'">
          {{ (pager.page - 1) * pager.limit + index + 1 }}
        </template>
        <template v-else-if="column.key === 'url'">
          <a :href="record.url" target="_blank" rel="noopener noreferrer">{{ record.url }}</a>
        </template>
      </template>
    </a-table>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref, watch } from 'vue'
  import { useRoute, useRouter } from 'vue-router'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import { message } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import { fetchCjColUrl, startCjFetchUrls, type CjUrlRow } from '@/api/cj'
  import { useI18n, transformI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'CjColUrlPage' })

  const route = useRoute()
  const router = useRouter()
  const loading = ref(false)
  const starting = ref(false)
  const rows = ref<CjUrlRow[]>([])
  const summary = ref<{
    url_list: string
    total: number
    re: number
    total_page: number
    page: number
  } | null>(null)

  const pager = reactive({ page: 1, limit: 20, total: 0, totalPage: 1 })
  const nodeId = computed(() => Number(route.query.id || 0))
  const pageTitle = computed(() => transformI18n(route.meta?.title as string) || t('views.cj.collectUrl'))

  const columns = computed(() => [
    { title: t('views.cj.colUrl.index'), key: 'index', width: 72 },
    { title: t('views.cj.colUrl.link'), key: 'url', dataIndex: 'url' },
    { title: t('views.common.name'), dataIndex: 'title', key: 'title', width: 220 },
  ])

  const pagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.limit,
    total: pager.totalPage * pager.limit,
    showTotal: () => t('views.cj.colUrl.pageIndicator', { page: pager.page, total: pager.totalPage }),
  }))

  function moduleBase() {
    const mod = String(route.meta?.moduleKey || '9')
    return `/mac/${mod}`
  }

  function goBack() {
    router.push(`${moduleBase()}/cj/index`)
  }

  async function startFetch() {
    if (!nodeId.value) {
      message.warning(t('views.cj.colUrl.kc909ba'))
      return
    }
    starting.value = true
    try {
      const res = await startCjFetchUrls(nodeId.value)
      message.success(t('views.cj.colUrl.queuedTasksHint', { n: res?.queued ?? 0 }))
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.cj.colUrl.kefb08e'))
    } finally {
      starting.value = false
    }
  }

  async function load() {
    if (!nodeId.value) {
      message.warning(t('views.cj.colUrl.kc909ba'))
      return
    }
    loading.value = true
    try {
      const data = await fetchCjColUrl({ id: nodeId.value, page: pager.page })
      rows.value = data.list || []
      summary.value = {
        url_list: data.url_list,
        total: data.total,
        re: data.re,
        total_page: data.total_page,
        page: data.page,
      }
      pager.page = data.page || pager.page
      pager.totalPage = data.total_page || 1
      pager.total = data.total || 0
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  function onTableChange(pag: TablePaginationConfig) {
    pager.page = pag.current || 1
    load()
  }

  watch(
    () => route.query.id,
    () => {
      pager.page = 1
      load()
    },
  )

  onMounted(load)
</script>

<style scoped>
  .mac-cj-col-url__toolbar {
    display: flex;
    gap: 8px;
    margin-bottom: 12px;
  }

  .mac-cj-col-url__summary {
    margin-bottom: 12px;
  }
</style>
