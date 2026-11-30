<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <div class="mac-gbook__toolbar">
      <div class="mac-flex-wrap mac-gbook__filters">
        <a-select
          v-model:value="filters.status"
          allow-clear
          :placeholder="$t('views.gbook.auditStatus')"
          style="width: 120px"
          :options="statusOptions"
          data-testid="gbook-filter-status"
        />
        <a-select
          v-model:value="filters.reply"
          allow-clear
          :placeholder="$t('views.gbook.k362b3b')"
          style="width: 120px"
          :options="replyOptions"
          data-testid="gbook-filter-reply"
        />
        <a-select
          v-model:value="filters.type"
          allow-clear
          :placeholder="$t('views.gbook.type')"
          style="width: 120px"
          :options="typeOptions"
          data-testid="gbook-filter-type"
        />
        <a-input
          v-model:value="filters.uid"
          allow-clear
          :placeholder="$t('views.gbook.memberId')"
          style="width: 100px"
          data-testid="gbook-filter-uid"
          @press-enter="search"
        />
        <a-input
          v-model:value="filters.wd"
          allow-clear
          :placeholder="$t('views.gbook.kf53590')"
          style="width: 220px"
          data-testid="gbook-search-input"
          @press-enter="search"
        />
        <a-button type="primary" data-testid="gbook-search-btn" @click="search">{{ $t('views.common.search') }}</a-button>
      </div>

      <div class="mac-flex-wrap mac-gbook__actions">
        <a-button
          danger
          data-testid="gbook-batch-del-btn"
          :disabled="!selectedKeys.length"
          @click="batchRemove"
        >
          {{ $t('views.gbook.deleteCheck') }}
        </a-button>
        <a-dropdown :disabled="!selectedKeys.length">
          <a-button data-testid="gbook-batch-status-btn">{{ $t('views.gbook.batchAudit') }}</a-button>
          <template #overlay>
            <a-menu @click="onBatchStatusMenu">
              <a-menu-item key="1">{{ $t('views.gbook.kede66d') }}</a-menu-item>
              <a-menu-item key="0">{{ $t('views.gbook.k719166') }}</a-menu-item>
            </a-menu>
          </template>
        </a-dropdown>
        <a-button danger data-testid="gbook-clear-btn" @click="clearAll">{{ $t('views.gbook.clearAll') }}</a-button>
      </div>
    </div>

    <a-table
      :columns="columns"
      :data-source="rows"
      :pagination="pagination"
      :row-selection="rowSelection"
      row-key="gbook_id"
      size="small"
      :scroll="{ x: 960 }"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'gbook_status'">
          <a-tag :color="Number(record.gbook_status) === 1 ? 'green' : 'default'">
            {{ Number(record.gbook_status) === 1 ? $t('views.gbook.audited') : $t('views.gbook.unaudited') }}
          </a-tag>
        </template>
        <template v-else-if="column.key === 'gbook_genre'">
          <a-tag :color="Number(record.gbook_rid) > 0 ? 'orange' : 'blue'">
            {{ genreLabel(record.gbook_rid) }}
          </a-tag>
        </template>
        <template v-else-if="column.key === 'gbook_content'">
          <div class="mac-gbook__meta">
            <span class="mac-gbook__name">{{ record.gbook_name }}：</span>
            <template v-if="Number(record.user_id) > 0">
              <span class="mac-gbook__meta-item" data-testid="gbook-member-id">{{ $t('views.gbook.memberIdBracket', { n: record.user_id }) }}</span>
              <span class="mac-gbook__meta-item" data-testid="gbook-member-account">{{ $t('views.gbook.accountBracket', { n: record.user_name || '—' }) }}</span>
            </template>
            <span v-else class="mac-gbook__meta-item" data-testid="gbook-member-guest">{{ $t('views.gbook.guest') }}</span>
            <span class="mac-gbook__time">{{ $t('views.gbook.bracketed', { n: formatTime(record.gbook_time) }) }}</span>
            <span class="mac-gbook__meta-item">{{ $t('views.gbook.ipBracket', { n: formatIp(record.gbook_ip) }) }}</span>
          </div>
          <div class="mac-gbook__text">{{ $t('views.gbook.gbook') }}{{ record.gbook_content }}</div>
        </template>
        <template v-else-if="column.key === 'gbook_reply_col'">
          <div class="mac-gbook__meta">
            {{ $t('views.gbook.kafdc52') }}{{ formatTime(record.gbook_reply_time) }}
          </div>
          <div class="mac-gbook__text">{{ $t('views.gbook.kbf00bb') }}{{ record.gbook_reply || '—' }}</div>
        </template>
        <template v-else-if="column.key === 'action'">
          <a-space size="small">
            <a data-testid="gbook-reply-link" @click="openReply((record as EditableGbook))">{{ $t('views.gbook.k1edff0') }}</a>
            <a class="mac-gbook__danger" @click="removeOne((record as EditableGbook))">{{ $t('views.common.delete') }}</a>
          </a-space>
        </template>
      </template>
    </a-table>

    <a-drawer
      v-model:open="drawerOpen"
      :title="$t('views.gbook.kc72244')"
      width="560"
      destroy-on-close
      @close="resetDrawer"
    >
      <a-form layout="vertical" :model="editModel" data-testid="gbook-edit-form">
        <a-row :gutter="12">
          <a-col :span="8">
            <a-form-item :label="$t('views.gbook.k23eb0e')">
              <a-input v-model:value="editModel.gbook_name" readonly />
            </a-form-item>
          </a-col>
          <a-col :span="8">
            <a-form-item :label="$t('views.gbook.gbookTime')">
              <a-input :value="formatTime(editModel.gbook_time)" readonly />
            </a-form-item>
          </a-col>
          <a-col :span="8">
            <a-form-item :label="$t('views.gbook.kba74d1')">
              <a-input :value="formatTime(editModel.gbook_reply_time)" readonly />
            </a-form-item>
          </a-col>
        </a-row>
        <a-row :gutter="12">
          <a-col :span="12">
            <a-form-item :label="$t('views.gbook.memberId')">
              <a-input :value="editModel.user_id > 0 ? String(editModel.user_id) : $t('views.gbook.guest')" readonly data-testid="gbook-edit-member-id" />
            </a-form-item>
          </a-col>
          <a-col :span="12">
            <a-form-item :label="$t('views.gbook.loginAccount')">
              <a-input :value="editModel.user_id > 0 ? editModel.user_name || '—' : '—'" readonly data-testid="gbook-edit-member-account" />
            </a-form-item>
          </a-col>
        </a-row>
        <a-form-item :label="$t('views.gbook.gbookContent')" required>
          <a-textarea
            v-model:value="editModel.gbook_content"
            :rows="4"
            data-testid="gbook-content"
          />
        </a-form-item>
        <a-form-item :label="$t('views.gbook.kfab08d')">
          <a-textarea
            v-model:value="editModel.gbook_reply"
            :rows="4"
            :placeholder="$t('views.gbook.kf9d980')"
            data-testid="gbook-reply"
          />
        </a-form-item>
      </a-form>
      <template #footer>
        <a-space>
          <a-button @click="drawerOpen = false">{{ $t('views.common.cancel') }}</a-button>
          <a-button type="primary" data-testid="gbook-save-btn" :loading="saving" @click="submitDrawer">
            {{ $t('views.common.save') }}
          </a-button>
        </a-space>
      </template>
    </a-drawer>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref, watch } from 'vue'
  import { useRoute } from 'vue-router'
  import { Modal, message } from 'ant-design-vue'
  import type { MenuInfo } from 'ant-design-vue/es/menu/src/interface'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import { formatLegacyIp } from '@/api/socialCommon'
  import {
    GBOOK_REPLY_OPTIONS,
    GBOOK_STATUS_OPTIONS,
    GBOOK_TYPE_OPTIONS,
    deleteGbooks,
    fetchGbookInfo,
    fetchGbookList,
    genreLabel,
    patchGbookStatus,
    saveGbook,
    type GbookRow,
  } from '@/api/gbook'
  import { useI18n } from '@/hooks/useI18n'
  import { useUnreadStore } from '@/store/modules/unread'

  const { t } = useI18n()

  defineOptions({ name: 'GbookIndexPage' })

  type EditableGbook = GbookRow & {
    gbook_status: number
    gbook_rid: number
  }

  const pageTitle = computed(() => t('views.gbook.gbookManage'))
  const loading = ref(false)
  const unreadStore = useUnreadStore()
  const route = useRoute()
  const ownPath = route.path
  const saving = ref(false)
  const rows = ref<EditableGbook[]>([])
  const selectedKeys = ref<number[]>([])
  const drawerOpen = ref(false)

  const filters = reactive({
    status: undefined as string | undefined,
    reply: undefined as string | undefined,
    type: queryType(route.query.type),
    uid: '',
    wd: '',
  })

  const editModel = reactive({
    gbook_id: 0,
    gbook_rid: 0,
    gbook_name: '',
    gbook_content: '',
    gbook_reply: '',
    gbook_time: 0,
    gbook_reply_time: 0,
    user_id: 0,
    user_name: '',
  })

  const pager = reactive({
    page: 1,
    limit: 20,
    total: 0,
  })

  const statusOptions = GBOOK_STATUS_OPTIONS.map((o) => ({ label: o.label, value: o.value }))
  const replyOptions = GBOOK_REPLY_OPTIONS.map((o) => ({ label: o.label, value: o.value }))
  const typeOptions = GBOOK_TYPE_OPTIONS.map((o) => ({ label: o.label, value: o.value }))

  const columns = computed(() => [
    { title: 'ID', dataIndex: 'gbook_id', key: 'gbook_id', width: 72 },
    { title: t('views.common.status'), key: 'gbook_status', width: 96 },
    { title: t('views.gbook.type'), key: 'gbook_genre', width: 88 },
    { title: t('views.gbook.gbook2'), key: 'gbook_content' },
    { title: t('views.gbook.k1edff0'), key: 'gbook_reply_col', width: 220 },
    { title: t('views.common.action'), key: 'action', width: 120, fixed: 'right' as const },
  ])

  const pagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.limit,
    total: pager.total,
    showSizeChanger: true,
    showTotal: (n) => t('views.gbook.total', { n }),
  }))

  const rowSelection = computed(() => ({
    selectedRowKeys: selectedKeys.value,
    onChange: (keys: (string | number)[]) => {
      selectedKeys.value = keys.map((k) => Number(k))
    },
  }))

  function normalizeRow(row: GbookRow): EditableGbook {
    return {
      ...row,
      gbook_id: Number(row.gbook_id),
      gbook_rid: Number(row.gbook_rid || 0),
      gbook_status: Number(row.gbook_status ?? 0),
      gbook_name: String(row.gbook_name || ''),
      gbook_content: String(row.gbook_content || ''),
      gbook_reply: String(row.gbook_reply || ''),
      gbook_time: Number(row.gbook_time || 0),
      gbook_reply_time: Number(row.gbook_reply_time || 0),
      gbook_ip: row.gbook_ip ?? '',
      user_id: Number(row.user_id || 0),
      user_name: String(row.user_name || ''),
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
      const data = await fetchGbookList({
        page: pager.page,
        limit: pager.limit,
        status: filters.status,
        reply: filters.reply,
        type: filters.type,
        uid: filters.uid.trim(),
        wd: filters.wd.trim(),
      })
      rows.value = (data.list || []).map(normalizeRow)
      pager.total = data.total || 0
      pager.page = data.page || pager.page
      pager.limit = data.limit || pager.limit
      selectedKeys.value = []
      // ：打开留言列表即视为已读，按类型筛选只清对应一类（v10 `Gbook::index()`：type=1 留言、2 报错、不筛两类都清）。
      // 两类先后发：并发时后返回的响应可能是另一类已读之前算的计数，铃铛会显示旧数直到下次轮询。
      const type = filters.type
      void (async () => {
        if (type !== '2') await unreadStore.markRead('gbook')
        if (type !== '1') await unreadStore.markRead('report')
      })()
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
      title: t('views.gbook.confirmDeleteSelectedGbook'),
      okType: 'danger',
      onOk: async () => {
        await deleteGbooks(ids)
        message.success(t('views.common.deleteSuccess'))
        await load()
      },
    })
  }

  function removeOne(record: EditableGbook) {
    Modal.confirm({
      title: t('views.gbook.k6f68ed'),
      okType: 'danger',
      onOk: async () => {
        await deleteGbooks([record.gbook_id])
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
      await patchGbookStatus(ids, status)
      message.success(t('views.common.operateSuccess'))
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
    }
  }

  function clearAll() {
    Modal.confirm({
      title: t('views.gbook.kcbf190'),
      okType: 'danger',
      onOk: async () => {
        await deleteGbooks([], true)
        message.success(t('views.common.deleteSuccess'))
        await load()
      },
    })
  }

  function resetDrawer() {
    editModel.gbook_id = 0
    editModel.gbook_rid = 0
    editModel.gbook_name = ''
    editModel.gbook_content = ''
    editModel.gbook_reply = ''
    editModel.gbook_time = 0
    editModel.gbook_reply_time = 0
    editModel.user_id = 0
    editModel.user_name = ''
  }

  async function openReply(record: EditableGbook) {
    resetDrawer()
    try {
      const data = await fetchGbookInfo(record.gbook_id)
      const info = normalizeRow(data.info as GbookRow)
      Object.assign(editModel, {
        gbook_id: info.gbook_id,
        gbook_rid: info.gbook_rid,
        gbook_name: info.gbook_name,
        gbook_content: info.gbook_content,
        gbook_reply: info.gbook_reply,
        gbook_time: info.gbook_time,
        gbook_reply_time: info.gbook_reply_time,
        user_id: info.user_id,
        user_name: info.user_name,
      })
    } catch {
      Object.assign(editModel, {
        gbook_id: record.gbook_id,
        gbook_rid: record.gbook_rid,
        gbook_name: record.gbook_name,
        gbook_content: record.gbook_content,
        gbook_reply: record.gbook_reply,
        gbook_time: record.gbook_time,
        gbook_reply_time: record.gbook_reply_time,
        user_id: Number(record.user_id || 0),
        user_name: String(record.user_name || ''),
      })
    }
    drawerOpen.value = true
  }

  async function submitDrawer() {
    if (!String(editModel.gbook_content || '').trim()) {
      message.warning(t('views.gbook.contentRequired'))
      return
    }
    saving.value = true
    try {
      await saveGbook({
        gbook_id: Number(editModel.gbook_id),
        gbook_content: String(editModel.gbook_content || ''),
        gbook_reply: String(editModel.gbook_reply || ''),
      })
      message.success(t('views.common.saveSuccess'))
      drawerOpen.value = false
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
    } finally {
      saving.value = false
    }
  }

  onMounted(load)

  /* ：铃铛「留言 / 视频报错」带 ?type=1|2 跳来；页面被 keep-alive 时只认本页路由上的显式 type */
  function queryType(raw: unknown): string | undefined {
    return raw === '1' || raw === '2' ? raw : undefined
  }
  watch(
    () => [route.path, route.query.type] as const,
    ([path, raw]) => {
      const next = queryType(raw)
      if (path !== ownPath || next === undefined || next === filters.type) return
      filters.type = next
      search()
    },
  )
</script>

<style lang="less" scoped>
  .mac-gbook__toolbar {
    display: flex;
    flex-wrap: wrap;
    gap: 12px;
    justify-content: space-between;
    margin-bottom: 12px;
  }

  .mac-gbook__meta {
    margin-bottom: 4px;
    color: rgb(0 0 0 / 45%);
    font-size: 12px;
    line-height: 1.6;
  }

  .mac-gbook__name {
    color: #1677ff;
  }

  .mac-gbook__meta-item {
    margin-left: 12px;
  }

  .mac-gbook__text {
    color: rgb(0 0 0 / 65%);
    font-size: 12px;
    line-height: 1.6;
  }

  .mac-gbook__danger {
    color: #ff4d4f;
  }
</style>
