<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <div class="mac-stat-pv__toolbar">
      <div class="mac-flex-wrap">
        <span data-testid="stat-pv-filter-range">
          <a-range-picker
            v-model:value="filters.range"
            value-format="YYYY-MM-DD"
            :allow-clear="false"
            style="width: 240px"
          />
        </span>
        <a-input v-model:value="filters.uid" allow-clear :placeholder="$t('views.stat_pv.memberId')" style="width: 100px" data-testid="stat-pv-filter-uid" @press-enter="search" />
        <a-input v-model:value="filters.visitorId" allow-clear :placeholder="$t('views.stat_pv.visitorId')" style="width: 140px" data-testid="stat-pv-filter-visitor" @press-enter="search" />
        <a-input v-model:value="filters.route" allow-clear :placeholder="$t('views.stat_pv.route')" style="width: 140px" data-testid="stat-pv-filter-route" @press-enter="search" />
        <a-button type="primary" data-testid="stat-pv-search-btn" @click="search">{{ $t('views.common.query') }}</a-button>
      </div>
    </div>

    <a-table :columns="columns" :data-source="rows" :pagination="pagination" row-key="id" size="small" :scroll="{ x: 1190 }" @change="onTableChange">
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'created_at'">{{ formatMacTime(isoToUnix(record.created_at)) }}</template>
      </template>
    </a-table>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import { message } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import { isoToUnix } from '@/api/contentCommon'
  import { formatMacTime } from '@/utils/dateUtil'
  import { useI18n } from '@/hooks/useI18n'
  import {
    defaultStatPvRange,
    fetchStatPvList,
    statPvRangeDays,
    STAT_PV_MAX_RANGE_DAYS,
  } from '@/api/statPv'

  const { t } = useI18n()

  defineOptions({ name: 'StatPvIndexPage' })

  const pageTitle = computed(() => t('views.stat_pv.title'))
  const loading = ref(false)
  const rows = ref<Record<string, unknown>[]>([])
  const initialRange = defaultStatPvRange()
  const filters = reactive({
    range: [initialRange.from, initialRange.to] as [string, string],
    uid: '',
    visitorId: '',
    route: '',
  })
  const pager = reactive({ page: 1, limit: 20, total: 0 })

  const columns = computed(() => [
    { title: 'ID', dataIndex: 'id', key: 'id', width: 90 },
    { title: t('views.stat_pv.columnRoute'), dataIndex: 'route', key: 'route', width: 160 },
    { title: t('views.stat_pv.columnContent'), dataIndex: 'content_ref', key: 'content_ref', width: 120 },
    { title: t('views.stat_pv.columnVisitor'), dataIndex: 'visitor_id', key: 'visitor_id', width: 160 },
    { title: t('views.stat_pv.columnUserId'), dataIndex: 'user_id', key: 'user_id', width: 90 },
    { title: t('views.stat_pv.columnStay'), dataIndex: 'stay_ms', key: 'stay_ms', width: 90 },
    { title: t('views.stat_pv.columnPrevPath'), dataIndex: 'prev_path', key: 'prev_path', width: 180 },
    { title: t('views.stat_pv.columnReferer'), dataIndex: 'referer_host', key: 'referer_host', width: 140 },
    { title: t('views.stat_pv.columnTime'), key: 'created_at', width: 160 },
  ])
  const pagination = computed<TablePaginationConfig>(() => ({ current: pager.page, pageSize: pager.limit, total: pager.total, showSizeChanger: true, showTotal: (n) => t('views.stat_pv.totalCount', { n }) }))

  function query() {
    return {
      page: pager.page,
      limit: pager.limit,
      userId: filters.uid.trim(),
      visitorId: filters.visitorId.trim(),
      route: filters.route.trim(),
      from: String(filters.range[0] || ''),
      to: String(filters.range[1] || ''),
    }
  }

  function currentRange() {
    return { from: String(filters.range?.[0] || ''), to: String(filters.range?.[1] || '') }
  }

  function assertRangeValid(): boolean {
    const range = currentRange()
    if (!range.from || !range.to) {
      message.warning(t('views.stat_pv.rangeRequired'))
      return false
    }
    const days = statPvRangeDays(range)
    if (days <= 0 || (range.to < range.from)) {
      message.warning(t('views.stat_pv.rangeInvalid'))
      return false
    }
    if (days > STAT_PV_MAX_RANGE_DAYS) {
      message.warning(t('views.stat_pv.rangeTooLong', { n: STAT_PV_MAX_RANGE_DAYS }))
      return false
    }
    return true
  }

  async function load() {
    if (!assertRangeValid()) return
    loading.value = true
    try {
      const data = await fetchStatPvList(query())
      rows.value = data.list.map((row) => ({ ...row }))
      pager.total = data.total
      pager.page = data.page
      pager.limit = data.limit
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  function search() {
    pager.page = 1
    load()
  }

  function onTableChange(p: TablePaginationConfig) {
    pager.page = p.current || 1
    pager.limit = p.pageSize || 20
    load()
  }

  onMounted(load)
</script>

<style lang="less" scoped>
  .mac-stat-pv__toolbar { margin-bottom: 12px; }
</style>
