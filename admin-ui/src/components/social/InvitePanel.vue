<!--
  面板组件：原独立页面收敛而来，由宿主页面的按钮 + 抽屉打开（不再单独占菜单项）。
  邀请统计（`GET /admin/users/invites`，#252，v10 `User::invite`）：只列 invite_count>0 的会员，
  每个邀请人带最多 5 个被邀会员；summary 是全站口径，不受搜索影响。
-->
<template>
  <div class="mac-panel">
    <div class="mac-invite__toolbar">
      <a-input
        v-model:value="wd"
        allow-clear
        :placeholder="$t('components.panels.common.userIdPlaceholder')"
        style="width: 160px"
        data-testid="invite-search-input"
        @press-enter="search"
      />
      <a-button type="primary" data-testid="invite-search-btn" @click="search">
        {{ $t('components.panels.common.search') }}
      </a-button>
      <span v-if="summary" class="mac-invite__summary" data-testid="invite-summary">
        {{ $t('components.panels.invite.summary', { users: summary.total_invite_users, count: summary.total_invite_count }) }}
      </span>
    </div>

    <a-table
      :columns="columns"
      :data-source="rows"
      :pagination="pagination"
      :loading="loading"
      row-key="id"
      size="small"
      data-testid="invite-table"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'status'">
          <a-tag :color="record.status === 1 ? 'green' : 'default'">
            {{ record.status === 1 ? $t('components.panels.common.enabled') : $t('components.panels.common.disabled') }}
          </a-tag>
        </template>
        <template v-else-if="column.key === 'groups'">
          {{ (record.group_names || []).join('、') || '—' }}
        </template>
        <template v-else-if="column.key === 'invited'">
          <span class="mac-invite__invitees">
            {{ (record.invited_users || []).map((u) => u.name).join('、') || '—' }}
          </span>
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
  import { fetchInviteStats, type InviteStatInviter, type InviteStatSummary } from '@/api/userSocial'
  import { useI18n } from '@/hooks/useI18n'

  defineOptions({ name: 'InvitePanel' })

  const { t } = useI18n()

  const loading = ref(false)
  const rows = ref<InviteStatInviter[]>([])
  const summary = ref<InviteStatSummary | null>(null)
  const wd = ref('')
  const pager = ref({ page: 1, limit: 20, total: 0 })

  const columns = computed(() => [
    { title: 'ID', dataIndex: 'id', key: 'id', width: 72 },
    { title: t('components.panels.common.user'), dataIndex: 'name', key: 'name', width: 130 },
    { title: t('components.panels.common.status'), key: 'status', width: 80 },
    { title: t('components.panels.invite.groups'), key: 'groups', width: 140 },
    { title: t('components.panels.invite.inviteCode'), dataIndex: 'invite_code', key: 'invite_code', width: 130 },
    { title: t('components.panels.invite.inviteCount'), dataIndex: 'invite_count', key: 'invite_count', width: 90 },
    { title: t('components.panels.invite.invitedUsers'), key: 'invited', ellipsis: true },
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
    loading.value = true
    try {
      const data = await fetchInviteStats({ page: pager.value.page, limit: pager.value.limit, wd: wd.value.trim() })
      rows.value = data.list
      summary.value = data.summary
      pager.value.total = data.total
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('components.panels.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  function search() {
    pager.value.page = 1
    load()
  }

  function onTableChange(pag: TablePaginationConfig) {
    pager.value.page = pag.current || 1
    pager.value.limit = pag.pageSize || 20
    load()
  }

  onMounted(load)
</script>

<style lang="less" scoped>
  .mac-invite__toolbar {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    align-items: center;
    margin-bottom: 12px;
  }

  .mac-invite__summary {
    color: var(--mac-admin-muted, #64748b);
    font-size: 13px;
  }

  .mac-invite__invitees {
    word-break: break-all;
  }
</style>
