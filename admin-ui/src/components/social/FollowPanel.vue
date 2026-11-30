<!--
  面板组件：原独立页面收敛而来，由宿主页面的按钮 + 抽屉打开（不再单独占菜单项）。
-->
<template>
  <div class="mac-panel">
    <div class="mac-follow__toolbar">
      <a-input
        v-model:value="filters.user_id"
        allow-clear
        :placeholder="$t('components.panels.common.userIdPlaceholder')"
        style="width: 110px"
        data-testid="follow-filter-user"
      />
      <a-input
        v-model:value="filters.follow_uid"
        allow-clear
        :placeholder="$t('components.panels.follow.targetIdPlaceholder')"
        style="width: 120px"
        data-testid="follow-filter-target"
      />
      <a-select
        v-model:value="filters.status"
        allow-clear
        :placeholder="$t('components.panels.common.status')"
        style="width: 110px"
        :options="statusOptions"
        data-testid="follow-filter-status"
      />
      <a-select
        v-model:value="filters.mutual"
        allow-clear
        :placeholder="$t('components.panels.follow.colMutual')"
        style="width: 120px"
        :options="mutualOptions"
        data-testid="follow-filter-mutual"
      />
      <a-button type="primary" data-testid="follow-search-btn" @click="search">
        {{ $t('components.panels.common.search') }}
      </a-button>
      <a-button
        danger
        :disabled="!selectedKeys.length"
        :loading="deleting"
        data-testid="follow-batch-del-btn"
        @click="batchRemove"
      >
        {{ $t('components.panels.common.batchDelete') }}
      </a-button>
      <a-button :disabled="!selectedKeys.length" :loading="statusChanging" data-testid="follow-batch-unfollow-btn" @click="batchSetStatus(0)">
        {{ $t('components.panels.follow.forceUnfollow') }}
      </a-button>
      <a-button :disabled="!selectedKeys.length" :loading="statusChanging" data-testid="follow-batch-follow-btn" @click="batchSetStatus(1)">
        {{ $t('components.panels.follow.restoreFollow') }}
      </a-button>
    </div>
    <a-table
      :columns="columns"
      :data-source="rows"
      :pagination="pagination"
      :row-selection="rowSelection"
      :loading="loading"
      row-key="follow_id"
      size="small"
      data-testid="follow-table"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'user_id'">
          <MacUserCell :user-id="record.user_id" :name="record.user_name" :portrait="record.user_portrait" />
        </template>
        <template v-else-if="column.key === 'follow_uid'">
          <MacUserCell :user-id="record.follow_uid" :name="record.follow_user_name" :portrait="record.follow_portrait" />
        </template>
        <template v-else-if="column.key === 'status'">
          <a-tag :color="record.status === 1 ? 'green' : 'default'">
            {{
              record.status === 1
                ? $t('components.panels.follow.statusFollowing')
                : $t('components.panels.follow.statusUnfollowed')
            }}
          </a-tag>
        </template>
        <template v-else-if="column.key === 'mutual'">
          {{ record.mutual ? $t('components.panels.common.yes') : $t('components.panels.common.no') }}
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
  import { ApiError } from '@/adapters/http'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import { deleteFollows, setFollowStatus, fetchFollowList, type FollowRow } from '@/api/follow'
  import MacUserCell from '@/components/mac/MacUserCell.vue'
  import { useI18n } from '@/hooks/useI18n'

  defineOptions({ name: 'FollowPanel' })

  const { t } = useI18n()

  const loading = ref(false)
  const deleting = ref(false)
  const rows = ref<FollowRow[]>([])
  const selectedKeys = ref<string[]>([])
  const filters = reactive({ user_id: '', follow_uid: '', status: undefined as string | undefined, mutual: undefined as string | undefined })
  const mutualOptions = computed(() => [
    { label: t('components.panels.follow.mutualYes'), value: '1' },
    { label: t('components.panels.follow.mutualNo'), value: '0' },
  ])
  const pager = reactive({ page: 1, limit: 20, total: 0 })
  const statusOptions = computed(() => [
    { label: t('components.panels.follow.statusUnfollowed'), value: '0' },
    { label: t('components.panels.follow.statusFollowing'), value: '1' },
  ])
  const columns = computed(() => [
    { title: t('components.panels.follow.colUserId'), dataIndex: 'user_id', key: 'user_id', width: 170 },
    { title: t('components.panels.follow.colTargetId'), dataIndex: 'follow_uid', key: 'follow_uid', width: 170 },
    { title: t('components.panels.common.status'), key: 'status', width: 96 },
    { title: t('components.panels.follow.colMutual'), key: 'mutual', width: 72 },
    { title: t('components.panels.common.time'), key: 'created_at', width: 168 },
  ])
  const pagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.limit,
    total: pager.total,
    showSizeChanger: true,
    showTotal: (total) => t('components.panels.common.totalCount', { n: total }),
  }))
  const rowSelection = computed(() => ({
    selectedRowKeys: selectedKeys.value,
    onChange: (keys: (string | number)[]) => {
      selectedKeys.value = keys.map(String)
    },
  }))

  function formatTime(ts: number) {
    if (!ts) return '—'
    const d = new Date(ts * 1000)
    const p = (v: number) => String(v).padStart(2, '0')
    return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())} ${p(d.getHours())}:${p(d.getMinutes())}`
  }

  async function load() {
    loading.value = true
    try {
      const data = await fetchFollowList({
        page: pager.page,
        limit: pager.limit,
        user_id: filters.user_id.trim(),
        follow_uid: filters.follow_uid.trim(),
        status: filters.status,
        mutual: filters.mutual,
      })
      rows.value = data.list
      pager.total = data.total
      pager.page = data.page
      pager.limit = data.limit
      selectedKeys.value = []
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('components.panels.common.loadFailed'))
    } finally {
      loading.value = false
    }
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

  /** 批量启停（PATCH /admin/follows/status：status=0 等同取关，1 恢复关注） */
  const statusChanging = ref(false)
  function batchSetStatus(status: 0 | 1) {
    const keySet = new Set(selectedKeys.value)
    const pairs = rows.value
      .filter((r) => keySet.has(r.follow_id))
      .map((r) => ({ user_id: r.user_id, follow_uid: r.follow_uid }))
    if (!pairs.length) {
      message.warning(t('components.panels.common.selectFirst'))
      return
    }
    Modal.confirm({
      title:
        status === 0
          ? t('components.panels.follow.forceUnfollowConfirm', { n: pairs.length })
          : t('components.panels.follow.restoreFollowConfirm', { n: pairs.length }),
      onOk: async () => {
        statusChanging.value = true
        try {
          await setFollowStatus(pairs, status)
          message.success(t('components.panels.common.saveSuccess'))
          selectedKeys.value = []
          await load()
        } catch (e) {
          message.error(e instanceof ApiError ? e.message : t('components.panels.common.loadFailed'))
        } finally {
          statusChanging.value = false
        }
      },
    })
  }

  function batchRemove() {
    const keySet = new Set(selectedKeys.value)
    const pairs = rows.value
      .filter((r) => keySet.has(r.follow_id))
      .map((r) => ({ user_id: r.user_id, follow_uid: r.follow_uid }))
    if (!pairs.length) {
      message.warning(t('components.panels.common.selectFirst'))
      return
    }
    Modal.confirm({
      title: t('components.panels.common.confirmBatchDelete', { n: pairs.length }),
      okType: 'danger',
      onOk: async () => {
        deleting.value = true
        try {
          await deleteFollows(pairs)
          message.success(t('components.panels.common.deleteSuccess'))
          await load()
        } catch (e) {
          message.error(e instanceof Error ? e.message : t('components.panels.common.operateFailed'))
        } finally {
          deleting.value = false
        }
      },
    })
  }

  onMounted(load)
</script>

<style lang="less" scoped>
  .mac-follow__toolbar {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-bottom: 12px;
  }
</style>
