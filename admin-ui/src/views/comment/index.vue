<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <div class="mac-comment__toolbar">
      <div class="mac-flex-wrap mac-comment__filters">
        <a-select
          v-model:value="filters.status"
          allow-clear
          :placeholder="$t('views.comment.auditStatus')"
          style="width: 120px"
          :options="statusOptions"
          data-testid="comment-filter-status"
        />
        <a-select
          v-model:value="filters.mid"
          allow-clear
          :placeholder="$t('views.comment.k51ab2a')"
          style="width: 120px"
          :options="midOptions"
          data-testid="comment-filter-mid"
        />
        <a-select
          v-model:value="filters.report"
          allow-clear
          :placeholder="$t('views.comment.kb832bd')"
          style="width: 120px"
          :options="reportOptions"
          data-testid="comment-filter-report"
        />
        <a-input
          v-model:value="filters.uid"
          allow-clear
          :placeholder="$t('views.comment.memberId')"
          style="width: 100px"
          data-testid="comment-filter-uid"
          @press-enter="search"
        />
        <a-input
          v-model:value="filters.wd"
          allow-clear
          :placeholder="$t('views.comment.kf53590')"
          style="width: 220px"
          data-testid="comment-search-input"
          @press-enter="search"
        />
        <a-button type="primary" data-testid="comment-search-btn" @click="search">{{ $t('views.common.search') }}</a-button>
      </div>

      <div class="mac-flex-wrap mac-comment__actions">
        <a-button
          danger
          data-testid="comment-batch-del-btn"
          :disabled="!selectedKeys.length"
          @click="batchRemove"
        >
          {{ $t('views.comment.deleteCheck') }}
        </a-button>
        <a-dropdown :disabled="!selectedKeys.length">
          <a-button data-testid="comment-batch-status-btn">{{ $t('views.comment.batchAudit') }}</a-button>
          <template #overlay>
            <a-menu @click="onBatchStatusMenu">
              <a-menu-item key="1">{{ $t('views.comment.kede66d') }}</a-menu-item>
              <a-menu-item key="0">{{ $t('views.comment.k719166') }}</a-menu-item>
            </a-menu>
          </template>
        </a-dropdown>
        <a-button danger data-testid="comment-clear-btn" @click="clearAll">{{ $t('views.comment.clearAll') }}</a-button>
        <a-button data-testid="comment-blacklist-btn" @click="openBlacklist">{{ $t('views.comment.blacklistKeywords') }}</a-button>
      </div>
    </div>

    <a-table
      :columns="columns"
      :data-source="rows"
      :pagination="pagination"
      :row-selection="rowSelection"
      row-key="comment_id"
      size="small"
      :scroll="{ x: 980 }"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'comment_mid'">
          <a-tag>{{ midLabel(record.comment_mid) }}</a-tag>
        </template>
        <template v-else-if="column.key === 'comment_status'">
          <a-tag :color="Number(record.comment_status) === 1 ? 'green' : 'default'">
            {{ Number(record.comment_status) === 1 ? $t('views.comment.audited') : $t('views.comment.unaudited') }}
          </a-tag>
        </template>
        <template v-else-if="column.key === 'comment_content'">
          <div class="mac-comment__meta">
            <span class="mac-comment__name">{{ record.comment_name }}：</span>
            <template v-if="Number(record.user_id) > 0">
              <span class="mac-comment__meta-item" data-testid="comment-member-id">{{ $t('views.comment.memberIdBracket', { n: record.user_id }) }}</span>
              <span class="mac-comment__meta-item" data-testid="comment-member-account">{{ $t('views.comment.accountBracket', { n: record.user_name || '—' }) }}</span>
            </template>
            <span v-else class="mac-comment__meta-item" data-testid="comment-member-guest">{{ $t('views.comment.guest') }}</span>
            <span class="mac-comment__time">{{ $t('views.comment.bracketed', { n: formatTime(record.comment_time) }) }}</span>
            <span class="mac-comment__meta-item">{{ $t('views.comment.ipBracket', { n: formatIp(record.comment_ip) }) }}</span>
            <span class="mac-comment__meta-item">{{ $t('views.comment.upBracket', { n: record.comment_up }) }}</span>
            <span class="mac-comment__meta-item">{{ $t('views.comment.downBracket', { n: record.comment_down }) }}</span>
            <span class="mac-comment__meta-item">{{ $t('views.comment.reportBracket', { n: record.comment_report }) }}</span>
            <i18n-t class="mac-comment__meta-item" tag="span" keypath="views.comment.relatedBracket" scope="global">
              <template #n>
                <a v-if="record.target && record.target.url" :href="record.target.url" target="_blank" rel="noopener" data-testid="comment-target-link">{{ record.target.name }}</a>
                <template v-else-if="record.target">{{ record.target.name }}</template>
                <template v-else>{{ $t('views.comment.relatedDeleted') }}</template>
              </template>
            </i18n-t>
          </div>
          <div class="mac-comment__text">{{ $t('views.comment.comment') }}{{ record.comment_content }}</div>
        </template>
        <template v-else-if="column.key === 'action'">
          <a-space size="small">
            <a data-testid="comment-edit-link" @click="openEdit((record as EditableComment))">{{ $t('views.common.edit') }}</a>
            <a class="mac-comment__danger" @click="removeOne((record as EditableComment))">{{ $t('views.common.delete') }}</a>
          </a-space>
        </template>
      </template>
    </a-table>

    <a-drawer
      v-model:open="drawerOpen"
      :title="$t('views.comment.editComment')"
      width="560"
      destroy-on-close
      @close="resetDrawer"
    >
      <a-form layout="vertical" :model="editModel" data-testid="comment-edit-form">
        <a-row :gutter="12">
          <a-col :span="8">
            <a-form-item :label="$t('views.comment.kfac54c')">
              <a-input :value="midLabel(editModel.comment_mid)" readonly />
            </a-form-item>
          </a-col>
          <a-col :span="8">
            <a-form-item :label="$t('views.comment.k23eb0e')">
              <a-input v-model:value="editModel.comment_name" readonly />
            </a-form-item>
          </a-col>
          <a-col :span="8">
            <a-form-item :label="$t('views.comment.time')">
              <a-input :value="formatTime(editModel.comment_time)" readonly />
            </a-form-item>
          </a-col>
        </a-row>
        <a-row :gutter="12">
          <a-col :span="12">
            <a-form-item :label="$t('views.comment.memberId')">
              <a-input :value="editModel.user_id > 0 ? String(editModel.user_id) : $t('views.comment.guest')" readonly data-testid="comment-edit-member-id" />
            </a-form-item>
          </a-col>
          <a-col :span="12">
            <a-form-item :label="$t('views.comment.loginAccount')">
              <a-input :value="editModel.user_id > 0 ? editModel.user_name || '—' : '—'" readonly data-testid="comment-edit-member-account" />
            </a-form-item>
          </a-col>
        </a-row>
        <a-row :gutter="12">
          <a-col :span="12">
            <a-form-item :label="$t('views.comment.kb797f4')">
              <a-input-number
                v-model:value="editModel.comment_up"
                :min="0"
                style="width: 100%"
                data-testid="comment-up"
              />
            </a-form-item>
          </a-col>
          <a-col :span="12">
            <a-form-item :label="$t('views.comment.kb40c9c')">
              <a-input-number
                v-model:value="editModel.comment_down"
                :min="0"
                style="width: 100%"
                data-testid="comment-down"
              />
            </a-form-item>
          </a-col>
        </a-row>
        <a-form-item :label="$t('views.comment.content')" required>
          <a-textarea
            v-model:value="editModel.comment_content"
            :rows="6"
            data-testid="comment-content"
          />
        </a-form-item>
      </a-form>
      <template #footer>
        <a-space>
          <a-button @click="drawerOpen = false">{{ $t('views.common.cancel') }}</a-button>
          <a-button type="primary" data-testid="comment-save-btn" :loading="saving" @click="submitDrawer">
            {{ $t('views.common.save') }}
          </a-button>
        </a-space>
      </template>
    </a-drawer>

    <a-drawer
      v-model:open="blacklistOpen"
      :title="$t('views.comment.blacklistKeywords')"
      width="560"
      destroy-on-close
    >
      <a-spin :spinning="blacklistLoading">
        <a-alert type="info" show-icon :message="$t('views.comment.blacklistHint')" style="margin-bottom: 12px" />
        <a-textarea
          v-model:value="blacklistText"
          :rows="18"
          :placeholder="$t('views.comment.blacklistPlaceholder')"
          data-testid="comment-blacklist-textarea"
        />
      </a-spin>
      <template #footer>
        <a-space>
          <a-button @click="blacklistOpen = false">{{ $t('views.common.cancel') }}</a-button>
          <a-button type="primary" data-testid="comment-blacklist-save" :loading="blacklistSaving" @click="saveBlacklist">
            {{ $t('views.common.save') }}
          </a-button>
        </a-space>
      </template>
    </a-drawer>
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
    COMMENT_MID_OPTIONS,
    COMMENT_REPORT_OPTIONS,
    COMMENT_STATUS_OPTIONS,
    deleteComments,
    fetchCommentInfo,
    fetchCommentList,
    midLabel,
    patchCommentStatus,
    saveComment,
    type CommentRow,
  } from '@/api/comment'
  import { fetchAdminConfigScope, linesToList, listToLines, saveAdminConfigScope } from '@/api/adminScopedConfig'
  import { useI18n } from '@/hooks/useI18n'
  import { useUnreadStore } from '@/store/modules/unread'

  const { t } = useI18n()

  defineOptions({ name: 'CommentIndexPage' })

  type EditableComment = CommentRow & {
    comment_up: number
    comment_down: number
    comment_status: number
    comment_mid: number
  }

  const pageTitle = computed(() => t('views.comment.commentManage'))
  const loading = ref(false)
  const unreadStore = useUnreadStore()
  const saving = ref(false)
  const rows = ref<EditableComment[]>([])
  const selectedKeys = ref<number[]>([])
  const drawerOpen = ref(false)

  const filters = reactive({
    uid: '',
    status: undefined as string | undefined,
    mid: undefined as string | undefined,
    report: undefined as string | undefined,
    wd: '',
  })

  const editModel = reactive({
    comment_id: 0,
    comment_mid: 1,
    comment_rid: 0,
    comment_name: '',
    comment_content: '',
    comment_time: 0,
    comment_up: 0,
    comment_down: 0,
    user_id: 0,
    user_name: '',
  })

  const pager = reactive({
    page: 1,
    limit: 20,
    total: 0,
  })

  const statusOptions = COMMENT_STATUS_OPTIONS.map((o) => ({ label: o.label, value: o.value }))
  const midOptions = COMMENT_MID_OPTIONS.map((o) => ({ label: o.label, value: String(o.value) }))
  const reportOptions = COMMENT_REPORT_OPTIONS.map((o) => ({ label: o.label, value: o.value }))

  const columns = computed(() => [
    { title: 'ID', dataIndex: 'comment_id', key: 'comment_id', width: 72 },
    { title: t('views.comment.kfac54c'), key: 'comment_mid', width: 88 },
    { title: t('views.common.status'), key: 'comment_status', width: 96 },
    { title: t('views.comment.content'), key: 'comment_content' },
    { title: t('views.common.action'), key: 'action', width: 120, fixed: 'right' as const },
  ])

  const pagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.limit,
    total: pager.total,
    showSizeChanger: true,
    showTotal: (n) => t('views.comment.total', { n }),
  }))

  const rowSelection = computed(() => ({
    selectedRowKeys: selectedKeys.value,
    onChange: (keys: (string | number)[]) => {
      selectedKeys.value = keys.map((k) => Number(k))
    },
  }))

  function normalizeRow(row: CommentRow): EditableComment {
    return {
      ...row,
      comment_id: Number(row.comment_id),
      comment_mid: Number(row.comment_mid || 1),
      comment_rid: Number(row.comment_rid || 0),
      comment_name: String(row.comment_name || ''),
      comment_content: String(row.comment_content || ''),
      comment_time: Number(row.comment_time || 0),
      comment_up: Number(row.comment_up || 0),
      comment_down: Number(row.comment_down || 0),
      comment_report: Number(row.comment_report || 0),
      comment_status: Number(row.comment_status ?? 0),
      user_id: Number(row.user_id || 0),
      user_name: String(row.user_name || ''),
      target: row.target ? { ...row.target } : null,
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
      const data = await fetchCommentList({
        page: pager.page,
        limit: pager.limit,
        status: filters.status,
        mid: filters.mid,
        report: filters.report,
        uid: filters.uid.trim(),
        wd: filters.wd.trim(),
      })
      rows.value = (data.list || []).map(normalizeRow)
      pager.total = data.total || 0
      pager.page = data.page || pager.page
      pager.limit = data.limit || pager.limit
      selectedKeys.value = []
      // ：打开评论列表即视为已读（v10 `Comment::index()` AdminUnread::markRead）
      void unreadStore.markRead('comment')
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
      title: t('views.comment.confirmDeleteSelectedComment'),
      okType: 'danger',
      onOk: async () => {
        await deleteComments(ids)
        message.success(t('views.common.deleteSuccess'))
        await load()
      },
    })
  }

  function removeOne(record: EditableComment) {
    Modal.confirm({
      title: t('views.comment.kbf1477'),
      okType: 'danger',
      onOk: async () => {
        await deleteComments([record.comment_id])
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
      await patchCommentStatus(ids, status)
      message.success(t('views.common.operateSuccess'))
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
    }
  }

  function clearAll() {
    Modal.confirm({
      title: t('views.comment.kd8c400'),
      okType: 'danger',
      onOk: async () => {
        await deleteComments([], true)
        message.success(t('views.common.deleteSuccess'))
        await load()
      },
    })
  }

  function resetDrawer() {
    editModel.comment_id = 0
    editModel.comment_mid = 1
    editModel.comment_rid = 0
    editModel.comment_name = ''
    editModel.comment_content = ''
    editModel.comment_time = 0
    editModel.comment_up = 0
    editModel.comment_down = 0
    editModel.user_id = 0
    editModel.user_name = ''
  }

  async function openEdit(record: EditableComment) {
    resetDrawer()
    try {
      const data = await fetchCommentInfo(record.comment_id)
      const info = normalizeRow(data.info as CommentRow)
      Object.assign(editModel, {
        comment_id: info.comment_id,
        comment_mid: info.comment_mid,
        comment_rid: info.comment_rid,
        comment_name: info.comment_name,
        comment_content: info.comment_content,
        comment_time: info.comment_time,
        comment_up: info.comment_up,
        comment_down: info.comment_down,
        user_id: info.user_id,
        user_name: info.user_name,
      })
    } catch {
      Object.assign(editModel, {
        comment_id: record.comment_id,
        comment_mid: record.comment_mid,
        comment_rid: record.comment_rid,
        comment_name: record.comment_name,
        comment_content: record.comment_content,
        comment_time: record.comment_time,
        comment_up: record.comment_up,
        comment_down: record.comment_down,
        user_id: Number(record.user_id || 0),
        user_name: String(record.user_name || ''),
      })
    }
    drawerOpen.value = true
  }

  async function submitDrawer() {
    if (!String(editModel.comment_content || '').trim()) {
      message.warning(t('views.comment.pleaseFillContent'))
      return
    }
    saving.value = true
    try {
      await saveComment({
        comment_id: editModel.comment_id,
        comment_mid: editModel.comment_mid,
        comment_rid: editModel.comment_rid,
        comment_name: editModel.comment_name,
        comment_content: editModel.comment_content,
        comment_up: editModel.comment_up,
        comment_down: editModel.comment_down,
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

  /* 黑名单关键字 */
  type SocialBlacklist = { black_keywords?: string[] }
  const blacklistOpen = ref(false)
  const blacklistLoading = ref(false)
  const blacklistSaving = ref(false)
  const blacklistText = ref('')

  async function openBlacklist() {
    blacklistOpen.value = true
    blacklistLoading.value = true
    try {
      const cfg = await fetchAdminConfigScope<SocialBlacklist>('social')
      blacklistText.value = listToLines(cfg.black_keywords)
    } finally {
      blacklistLoading.value = false
    }
  }

  async function saveBlacklist() {
    blacklistSaving.value = true
    try {
      await saveAdminConfigScope<SocialBlacklist>('social', { black_keywords: linesToList(blacklistText.value) })
      message.success(t('views.common.saveSuccess'))
      blacklistOpen.value = false
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
    } finally {
      blacklistSaving.value = false
    }
  }

  onMounted(load)
</script>

<style lang="less" scoped>
  .mac-comment__toolbar {
    display: flex;
    flex-wrap: wrap;
    gap: 12px;
    justify-content: space-between;
    margin-bottom: 12px;
  }

  .mac-comment__meta {
    margin-bottom: 4px;
    color: rgb(0 0 0 / 45%);
    font-size: 12px;
    line-height: 1.6;
  }

  .mac-comment__name {
    color: #1677ff;
  }

  .mac-comment__meta-item {
    margin-left: 12px;
  }

  .mac-comment__text {
    color: rgb(0 0 0 / 65%);
    font-size: 12px;
    line-height: 1.6;
  }

  .mac-comment__danger {
    color: #ff4d4f;
  }
</style>
