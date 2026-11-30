<!--
  面板组件：原独立页面收敛而来，由宿主页面的按钮 + 抽屉打开（不再单独占菜单项）。
-->
<template>
  <div class="mac-panel">
    <div class="mac-share__toolbar">
      <a-select
        v-model:value="filters.mid"
        allow-clear
        :placeholder="$t('components.panels.common.module')"
        style="width: 110px"
        :options="midOptions"
        data-testid="share-filter-mid"
      />
      <a-input
        v-model:value="filters.rid"
        allow-clear
        :placeholder="$t('components.panels.share.ridPlaceholder')"
        style="width: 110px"
        data-testid="share-filter-rid"
      />
      <a-input
        v-model:value="filters.platform"
        allow-clear
        :maxlength="30"
        :placeholder="$t('components.panels.common.platform')"
        style="width: 120px"
        data-testid="share-filter-platform"
      />
      <a-input
        v-model:value="filters.user_id"
        allow-clear
        :placeholder="$t('components.panels.common.userIdPlaceholder')"
        style="width: 110px"
        data-testid="share-filter-user"
      />
      <a-button type="primary" data-testid="share-search-btn" @click="search">
        {{ $t('components.panels.common.search') }}
      </a-button>
      <a-button danger :disabled="!selectedKeys.length" data-testid="share-batch-del-btn" @click="batchRemove">
        {{ $t('components.panels.common.batchDelete') }}
      </a-button>
      <a-button danger data-testid="share-clear-btn" @click="clearFiltered">
        {{ $t('components.panels.share.clearFiltered') }}
      </a-button>
    </div>
    <a-table
      :columns="columns"
      :data-source="rows"
      :pagination="pagination"
      :row-selection="{ selectedRowKeys: selectedKeys, onChange: (keys: number[]) => (selectedKeys = keys) }"
      row-key="share_id"
      size="small"
      data-testid="share-table"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'user_id'">
          <MacUserCell :user-id="record.user_id" :name="record.user_name" :portrait="record.user_portrait" />
        </template>
        <template v-else-if="column.key === 'created_at'">
          {{ formatTime(record.created_at) }}
        </template>
      </template>
    </a-table>
  </div>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import { Modal, message } from 'ant-design-vue'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import { clearShares, deleteShares, fetchShareList, SHARE_MID_OPTIONS, type ShareRow } from '@/api/share'
  import MacUserCell from '@/components/mac/MacUserCell.vue'
  import { useI18n } from '@/hooks/useI18n'

  defineOptions({ name: 'SharePanel' })

  const { t } = useI18n()

  const MID_LABEL_KEYS: Record<string, string> = {
    1: 'components.panels.common.moduleVod',
    2: 'components.panels.common.moduleArt',
    12: 'components.panels.common.moduleManga',
  }

  const loading = ref(false)
  const rows = ref<ShareRow[]>([])
  const filters = reactive({ mid: undefined as number | undefined, rid: '', platform: '', user_id: '' })
  const selectedKeys = ref<number[]>([])
  const pager = reactive({ page: 1, limit: 20, total: 0 })
  const midOptions = computed(() =>
    SHARE_MID_OPTIONS.map((o) => ({ ...o, label: t(MID_LABEL_KEYS[String(o.value)] ?? '') || o.label })),
  )
  const columns = computed(() => [
    { title: 'ID', dataIndex: 'share_id', key: 'share_id', width: 72 },
    { title: t('components.panels.common.user'), dataIndex: 'user_id', key: 'user_id', width: 170 },
    { title: 'mid', dataIndex: 'mid', key: 'mid', width: 64 },
    { title: 'rid', dataIndex: 'rid', key: 'rid', width: 80 },
    { title: t('components.panels.common.platform'), dataIndex: 'platform', key: 'platform', width: 100 },
    { title: 'IP', dataIndex: 'ip', key: 'ip', width: 120 },
    { title: t('components.panels.share.colShareDate'), dataIndex: 'share_date', key: 'share_date', width: 110 },
    { title: t('components.panels.common.time'), key: 'created_at', width: 150 },
  ])
  const pagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.limit,
    total: pager.total,
    showSizeChanger: true,
    showTotal: (total) => t('components.panels.common.totalCount', { n: total }),
  }))

  function formatTime(ts: number) {
    if (!ts) return '—'
    const d = new Date(ts * 1000)
    const p = (v: number) => String(v).padStart(2, '0')
    return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())} ${p(d.getHours())}:${p(d.getMinutes())}`
  }

  /**
   * 列表当前实际显示的那批记录所用的筛选。「按条件清空」用它，不读输入框现值——
   * 输入框改了（或点 × 清掉）没点搜索时，列表仍是旧筛选的结果，按现值删会删到列表外的记录（空条件 = 整表）。
   */
  const appliedFilters = ref<ShareFilters>(emptyFilters())

  async function load() {
    loading.value = true
    try {
      const query = currentFilters()
      const data = await fetchShareList({ page: pager.page, limit: pager.limit, ...query })
      appliedFilters.value = query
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

  type ShareFilters = { mid: string; rid: string; platform: string; user_id: string }

  function emptyFilters(): ShareFilters {
    return { mid: '', rid: '', platform: '', user_id: '' }
  }

  /** 输入框现值（只用于发起查询） */
  function currentFilters(): ShareFilters {
    return {
      mid: filters.mid !== undefined ? String(filters.mid) : '',
      rid: filters.rid.trim(),
      platform: filters.platform.trim(),
      user_id: filters.user_id.trim(),
    }
  }

  function batchRemove() {
    const ids = [...selectedKeys.value]
    Modal.confirm({
      title: t('components.panels.common.confirmBatchDelete', { n: ids.length }),
      okType: 'danger',
      onOk: async () => {
        try {
          await deleteShares(ids)
          message.success(t('components.panels.common.deleteSuccess'))
          selectedKeys.value = []
          await load()
        } catch (e) {
          message.error(e instanceof Error ? e.message : t('components.panels.common.operateFailed'))
        }
      },
    })
  }

  /** 确认框里列出将按哪些条件删除，如「模块=影片、内容 ID=5」 */
  function describeFilters(f: ShareFilters): string {
    const parts: string[] = []
    if (f.mid) parts.push(`${t('components.panels.common.module')}=${midOptions.value.find((o) => String(o.value) === f.mid)?.label ?? f.mid}`)
    if (f.rid) parts.push(`${t('components.panels.share.ridPlaceholder')}=${f.rid}`)
    if (f.platform) parts.push(`${t('components.panels.common.platform')}=${f.platform}`)
    if (f.user_id) parts.push(`${t('components.panels.common.userIdPlaceholder')}=${f.user_id}`)
    return parts.join(t('components.panels.share.conditionSeparator'))
  }

  /**
   * 按列表已应用的筛选清空（v10 `ShareLog::del()` 只有 `all=1` 整表清空，按筛选清空是 v11 增量）。删的必须是列表正显示的那批：
   * 用 {@link appliedFilters}，确认框写明条件与条数（条数 = 列表 total，同一次查询得出）。
   */
  function clearFiltered() {
    const applied = { ...appliedFilters.value }
    const conditions = describeFilters(applied)
    Modal.confirm({
      title: conditions
        ? t('components.panels.share.clearFilteredConfirmWith', { conditions, n: pager.total })
        : t('components.panels.share.clearAllConfirm', { n: pager.total }),
      okType: 'danger',
      onOk: async () => {
        try {
          await clearShares(applied)
          message.success(t('components.panels.common.deleteSuccess'))
          selectedKeys.value = []
          await load()
        } catch (e) {
          message.error(e instanceof Error ? e.message : t('components.panels.common.operateFailed'))
        }
      },
    })
  }

  function search() {
    pager.page = 1
    load()
  }

  function onTableChange(pag: TablePaginationConfig) {
    pager.page = pag.current || 1
    pager.limit = pag.pageSize || 20
    load()
  }

  onMounted(load)
</script>

<style lang="less" scoped>
  .mac-share__toolbar {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-bottom: 12px;
  }
</style>
