<!--
  面板组件：原独立页面收敛而来，由「站内搜索服务」页的按钮 + 抽屉打开（不再占菜单项）。
-->
<template>
  <div class="mac-panel">
    <div class="mac-search-log__toolbar">
      <a-input
        v-model:value="filters.keyword"
        :placeholder="$t('components.panels.searchLog.keywordPlaceholder')"
        allow-clear
        style="width: 200px"
        data-testid="search-log-keyword"
        @press-enter="search"
      />
      <a-select
        v-model:value="filters.mid"
        allow-clear
        :placeholder="$t('components.panels.common.module')"
        style="width: 140px"
        :options="midOptions"
        data-testid="search-log-mid"
      />
      <a-button type="primary" data-testid="search-log-search-btn" @click="search">
        {{ $t('components.panels.common.query') }}
      </a-button>
      <a-button v-if="canRefresh" :loading="refreshing" data-testid="search-log-refresh-hot-btn" @click="refreshHot">
        {{ $t('components.panels.searchLog.refreshHot') }}
      </a-button>
    </div>
    <a-table
      data-testid="search-log-table"
      row-key="id"
      :columns="columns"
      :data-source="rows"
      :pagination="pagination"
      :loading="loading"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'mid'">{{ midLabel(record.mid) }}</template>
      </template>
    </a-table>
  </div>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import { message } from 'ant-design-vue'
  import { fetchCurrentAdmin } from '@/api/admin'
  import { fetchSearchLogList, refreshSearchHot, type SearchLogRow } from '@/api/searchLog'
  import { useI18n } from '@/hooks/useI18n'

  defineOptions({ name: 'SearchLogPanel' })

  const { t } = useI18n()

  const MID_LABEL_KEYS: Record<string, string> = {
    0: 'components.panels.common.moduleAll',
    1: 'components.panels.common.moduleVod',
    2: 'components.panels.common.moduleArt',
    12: 'components.panels.common.moduleManga',
  }
  const midLabel = (mid: number | string) => {
    const key = MID_LABEL_KEYS[String(mid)]
    return key ? t(key) : String(mid)
  }

  const loading = ref(false)
  const rows = ref<SearchLogRow[]>([])
  const pager = reactive({ page: 1, limit: 20, total: 0 })
  const filters = reactive<{ keyword: string; mid?: number }>({ keyword: '', mid: undefined })

  const midOptions = computed(() =>
    [0, 1, 2, 12].map((value) => ({ value, label: t(MID_LABEL_KEYS[String(value)] ?? '') })),
  )

  const columns = computed(() => [
    { title: 'ID', dataIndex: 'id', key: 'id', width: 72 },
    { title: t('components.panels.searchLog.colKeyword'), dataIndex: 'keyword', key: 'keyword' },
    { title: t('components.panels.common.module'), dataIndex: 'mid', key: 'mid', width: 100 },
    { title: t('components.panels.searchLog.colLang'), dataIndex: 'lang', key: 'lang', width: 88 },
    { title: t('components.panels.searchLog.colCreatedAt'), dataIndex: 'created_at', key: 'created_at', width: 180 },
  ])

  const pagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.limit,
    total: pager.total,
    showSizeChanger: true,
    showTotal: (total) => t('components.panels.common.totalCount', { n: total }),
  }))

  async function load() {
    loading.value = true
    try {
      const data = await fetchSearchLogList({
        page: pager.page,
        limit: pager.limit,
        keyword: filters.keyword,
        mid: filters.mid,
      })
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

  // 「刷新热词」要 search_log.refresh 权限（`*` = 全部）；没有该权限的管理员不显示按钮，拿不到自身权限时同样不显示。
  const canRefresh = ref(false)
  onMounted(async () => {
    try {
      const me = await fetchCurrentAdmin()
      canRefresh.value = me.auth.includes('*') || me.auth.includes('search_log.refresh')
    } catch {
      /* 拿不到自身权限就不显示按钮；后端仍会校验 */
    }
  })

  const refreshing = ref(false)
  async function refreshHot() {
    refreshing.value = true
    try {
      const result = await refreshSearchHot()
      if (result.locked) {
        message.success(t('components.panels.searchLog.refreshHotDone', { n: result.rows }))
      } else {
        message.info(t('components.panels.searchLog.refreshHotBusy'))
      }
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('components.panels.common.loadFailed'))
    } finally {
      refreshing.value = false
    }
  }

  function search() {
    pager.page = 1
    load()
  }

  function onTableChange(p: TablePaginationConfig) {
    pager.page = p.current ?? 1
    pager.limit = p.pageSize ?? 20
    load()
  }

  load()
</script>

<style lang="less" scoped>
  .mac-search-log__toolbar {
    display: flex;
    flex-wrap: wrap;
    gap: 12px;
    margin-bottom: 16px;
  }
</style>
