<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <div class="mac-chatroom__toolbar">
      <div class="mac-flex-wrap mac-chatroom__filters">
        <a-select
          v-model:value="filters.status"
          allow-clear
          :placeholder="$t('views.common.status')"
          style="width: 120px"
          :options="statusOptions"
          data-testid="chatroom-filter-status"
        />
        <a-select
          v-model:value="filters.report"
          allow-clear
          :placeholder="$t('views.chatroom.kb832bd')"
          style="width: 120px"
          :options="reportOptions"
          data-testid="chatroom-filter-report"
        />
        <a-input
          v-model:value="filters.vod_id"
          allow-clear
          :placeholder="$t('views.chatroom.ke4510b')"
          style="width: 100px"
          data-testid="chatroom-filter-vod-id"
        />
        <a-input
          v-model:value="filters.uid"
          allow-clear
          :placeholder="$t('views.chatroom.userId')"
          style="width: 100px"
          data-testid="chatroom-filter-uid"
        />
        <a-input
          v-model:value="filters.wd"
          allow-clear
          :placeholder="$t('views.chatroom.kc7870a')"
          style="width: 220px"
          data-testid="chatroom-search-input"
          @press-enter="search"
        />
        <a-button type="primary" data-testid="chatroom-search-btn" @click="search">{{ $t('views.common.search') }}</a-button>
      </div>

      <div class="mac-flex-wrap mac-chatroom__actions">
        <a-button
          danger
          data-testid="chatroom-batch-del-btn"
          :disabled="!selectedKeys.length"
          @click="batchRemove"
        >
          {{ $t('views.chatroom.deleteCheck') }}
        </a-button>
        <a-dropdown :disabled="!selectedKeys.length">
          <a-button data-testid="chatroom-batch-status-btn">{{ $t('views.chatroom.batchStatus') }}</a-button>
          <template #overlay>
            <a-menu @click="onBatchStatusMenu">
              <a-menu-item key="1">{{ $t('views.chatroom.k30e8d1') }}</a-menu-item>
              <a-menu-item key="0">{{ $t('views.chatroom.ka724d9') }}</a-menu-item>
            </a-menu>
          </template>
        </a-dropdown>
        <a-button danger data-testid="chatroom-clear-btn" @click="clearAll">{{ $t('views.chatroom.clearAll') }}</a-button>
        <a-button
          data-testid="chatroom-batch-mute-btn"
          :disabled="!selectedUserIds.length"
          @click="openMute(selectedUserIds)"
        >
          {{ $t('views.chatroom.k6ae4c5') }}
        </a-button>
      </div>
    </div>

    <a-table
      :columns="columns"
      :data-source="rows"
      :pagination="pagination"
      :row-selection="rowSelection"
      row-key="chat_id"
      size="small"
      :scroll="{ x: 960 }"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'chat_status'">
          <a-tag :color="Number(record.chat_status) === 1 ? 'green' : 'default'">
            {{ Number(record.chat_status) === 1 ? $t('views.chatroom.statusNormal') : $t('views.chatroom.statusBanned') }}
          </a-tag>
        </template>
        <template v-else-if="column.key === 'chat_content'">
          <div class="mac-chatroom__meta">
            <span class="mac-chatroom__name">{{ record.user_name }}</span>
            <span class="mac-chatroom__time">{{ $t('views.chatroom.bracketed', { n: formatTime(record.chat_time) }) }}</span>
            <span class="mac-chatroom__meta-item">{{ $t('views.chatroom.ipBracket', { n: formatIp(record.chat_ip) }) }}</span>
            <span class="mac-chatroom__meta-item">{{ $t('views.chatroom.reportBracket', { n: record.chat_report }) }}</span>
          </div>
          <div class="mac-chatroom__text">{{ record.chat_content }}</div>
        </template>
        <template v-else-if="column.key === 'action'">
          <a-space size="small" wrap>
            <a data-testid="chatroom-mute-btn" @click="openMute([Number(record.user_id)])">{{ $t('views.chatroom.k35aefe') }}</a>
            <a data-testid="chatroom-unmute-btn" @click="unmuteOne((record as EditableChatroom))">{{ $t('views.chatroom.k5e6247') }}</a>
            <a class="mac-chatroom__danger" @click="removeOne((record as EditableChatroom))">{{ $t('views.common.delete') }}</a>
          </a-space>
        </template>
      </template>
    </a-table>

    <a-modal
      v-model:open="muteOpen"
      :title="$t('views.chatroom.k983c6b')"
      :ok-text="$t('views.chatroom.kfdf9b8')"
      :cancel-text="$t('views.common.cancel')"
      :confirm-loading="muteSaving"
      @ok="submitMute"
    >
      <a-form layout="vertical" data-testid="chatroom-mute-form">
        <a-form-item :label="$t('views.chatroom.memberId')">
          <a-input :value="muteForm.userIds.join(', ')" disabled />
        </a-form-item>
        <a-form-item :label="$t('views.chatroom.k4b0017')">
          <a-input-number
            v-model:value="muteForm.minutes"
            data-testid="chatroom-mute-minutes"
            :min="1"
            :max="43200"
            style="width: 100%"
            :placeholder="$t('views.chatroom.k6a632f')"
          />
        </a-form-item>
        <a-alert
          type="info"
          show-icon
          :message="$t('views.chatroom.kef84fb')"
        />
      </a-form>
    </a-modal>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import { Modal, message } from 'ant-design-vue'
  import type { MenuInfo } from 'ant-design-vue/es/menu/src/interface'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import { formatLegacyIp } from '@/api/socialCommon'
  import {
    CHATROOM_REPORT_OPTIONS,
    CHATROOM_STATUS_OPTIONS,
    deleteChatrooms,
    fetchChatroomList,
    muteChatroomUser,
    patchChatroomStatus,
    unmuteChatroomUser,
    type ChatroomRow,
  } from '@/api/chatroom'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'ChatroomIndexPage' })

  type EditableChatroom = ChatroomRow & {
    chat_status: number
  }

  const pageTitle = computed(() => t('views.chatroom.chatroomManage'))
  const loading = ref(false)
  const rows = ref<EditableChatroom[]>([])
  const selectedKeys = ref<number[]>([])

  const filters = reactive({
    status: undefined as string | undefined,
    report: undefined as string | undefined,
    vod_id: '',
    uid: '',
    wd: '',
  })

  const pager = reactive({
    page: 1,
    limit: 20,
    total: 0,
  })

  const muteOpen = ref(false)
  const muteSaving = ref(false)
  const muteForm = reactive({
    userIds: [] as number[],
    minutes: undefined as number | undefined,
  })

  const statusOptions = CHATROOM_STATUS_OPTIONS.map((o) => ({ label: o.label, value: o.value }))
  const reportOptions = CHATROOM_REPORT_OPTIONS.map((o) => ({ label: o.label, value: o.value }))

  const columns = computed(() => [
    { title: 'ID', dataIndex: 'chat_id', key: 'chat_id', width: 72 },
    { title: t('views.chatroom.ke4510b'), dataIndex: 'vod_id', key: 'vod_id', width: 88 },
    { title: t('views.common.status'), key: 'chat_status', width: 96 },
    { title: t('views.chatroom.k204d38'), key: 'chat_content' },
    { title: t('views.common.action'), key: 'action', width: 170, fixed: 'right' as const },
  ])

  const pagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.limit,
    total: pager.total,
    showSizeChanger: true,
    showTotal: (n) => t('views.chatroom.total', { n }),
  }))

  const rowSelection = computed(() => ({
    selectedRowKeys: selectedKeys.value,
    onChange: (keys: (string | number)[]) => {
      selectedKeys.value = keys.map((k) => Number(k))
    },
  }))

  function normalizeRow(row: ChatroomRow): EditableChatroom {
    return {
      ...row,
      chat_id: Number(row.chat_id),
      vod_id: Number(row.vod_id || 0),
      user_name: String(row.user_name || ''),
      chat_content: String(row.chat_content || ''),
      chat_time: Number(row.chat_time || 0),
      chat_ip: Number(row.chat_ip || 0),
      chat_report: Number(row.chat_report || 0),
      chat_status: Number(row.chat_status ?? 0),
    }
  }

  function formatTime(ts: number | string) {
    const n = Number(ts)
    if (!n) return '—'
    const d = new Date(n * 1000)
    const pad = (v: number) => String(v).padStart(2, '0')
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}:${pad(d.getSeconds())}`
  }

  function formatIp(raw: number | string) {
    return formatLegacyIp(raw)
  }

  async function load() {
    loading.value = true
    try {
      const data = await fetchChatroomList({
        page: pager.page,
        limit: pager.limit,
        status: filters.status,
        report: filters.report,
        vod_id: filters.vod_id.trim(),
        uid: filters.uid.trim(),
        wd: filters.wd.trim(),
      })
      rows.value = (data.list || []).map(normalizeRow)
      pager.total = data.total || 0
      pager.page = data.page || pager.page
      pager.limit = data.limit || pager.limit
      selectedKeys.value = []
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

  function batchRemove() {
    const ids = [...selectedKeys.value]
    if (!ids.length) return
    Modal.confirm({
      title: t('views.chatroom.k120979'),
      okType: 'danger',
      onOk: async () => {
        await deleteChatrooms(ids)
        message.success(t('views.common.deleteSuccess'))
        await load()
      },
    })
  }

  function removeOne(record: EditableChatroom) {
    Modal.confirm({
      title: t('views.chatroom.ke261a7'),
      okType: 'danger',
      onOk: async () => {
        await deleteChatrooms([record.chat_id])
        message.success(t('views.common.deleteSuccess'))
        await load()
      },
    })
  }

  async function onBatchStatusMenu(info: MenuInfo) {
    const status = String(info.key) as '0' | '1'
    const ids = [...selectedKeys.value]
    if (!ids.length) return
    try {
      await patchChatroomStatus(ids, status)
      message.success(t('views.common.operateSuccess'))
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
    }
  }

  function clearAll() {
    Modal.confirm({
      title: t('views.chatroom.kc609e4'),
      okType: 'danger',
      onOk: async () => {
        await deleteChatrooms([], true)
        message.success(t('views.common.deleteSuccess'))
        await load()
      },
    })
  }

  /** 勾选行里去重后的会员 id —— 禁言按会员生效，同一会员多条消息只禁一次。 */
  const selectedUserIds = computed(() => {
    const ids = new Set<number>()
    for (const key of selectedKeys.value) {
      const row = rows.value.find((r) => r.chat_id === key)
      const uid = Number(row?.user_id || 0)
      if (uid > 0) ids.add(uid)
    }
    return [...ids]
  })

  function openMute(userIds: number[]) {
    const valid = userIds.filter((id) => id > 0)
    if (!valid.length) {
      message.warning(t('views.chatroom.k410d4e'))
      return
    }
    muteForm.userIds = valid
    muteForm.minutes = undefined
    muteOpen.value = true
  }

  async function submitMute() {
    if (!muteForm.userIds.length) return
    muteSaving.value = true
    try {
      for (const uid of muteForm.userIds) {
        await muteChatroomUser(uid, muteForm.minutes ?? undefined)
      }
      message.success(t('views.chatroom.mutedCount', { n: muteForm.userIds.length }))
      muteOpen.value = false
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.chatroom.k0c8905'))
    } finally {
      muteSaving.value = false
    }
  }

  function unmuteOne(record: EditableChatroom) {
    const uid = Number(record.user_id || 0)
    if (uid <= 0) {
      message.warning(t('views.chatroom.k01a78f'))
      return
    }
    Modal.confirm({
      title: t('views.chatroom.confirmUnmute', { id: uid }),
      onOk: async () => {
        try {
          await unmuteChatroomUser(uid)
          message.success(t('views.chatroom.kf1db8b'))
        } catch (e) {
          message.error(e instanceof Error ? e.message : t('views.chatroom.k112765'))
        }
      },
    })
  }

  onMounted(load)
</script>

<style lang="less" scoped>
  .mac-chatroom__toolbar {
    display: flex;
    flex-wrap: wrap;
    gap: 12px;
    justify-content: space-between;
    margin-bottom: 12px;
  }

  .mac-chatroom__meta {
    margin-bottom: 4px;
    color: rgb(0 0 0 / 45%);
    font-size: 12px;
    line-height: 1.6;
  }

  .mac-chatroom__name {
    color: #1677ff;
  }

  .mac-chatroom__meta-item {
    margin-left: 12px;
  }

  .mac-chatroom__text {
    color: rgb(0 0 0 / 65%);
    font-size: 12px;
    line-height: 1.6;
  }

  .mac-chatroom__danger {
    color: #ff4d4f;
  }
</style>
