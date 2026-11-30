<!--
  面板组件：原独立页面收敛而来，由宿主页面的按钮 + 抽屉打开（不再单独占菜单项）。
  会员三级分销统计（`GET /admin/users/{id}/reward`，#252，v10 `User::reward`）：
  下线列表 + 各级下线数 + 累计返佣积分；`level` 不传列一二三级，传 1/2/3 只列该级。
-->
<template>
  <div class="mac-panel">
    <div class="mac-reward__toolbar">
      <a-input
        v-model:value="userId"
        allow-clear
        :placeholder="$t('components.panels.reward.userIdPlaceholder')"
        style="width: 160px"
        data-testid="reward-user-input"
        @press-enter="search"
      />
      <a-input
        v-model:value="wd"
        allow-clear
        :placeholder="$t('components.panels.reward.wdPlaceholder')"
        style="width: 160px"
        data-testid="reward-wd-input"
        @press-enter="search"
      />
      <a-select
        v-model:value="level"
        allow-clear
        :placeholder="$t('components.panels.reward.levelAll')"
        style="width: 130px"
        :options="levelOptions"
        data-testid="reward-level-select"
      />
      <a-button type="primary" :loading="loading" data-testid="reward-search-btn" @click="search">
        {{ $t('components.panels.common.search') }}
      </a-button>
      <span v-if="summary" class="mac-reward__summary" data-testid="reward-summary">
        {{ $t('components.panels.reward.summary', {
          l1: summary.level_1.count,
          p1: summary.level_1.points,
          l2: summary.level_2.count,
          p2: summary.level_2.points,
          l3: summary.level_3.count,
          p3: summary.level_3.points,
        }) }}
      </span>
    </div>

    <a-table
      :columns="columns"
      :data-source="rows"
      :pagination="pagination"
      :loading="loading"
      row-key="id"
      size="small"
      data-testid="reward-table"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'level'">
          <a-tag>{{ $t('components.panels.reward.levelN', { n: record.level }) }}</a-tag>
        </template>
        <template v-else-if="column.key === 'status'">
          <a-tag :color="record.status === 1 ? 'green' : 'default'">
            {{ record.status === 1 ? $t('components.panels.common.enabled') : $t('components.panels.common.disabled') }}
          </a-tag>
        </template>
        <template v-else-if="column.key === 'created_at'">
          {{ formatTime(record.created_at) }}
        </template>
      </template>
    </a-table>
  </div>
</template>

<script lang="ts" setup>
  import { computed, onMounted, ref } from 'vue'
  import { message } from 'ant-design-vue'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import { fetchRewardStats, type RewardStatDownline, type RewardStatSummary } from '@/api/userSocial'
  import { useI18n } from '@/hooks/useI18n'

  defineOptions({ name: 'RewardPanel' })

  /** 会员列表「分销」入口带入该会员 id 并直接查询 */
  const props = defineProps<{ initialUserId?: number }>()

  const { t } = useI18n()

  const loading = ref(false)
  const userId = ref(props.initialUserId ? String(props.initialUserId) : '')
  const wd = ref('')
  const level = ref<number | undefined>(undefined)
  const rows = ref<RewardStatDownline[]>([])
  const summary = ref<RewardStatSummary | null>(null)
  const pager = ref({ page: 1, limit: 20, total: 0 })

  const levelOptions = computed(() => [
    { label: t('components.panels.reward.level1'), value: 1 },
    { label: t('components.panels.reward.level2'), value: 2 },
    { label: t('components.panels.reward.level3'), value: 3 },
  ])

  const columns = computed(() => [
    { title: 'ID', dataIndex: 'id', key: 'id', width: 72 },
    { title: t('components.panels.common.user'), dataIndex: 'name', key: 'name', width: 140 },
    { title: t('components.panels.common.status'), key: 'status', width: 80 },
    { title: t('components.panels.reward.level'), key: 'level', width: 80 },
    { title: t('components.panels.common.time'), key: 'created_at', width: 150 },
  ])

  const pagination = computed<TablePaginationConfig>(() => ({
    current: pager.value.page,
    pageSize: pager.value.limit,
    total: pager.value.total,
    showSizeChanger: true,
    showTotal: (n) => t('components.panels.common.totalCount', { n }),
  }))

  /** 服务端给 ISO 串（可空），统一显示到分钟 */
  function formatTime(raw: string | null | undefined) {
    if (!raw) return '—'
    const d = new Date(String(raw).replace(' ', 'T'))
    if (Number.isNaN(d.getTime())) return String(raw)
    const p = (v: number) => String(v).padStart(2, '0')
    return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())} ${p(d.getHours())}:${p(d.getMinutes())}`
  }

  async function load() {
    const id = Number(userId.value)
    if (!id || id <= 0) {
      message.warning(t('components.panels.reward.userIdPlaceholder'))
      return
    }
    loading.value = true
    try {
      const data = await fetchRewardStats(id, {
        page: pager.value.page,
        limit: pager.value.limit,
        level: level.value,
        wd: wd.value,
      })
      rows.value = data.list
      summary.value = data.summary
      pager.value.total = data.total
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('components.panels.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  function onTableChange(pag: TablePaginationConfig) {
    pager.value.page = pag.current || 1
    pager.value.limit = pag.pageSize || 20
    load()
  }

  function search() {
    pager.value.page = 1
    load()
  }

  onMounted(() => {
    if (props.initialUserId) load()
  })
</script>

<style lang="less" scoped>
  .mac-reward__toolbar {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    align-items: center;
    margin-bottom: 12px;
  }

  .mac-reward__summary {
    color: var(--mac-admin-muted, #64748b);
    font-size: 13px;
  }
</style>
