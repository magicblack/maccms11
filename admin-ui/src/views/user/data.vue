<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <div class="mac-user__toolbar">
      <div class="mac-flex-wrap mac-user__filters">
        <div
          data-testid="user-filter-status"
          :data-option-labels="userStatusOptions.map((o) => o.label).join('|')"
          style="display: inline-block"
        >
          <a-select
            v-model:value="filters.status"
            allow-clear
            :placeholder="$t('views.common.status')"
            style="width: 120px"
            :options="userStatusOptions"
          />
        </div>
        <a-select
          v-model:value="filters.group_id"
          allow-clear
          :placeholder="$t('views.user.data.k8835de')"
          style="width: 140px"
          :options="groupFilterOptions"
          data-testid="user-filter-group"
        />
        <a-input
          v-model:value="filters.name"
          allow-clear
          :placeholder="$t('views.user.data.searchAccount')"
          style="width: 200px"
          data-testid="user-search-input"
          @press-enter="search"
        />
        <a-input
          v-model:value="filters.nick_name"
          allow-clear
          :placeholder="$t('views.user.data.searchNickname')"
          style="width: 200px"
          data-testid="user-search-nick-input"
          @press-enter="search"
        />
        <a-button type="primary" data-testid="user-search-btn" @click="search">{{ $t('views.common.search') }}</a-button>
        <a-button data-testid="user-create-btn" @click="goCreate">{{ $t('views.user.data.createUser') }}</a-button>
        <a-button data-testid="user-invite-codes-btn" @click="onGenerateInviteCodes">{{ $t('views.user.data.generateInviteCodes') }}</a-button>
        <a-dropdown :disabled="!selectedKeys.length">
          <a-button data-testid="user-batch-status-btn">
            {{ $t('views.user.data.batchStatus') }}
            <span v-if="selectedKeys.length" class="mac-user__picked">({{ selectedKeys.length }})</span>
          </a-button>
          <template #overlay>
            <a-menu @click="onBatchStatusMenu">
              <a-menu-item v-for="opt in batchStatusOptions" :key="opt.value">{{ opt.label }}</a-menu-item>
            </a-menu>
          </template>
        </a-dropdown>
        <a-button danger :disabled="!selectedKeys.length" data-testid="user-batch-delete-btn" @click="onBatchDelete">
          {{ $t('views.user.data.batchDelete') }}<span v-if="selectedKeys.length" class="mac-user__picked">({{ selectedKeys.length }})</span>
        </a-button>
      </div>
    </div>

    <a-table
      :columns="columns"
      :data-source="rows"
      :pagination="pagination"
      :row-selection="rowSelection"
      row-key="id"
      size="small"
      :scroll="{ x: 1200 }"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'status'">
          <a-tag :color="statusColor(record.status)">
            {{ USER_STATUS_LABEL[Number(record.status)] || record.status }}
          </a-tag>
        </template>
        <template v-else-if="column.key === 'groups'">
          {{ formatGroupNames(record.group_ids) }}
        </template>
        <template v-else-if="column.key === 'invite_code'">
          <a-tag>{{ record.invite_code || '—' }}</a-tag>
        </template>
        <template v-else-if="column.key === 'login_at'">
          <!-- ：列语义是「最后登录」＝最近一次登录，照 v10 后台
               `user/index.html` 展示 `user_login_time`，取 `login_at`（本次/最近）；
               `last_login_at` 只是「上一次登录」，仅作登录统计从未写入时的兜底。 -->
          {{ formatIso(record.login_at || record.last_login_at) }}
        </template>
        <template v-else-if="column.key === 'vip_end_at'">
          {{ formatIso(record.vip_end_at) }}
        </template>
        <template v-else-if="column.key === 'action'">
          <a-space>
            <a data-testid="user-edit-link" @click="goEdit((record as AdminUserSummary))">{{ $t('views.user.data.manage') }}</a>
            <a :data-testid="`user-reward-link-${record.id}`" @click="openReward(record as AdminUserSummary)">{{ $t('views.user.data.reward') }}</a>
            <a class="mac-user__danger" :data-testid="`user-delete-link-${record.id}`" @click="onDeleteOne(record as AdminUserSummary)">{{ $t('views.common.delete') }}</a>
          </a-space>
        </template>
      </template>
    </a-table>

    <a-drawer
      v-model:open="rewardOpen"
      :title="$t('views.user.data.rewardTitle', { name: rewardUser?.name || '' })"
      width="760"
      destroy-on-close
      data-testid="user-reward-drawer"
    >
      <RewardPanel v-if="rewardUser" :key="rewardUser.id" :initial-user-id="rewardUser.id" />
    </a-drawer>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import { useRoute, useRouter } from 'vue-router'
  import { Modal, message } from 'ant-design-vue'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import { fetchAllUserGroups, type UserGroup } from '@/api/group'
  import {
    USER_STATUS_LABEL,
    USER_STATUS_OPTIONS,
    batchDeleteUsers,
    batchUpdateUserStatus,
    fetchUserList,
    generateUserInviteCodes,
    type AdminUserSummary,
  } from '@/api/user'
  import RewardPanel from '@/components/social/RewardPanel.vue'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()
  const route = useRoute()
  const router = useRouter()

  const USER_STATUS_LABEL_KEYS: Record<string, string> = {
    '0': 'views.user.data.kae9d4e',
    '1': 'views.user.data.kfd6e80',
    '2': 'views.user.data.kb08d38',
  }
  const userStatusOptions = computed(() =>
    USER_STATUS_OPTIONS.map((o) => ({ ...o, label: t(USER_STATUS_LABEL_KEYS[String(o.value)] ?? '') || o.label })),
  )

  defineOptions({ name: 'UserDataPage' })

  const pageTitle = computed(() => t('views.user.data.member'))
  const loading = ref(false)
  const rows = ref<AdminUserSummary[]>([])
  const groupList = ref<UserGroup[]>([])

  const rewardOpen = ref(false)
  const rewardUser = ref<AdminUserSummary | null>(null)
  function openReward(record: AdminUserSummary) {
    rewardUser.value = record
    rewardOpen.value = true
  }

  const filters = reactive({
    status: undefined as string | undefined,
    group_id: undefined as number | undefined,
    name: '',
    nick_name: '',
  })

  const pager = reactive({ page: 1, limit: 20, total: 0 })

  const groupNameMap = computed(() => {
    const map = new Map<number, string>()
    for (const g of groupList.value) map.set(g.id, g.name)
    return map
  })

  const groupFilterOptions = computed(() =>
    groupList.value.map((g) => ({ label: g.name, value: g.id })),
  )

  const columns = computed(() => [
    { title: 'ID', dataIndex: 'id', key: 'id', width: 72 },
    { title: t('views.user.data.account'), dataIndex: 'name', key: 'name', width: 120 },
    { title: t('views.user.data.k23eb0e'), dataIndex: 'nick_name', key: 'nick_name', width: 100 },
    { title: t('views.user.data.k8835de'), key: 'groups', width: 140 },
    { title: t('views.common.status'), key: 'status', width: 90 },
    { title: t('views.user.data.points'), dataIndex: 'points', key: 'points', width: 80 },
    { title: t('views.user.data.vipPeriod'), key: 'vip_end_at', width: 160 },
    { title: t('views.user.data.kfee0b6'), key: 'invite_code', width: 100 },
    { title: t('views.user.data.k525f13'), dataIndex: 'invite_count', key: 'invite_count', width: 80 },
    { title: t('views.user.data.k0f06f4'), dataIndex: 'login_count', key: 'login_count', width: 80 },
    { title: t('views.user.data.k19fb21'), key: 'login_at', width: 170 },
    { title: t('views.common.action'), key: 'action', width: 160, fixed: 'right' as const },
  ])

  const pagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.limit,
    total: pager.total,
    showSizeChanger: true,
    showTotal: (n) => t('views.user.data.total', { n }),
  }))

  const selectedKeys = ref<number[]>([])

  const batchStatusOptions = computed(() => [
    { label: t('views.user.data.kae9d4e'), value: '0' },
    { label: t('views.user.data.kfd6e80'), value: '1' },
    { label: t('views.user.data.kb08d38'), value: '2' },
  ])

  const rowSelection = computed(() => ({
    selectedRowKeys: selectedKeys.value,
    onChange: (keys: (string | number)[]) => {
      selectedKeys.value = keys.map((k) => Number(k))
    },
  }))

  function userRouteBase() {
    return `/mac/${String(route.meta?.moduleKey || '6')}`
  }

  function goCreate() {
    router.push(`${userRouteBase()}/user/info`)
  }

  function goEdit(record: AdminUserSummary) {
    router.push({
      path: `${userRouteBase()}/user/info`,
      query: { id: String(record.id) },
    })
  }

  function onBatchStatusMenu(info: { key: string | number }) {
    const status = String(info.key) as '0' | '1' | '2'
    const label = batchStatusOptions.value.find((o) => o.value === status)?.label || status
    const n = selectedKeys.value.length
    if (!n) return
    Modal.confirm({
      title: t('views.user.data.batchStatus'),
      content: t('views.user.data.batchStatusConfirm', { n, label }),
      okType: status === '2' ? 'danger' : 'primary',
      onOk: async () => {
        try {
          const res = await batchUpdateUserStatus(selectedKeys.value, Number(status) as 0 | 1 | 2)
          message.success(t('views.user.data.batchStatusDone', { n: res?.updated ?? 0 }))
          selectedKeys.value = []
          await load()
        } catch (e) {
          message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
        }
      },
    })
  }

  function onGenerateInviteCodes() {
    Modal.confirm({
      title: t('views.user.data.generateInviteCodes'),
      content: t('views.user.data.generateInviteCodesConfirm'),
      onOk: async () => {
        try {
          const res = await generateUserInviteCodes()
          message.success(t('views.user.data.generateInviteCodesDone', { n: res?.generated ?? 0 }))
          await load()
        } catch (e) {
          message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
        }
      },
    })
  }

  function statusColor(status: number) {
    if (Number(status) === 2) return 'red'
    if (Number(status) === 0) return 'orange'
    return 'green'
  }

  function formatGroupNames(ids: number[] | undefined) {
    if (!ids?.length) return '—'
    return ids.map((id) => groupNameMap.value.get(id) || String(id)).join('、')
  }

  function formatIso(raw: string | null | undefined) {
    if (!raw) return '—'
    const d = new Date(raw)
    if (Number.isNaN(d.getTime())) return String(raw)
    const pad = (v: number) => String(v).padStart(2, '0')
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}`
  }

  async function loadGroups() {
    groupList.value = await fetchAllUserGroups()
  }

  async function load() {
    loading.value = true
    try {
      const data = await fetchUserList({
        page: pager.page,
        limit: pager.limit,
        status: filters.status,
        group_id: filters.group_id,
        name: filters.name.trim(),
        nick_name: filters.nick_name.trim(),
      })
      rows.value = data.items || []
      pager.total = data.pagination?.total || 0
      pager.page = data.pagination?.page || pager.page
      pager.limit = data.pagination?.per_page || pager.limit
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

  function onTableChange(pag: TablePaginationConfig) {
    pager.page = pag.current || 1
    pager.limit = pag.pageSize || 20
    load()
  }

  function onBatchDelete() {
    const n = selectedKeys.value.length
    if (!n) return
    Modal.confirm({
      title: t('views.user.data.batchDelete'),
      content: t('views.user.data.batchDeleteConfirm', { n }),
      okType: 'danger',
      onOk: async () => {
        try {
          const res = await batchDeleteUsers(selectedKeys.value)
          message.success(t('views.user.data.batchDeleteDone', { n: res?.deleted ?? 0 }))
          selectedKeys.value = []
          await load()
        } catch (e) {
          message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
        }
      },
    })
  }

  function onDeleteOne(record: { id: number; name: string }) {
    Modal.confirm({
      title: t('views.user.data.batchDelete'),
      content: t('views.user.data.deleteOneConfirm', { name: record.name }),
      okType: 'danger',
      onOk: async () => {
        try {
          const res = await batchDeleteUsers([record.id])
          message.success(t('views.user.data.batchDeleteDone', { n: res?.deleted ?? 0 }))
          await load()
        } catch (e) {
          message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
        }
      },
    })
  }

  onMounted(async () => {
    try {
      await loadGroups()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.user.data.k081c57'))
    }
    await load()
  })
</script>

<style lang="less" scoped>
  .mac-user__picked {
    margin-left: 2px;
    color: rgba(0, 0, 0, 0.45);
  }

  .mac-user__toolbar {
    display: flex;
    flex-wrap: wrap;
    gap: 12px;
    justify-content: space-between;
    margin-bottom: 12px;
  }

  .mac-user__danger {
    color: var(--mac-admin-danger, #d4380d);
  }
</style>
