<template>
  <div>
    <div class="mac-risk__toolbar mac-flex-wrap">
      <a-input-number
        :value="nullableValue(filters.userId)"
        @update:value="(v) => (filters.userId = toNumberOrNull(v))"
        :min="0"
        :placeholder="$t('views.user_access_log.risk.userId')"
        style="width: 120px"
        data-testid="risk-user-id"
      />
      <a-select
        v-model:value="filters.action"
        allow-clear
        :placeholder="$t('views.user_access_log.risk.action')"
        style="width: 150px"
        :options="actionOptions"
        data-testid="risk-action"
      />
      <a-input
        v-model:value="filters.ip"
        allow-clear
        :placeholder="$t('views.user_access_log.risk.ip')"
        style="width: 160px"
        data-testid="risk-ip"
        @press-enter="search"
      />
      <a-input
        v-model:value="filters.userName"
        allow-clear
        :placeholder="$t('views.user_access_log.risk.userName')"
        style="width: 160px"
        data-testid="risk-user-name"
        @press-enter="search"
      />
      <a-select
        v-model:value="filters.anonymized"
        style="width: 140px"
        :options="anonymizedOptions"
        data-testid="risk-anonymized"
      />
      <a-button type="primary" data-testid="risk-search" @click="search">{{ $t('views.common.search') }}</a-button>
      <a-button data-testid="risk-reset" @click="reset">{{ $t('views.common.reset') }}</a-button>
      <a-button danger :disabled="!selectedIds.length" data-testid="risk-delete" @click="confirmDelete(selectedIds)">
        {{ $t('views.user_access_log.risk.deleteSelected') }}
      </a-button>
      <a-button danger data-testid="risk-clear" @click="confirmDelete('all')">{{ $t('views.user_access_log.risk.clearAll') }}</a-button>
    </div>

    <a-table
      data-testid="risk-table"
      :columns="columns"
      :data-source="rows"
      :loading="loading"
      :pagination="pagination"
      :row-selection="{ selectedRowKeys: selectedIds, onChange: onSelect }"
      row-key="id"
      size="small"
      :scroll="{ x: 1100 }"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'user'">
          <a v-if="record.user_id > 0" data-testid="risk-open-relation" @click="openRelation(record.user_id)">
            {{ record.user_name || '—' }} (#{{ record.user_id }})
          </a>
          <span v-else>{{ $t('views.user_access_log.risk.guest') }}</span>
        </template>
        <template v-else-if="column.key === 'action'">
          <a-tag>{{ actionLabel(record.action) }}</a-tag>
        </template>
        <template v-else-if="column.key === 'ip'">
          <code>{{ record.ip }}</code>
          <a-tag v-if="record.is_banned" color="red" class="mac-risk__tag">{{ $t('views.user_access_log.risk.banned') }}</a-tag>
        </template>
        <template v-else-if="column.key === 'anonymized'">
          {{ record.anonymized ? $t('views.user_access_log.risk.anonymizedYes') : $t('views.user_access_log.risk.anonymizedNo') }}
        </template>
      </template>
    </a-table>

    <a-drawer
      :open="relationOpen"
      :title="relationTitle"
      width="640"
      data-testid="risk-relation"
      @close="relationOpen = false"
    >
      <a-spin :spinning="relationLoading">
        <template v-if="relation">
          <h4>{{ $t('views.user_access_log.risk.relatedAccounts') }}</h4>
          <div v-if="relation.related_accounts.length" class="mac-risk__accounts">
            <a-tag
              v-for="acc in relation.related_accounts"
              :key="acc.user_id"
              :color="acc.via === 'both' ? 'red' : acc.via === 'ip' ? 'orange' : 'blue'"
            >
              {{ acc.name }} (#{{ acc.user_id }}) · {{ $t(`views.user_access_log.risk.via_${ acc.via}`) }}
            </a-tag>
          </div>
          <p v-else class="mac-risk__muted">{{ $t('views.user_access_log.risk.none') }}</p>

          <h4>{{ $t('views.user_access_log.risk.relatedIps') }}</h4>
          <a-table
            :columns="ipColumns"
            :data-source="relation.related_ips"
            :pagination="false"
            row-key="ip"
            size="small"
            data-testid="risk-ip-table"
          >
            <template #bodyCell="{ column, record }">
              <template v-if="column.key === 'ip'"><code>{{ record.ip }}</code></template>
              <template v-else-if="column.key === 'status'">
                <a-tag :color="record.is_blocked ? 'red' : 'green'" data-testid="risk-ip-status">
                  {{ record.is_blocked ? $t('views.user_access_log.risk.banned') : $t('views.user_access_log.risk.normal') }}
                </a-tag>
              </template>
              <template v-else-if="column.key === 'op'">
                <a-button
                  v-if="record.is_blocked"
                  size="small"
                  :loading="busyIp === record.ip"
                  data-testid="risk-ip-unban"
                  @click="unban(record.ip)"
                >
                  {{ $t('views.user_access_log.risk.unban') }}
                </a-button>
                <a-button
                  v-else
                  size="small"
                  danger
                  :loading="busyIp === record.ip"
                  data-testid="risk-ip-ban"
                  @click="ban(record.ip)"
                >
                  {{ $t('views.user_access_log.risk.ban') }}
                </a-button>
              </template>
            </template>
          </a-table>
        </template>
      </a-spin>
    </a-drawer>
  </div>
</template>

<script lang="ts" setup>
  import { nullableValue, toNumberOrNull } from '@/utils/antdValue'
  // 会员风控日志。
  import { computed, onMounted, reactive, ref } from 'vue'
  import { Modal, message } from 'ant-design-vue'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import { ApiError } from '@/adapters/http'
  import { useI18n } from '@/hooks/useI18n'
  import {
    USER_ACCESS_ACTIONS,
    USER_ACCESS_LOG_MAX_PER_PAGE,
    createIpBlock,
    deleteUserAccessLogs,
    fetchUserAccessLogList,
    unbanIp,
    type UserAccessAction,
    type UserAccessLogRow,
  } from '@/api/security'
  import { fetchUserAccessRelations, type AccessRelation } from '@/api/user'

  const { t } = useI18n()

  const loading = ref(false)
  const rows = ref<UserAccessLogRow[]>([])
  const total = ref(0)
  const page = ref(1)
  const limit = ref(20)
  const selectedIds = ref<number[]>([])
  const filters = reactive<{ userId: number | null; action: UserAccessAction | undefined; ip: string; userName: string; anonymized: 0 | 1 | '' }>({
    userId: null,
    action: undefined,
    ip: '',
    userName: '',
    anonymized: '',
  })

  const actionOptions = computed(() => USER_ACCESS_ACTIONS.map((a) => ({ value: a, label: actionLabel(a) })))
  const anonymizedOptions = computed(() => [
    { value: '', label: t('views.user_access_log.risk.anonymizedAll') },
    { value: 0, label: t('views.user_access_log.risk.anonymizedNo') },
    { value: 1, label: t('views.user_access_log.risk.anonymizedYes') },
  ])

  const columns = computed(() => [
    { title: t('views.user_access_log.risk.time'), dataIndex: 'created_at', key: 'created_at', width: 170 },
    { title: t('views.user_access_log.risk.user'), key: 'user', width: 180 },
    { title: t('views.user_access_log.risk.action'), key: 'action', width: 110 },
    { title: 'IP', key: 'ip', width: 220 },
    { title: 'UA', dataIndex: 'ua', key: 'ua', ellipsis: true },
    { title: t('views.user_access_log.risk.anonymized'), key: 'anonymized', width: 90 },
  ])
  const ipColumns = computed(() => [
    { title: 'IP', key: 'ip' },
    { title: t('views.user_access_log.risk.count'), dataIndex: 'count', key: 'count', width: 70 },
    { title: t('views.user_access_log.risk.lastSeen'), dataIndex: 'last_seen_at', key: 'last_seen_at', width: 170 },
    { title: t('views.user_access_log.risk.status'), key: 'status', width: 90 },
    { title: '', key: 'op', width: 90 },
  ])

  const pagination = computed<TablePaginationConfig>(() => ({
    current: page.value,
    pageSize: limit.value,
    total: total.value,
    showSizeChanger: true,
    pageSizeOptions: ['20', '50', '100', String(USER_ACCESS_LOG_MAX_PER_PAGE)],
  }))

  function actionLabel(action: string) {
    return t(`views.user_access_log.risk.action_${  action}`)
  }

  async function load() {
    loading.value = true
    try {
      const res = await fetchUserAccessLogList({
        page: page.value,
        limit: limit.value,
        userId: filters.userId,
        action: filters.action ?? '',
        ip: filters.ip,
        userName: filters.userName,
        anonymized: filters.anonymized,
      })
      rows.value = res.list
      total.value = res.total
      selectedIds.value = []
    } catch (e) {
      message.error(e instanceof ApiError ? e.message : t('views.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  function search() {
    page.value = 1
    load()
  }

  function reset() {
    Object.assign(filters, { userId: null, action: undefined, ip: '', userName: '', anonymized: '' })
    search()
  }

  function onTableChange(p: TablePaginationConfig) {
    page.value = p.current ?? 1
    limit.value = p.pageSize ?? limit.value
    load()
  }

  function onSelect(keys: (string | number)[]) {
    selectedIds.value = keys.map(Number)
  }

  function confirmDelete(target: number[] | 'all') {
    Modal.confirm({
      title: target === 'all' ? t('views.user_access_log.risk.clearAll') : t('views.user_access_log.risk.deleteSelected'),
      content: target === 'all' ? t('views.user_access_log.risk.clearConfirm') : t('views.user_access_log.risk.deleteConfirm', { n: target.length }),
      okType: 'danger',
      onOk: async () => {
        try {
          const n = await deleteUserAccessLogs(target)
          message.success(t('views.user_access_log.risk.deleted', { n }))
          await load()
        } catch (e) {
          message.error(e instanceof ApiError ? e.message : t('views.user_access_log.risk.failed'))
        }
      },
    })
  }

  const relationOpen = ref(false)
  const relationLoading = ref(false)
  const relation = ref<AccessRelation | null>(null)
  const relationUserId = ref(0)
  const busyIp = ref('')
  const relationTitle = computed(() =>
    relation.value
      ? t('views.user_access_log.risk.relationTitle', { name: relation.value.name, id: relation.value.user_id })
      : t('views.user_access_log.risk.relation'),
  )

  async function loadRelation() {
    relationLoading.value = true
    try {
      relation.value = await fetchUserAccessRelations(relationUserId.value)
    } catch (e) {
      relation.value = null
      message.error(e instanceof ApiError ? e.message : t('views.common.loadFailed'))
    } finally {
      relationLoading.value = false
    }
  }

  function openRelation(userId: number) {
    relationUserId.value = userId
    relation.value = null
    relationOpen.value = true
    loadRelation()
  }

  async function ban(ip: string) {
    busyIp.value = ip
    try {
      await createIpBlock({ ipOrCidr: ip })
      message.success(t('views.user_access_log.risk.banned'))
      await Promise.all([loadRelation(), load()])
    } catch (e) {
      message.error(e instanceof ApiError ? e.message : t('views.user_access_log.risk.failed'))
    } finally {
      busyIp.value = ''
    }
  }

  async function unban(ip: string) {
    busyIp.value = ip
    try {
      await unbanIp(ip)
      message.success(t('views.user_access_log.risk.unbanned'))
      await Promise.all([loadRelation(), load()])
    } catch (e) {
      message.error(e instanceof ApiError ? e.message : t('views.user_access_log.risk.failed'))
    } finally {
      busyIp.value = ''
    }
  }

  onMounted(load)
</script>

<style lang="less" scoped>
  .mac-risk__toolbar {
    margin-bottom: 12px;
  }

  .mac-risk__tag {
    margin-left: 6px;
  }

  .mac-risk__accounts {
    margin-bottom: 16px;
  }

  .mac-risk__muted {
    color: var(--ant-color-text-tertiary, #999);
  }
</style>
