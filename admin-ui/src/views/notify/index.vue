<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <a-alert class="mac-notify__tip" type="info" show-icon :message="$t('views.notify.tipBroadcast')" />

    <div class="mac-notify__toolbar">
      <div class="mac-flex-wrap">
        <a-select v-model:value="filters.type" allow-clear :placeholder="$t('views.notify.messageType')" style="width: 130px" :options="typeOptions" data-testid="notify-filter-type" />
        <a-input v-model:value="filters.wd" allow-clear :placeholder="$t('views.notify.searchTitle')" style="width: 200px" data-testid="notify-search-input" @press-enter="search" />
        <a-button type="primary" data-testid="notify-search-btn" @click="search">{{ $t('views.common.search') }}</a-button>
        <a-button type="primary" data-testid="notify-add-btn" @click="openBroadcast"><template #icon><PlusOutlined /></template>{{ $t('views.notify.k072ade') }}</a-button>
        <a-button danger data-testid="notify-batch-del-btn" :disabled="!selectedKeys.length" @click="batchRemove">{{ $t('views.notify.deleteCheck') }}</a-button>
        <a-button danger data-testid="notify-clear-btn" @click="clearAll">{{ $t('views.notify.clearAll') }}</a-button>
      </div>
    </div>

    <a-table :columns="columns" :data-source="rows" :pagination="pagination" :row-selection="rowSelection" row-key="notify_id" size="small" :scroll="{ x: 1100 }" @change="onTableChange">
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'notify_type'"><a-tag>{{ typeLabel(record.notify_type) }}</a-tag></template>
        <template v-else-if="column.key === 'notify_title'">
          <a-tooltip v-if="record.notify_title" :title="record.notify_title">
            <span class="mac-notify__ellipsis">{{ record.notify_title }}</span>
          </a-tooltip>
          <span v-else>—</span>
        </template>
        <template v-else-if="column.key === 'notify_content'">
          <a-tooltip v-if="record.notify_content" :title="record.notify_content" placement="topLeft" :overlay-style="{ maxWidth: '480px' }">
            <span class="mac-notify__content">{{ record.notify_content }}</span>
          </a-tooltip>
          <span v-else>—</span>
        </template>
        <template v-else-if="column.key === 'notify_link'">
          <a v-if="record.notify_link" :href="record.notify_link" target="_blank" rel="noopener">{{ $t('views.notify.link') }}</a>
          <span v-else>—</span>
        </template>
        <template v-else-if="column.key === 'is_read'">
          <a-switch :checked="record.is_read" size="small" :loading="readSaving === record.notify_id" data-testid="notify-read-switch" @change="(v: unknown) => toggleRead(record as never, Boolean(v))" />
        </template>
        <template v-else-if="column.key === 'notify_time'">{{ formatNotifyTime(record.notify_time) }}</template>
        <template v-else-if="column.key === 'action'"><a class="mac-notify__danger" @click="removeOne(record as never)">{{ $t('views.common.delete') }}</a></template>
      </template>
    </a-table>

    <a-drawer v-model:open="drawerOpen" :title="$t('views.notify.k072ade')" width="520" destroy-on-close @close="resetDrawer">
      <a-form layout="vertical" :model="editModel" data-testid="notify-edit-form">
        <a-form-item :label="$t('views.notify.type')" required>
          <div data-testid="notify-type" :data-option-labels="broadcastTypeOptions.map((o) => o.label).join('|')">
            <a-select
              v-model:value="editModel.notify_type"
              :options="broadcastTypeOptions"
              style="width: 100%"
            />
          </div>
        </a-form-item>
        <a-form-item :label="$t('views.notify.title')" required>
          <a-input v-model:value="editModel.notify_title" data-testid="notify-title" />
        </a-form-item>
        <a-form-item :label="$t('views.notify.content')" required>
          <a-textarea v-model:value="editModel.notify_content" :rows="4" data-testid="notify-content" />
        </a-form-item>
        <a-form-item :label="$t('views.notify.kdec2eb')">
          <a-input v-model:value="editModel.notify_link" :placeholder="$t('views.notify.linkPlaceholder')" data-testid="notify-link" />
        </a-form-item>
        <a-form-item :label="$t('views.notify.alsoPush')" :extra="$t('views.notify.alsoPushTip')">
          <a-switch v-model:checked="editModel.also_push" data-testid="notify-also-push" />
        </a-form-item>
      </a-form>
      <template #footer>
        <a-space>
          <a-button @click="drawerOpen = false">{{ $t('views.common.cancel') }}</a-button>
          <a-button type="primary" data-testid="notify-save-btn" :loading="saving" @click="submitDrawer">{{ $t('views.notify.k1535fc') }}</a-button>
        </a-space>
      </template>
    </a-drawer>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import { Modal, message } from 'ant-design-vue'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import { PlusOutlined } from '@ant-design/icons-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import {
    BROADCAST_TYPES,
    NOTIFY_FILTER_TYPES,
    NOTIFY_TYPE_LABEL_KEYS,
    broadcastNotify,
    clearAllNotifies,
    deleteNotifies,
    fetchNotifyList,
    formatNotifyTime,
    setNotifyRead,
    type NotifyRow,
  } from '@/api/notify'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'NotifyIndexPage' })

  const pageTitle = computed(() => t('views.notify.messageHub'))
  const loading = ref(false)
  const saving = ref(false)
  const rows = ref<NotifyRow[]>([])
  const selectedKeys = ref<number[]>([])
  const drawerOpen = ref(false)
  const readSaving = ref<number | null>(null)
  const filters = reactive({ type: undefined as string | undefined, wd: '' })
  const pager = reactive({ page: 1, limit: 20, total: 0 })
  const editModel = reactive({ notify_type: 'announce', notify_title: '', notify_content: '', notify_link: '', also_push: false })
  // 广播类型照 v10 只有公告 / 活动；列表筛选用 v10 短名（后端按别名表解析）。
  const typeOptions = computed(() => NOTIFY_FILTER_TYPES.map((o) => ({ value: o.value, label: t(`views.notify.${o.labelKey}`) })))
  const broadcastTypeOptions = computed(() => BROADCAST_TYPES.map((o) => ({ value: o.value, label: t(`views.notify.${o.labelKey}`) })))

  const columns = computed(() => [
    { title: 'ID', dataIndex: 'notify_id', key: 'notify_id', width: 72 },
    { title: t('views.notify.type'), key: 'notify_type', width: 100 },
    { title: t('views.notify.title'), key: 'notify_title', width: 160, ellipsis: true },
    { title: t('views.notify.content'), key: 'notify_content', ellipsis: true },
    { title: t('views.notify.link'), key: 'notify_link', width: 80 },
    { title: t('views.notify.readAll'), key: 'is_read', width: 100 },
    { title: t('views.notify.time'), key: 'notify_time', width: 160 },
    { title: t('views.common.action'), key: 'action', width: 80, fixed: 'right' as const },
  ])
  const pagination = computed<TablePaginationConfig>(() => ({ current: pager.page, pageSize: pager.limit, total: pager.total, showSizeChanger: true, showTotal: (n) => t('views.notify.total', { n }) }))
  const rowSelection = computed(() => ({ selectedRowKeys: selectedKeys.value, onChange: (keys: (string | number)[]) => { selectedKeys.value = keys.map(Number) } }))

  const typeLabel = (v: string) => (NOTIFY_TYPE_LABEL_KEYS[v] ? t(`views.notify.${NOTIFY_TYPE_LABEL_KEYS[v]}`) : v || '—')
  function resetDrawer() { Object.assign(editModel, { notify_type: 'announce', notify_title: '', notify_content: '', notify_link: '', also_push: false }) }
  function openBroadcast() { resetDrawer(); drawerOpen.value = true }

  async function load() {
    loading.value = true
    try {
      const data = await fetchNotifyList({ page: pager.page, limit: pager.limit, ...filters })
      rows.value = data.list || []
      pager.total = data.total || 0
      selectedKeys.value = []
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  function search() { pager.page = 1; load() }
  function onTableChange(p: TablePaginationConfig) { pager.page = p.current || 1; pager.limit = p.pageSize || 20; load() }

  async function submitDrawer() {
    if (!editModel.notify_title.trim() || !editModel.notify_content.trim()) { message.warning(t('views.notify.pleaseFillTitleContent')); return }
    saving.value = true
    try {
      await broadcastNotify({
        type: editModel.notify_type,
        title: editModel.notify_title,
        content: editModel.notify_content,
        link: editModel.notify_link,
        alsoPush: editModel.also_push,
      })
      message.success(t('views.notify.k9db9a7'))
      drawerOpen.value = false
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.notify.k9ca6a3'))
    } finally {
      saving.value = false
    }
  }

  function batchRemove() {
    Modal.confirm({ title: t('views.notify.confirmDeleteSelectMessage'), okType: 'danger', onOk: async () => { await deleteNotifies(selectedKeys.value); message.success(t('views.common.deleteSuccess')); await load() } })
  }
  function removeOne(record: NotifyRow) {
    Modal.confirm({ title: t('views.notify.kdc8200'), okType: 'danger', onOk: async () => { await deleteNotifies([record.notify_id]); message.success(t('views.common.deleteSuccess')); await load() } })
  }
  async function toggleRead(record: NotifyRow, read: boolean) {
    readSaving.value = record.notify_id
    try {
      await setNotifyRead(record.notify_id, read)
      record.is_read = read
      message.success(t('views.notify.readUpdated'))
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      readSaving.value = null
    }
  }
  function clearAll() {
    Modal.confirm({ title: t('views.notify.k149144'), okType: 'danger', onOk: async () => { await clearAllNotifies(); message.success(t('views.notify.alreadyClear')); await load() } })
  }

  onMounted(load)
</script>

<style lang="less" scoped>
  .mac-notify__tip { margin-bottom: 12px; }
  .mac-notify__toolbar { margin-bottom: 12px; }
  .mac-notify__danger { color: #ff4d4f; }
  .mac-notify__ellipsis {
    display: inline-block;
    max-width: 100%;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    vertical-align: bottom;
  }
  .mac-notify__content {
    display: -webkit-box;
    max-width: 100%;
    overflow: hidden;
    -webkit-box-orient: vertical;
    -webkit-line-clamp: 2;
    line-height: 1.45;
    word-break: break-word;
    white-space: normal;
    color: rgba(0, 0, 0, 0.65);
  }
</style>
