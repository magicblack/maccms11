<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <div class="mac-link__toolbar">
      <div class="mac-flex-wrap">
        <a-select
          v-model:value="statusFilter"
          allow-clear
          :placeholder="$t('views.common.status')"
          style="width: 120px"
          :options="statusFilterOptions"
          data-testid="link-filter-status"
        />
        <a-input
          v-model:value="keyword"
          allow-clear
          :placeholder="$t('views.link.searchName')"
          style="width: 220px"
          data-testid="link-search-input"
          @press-enter="search"
        />
        <a-button type="primary" data-testid="link-search-btn" @click="search">{{ $t('views.common.search') }}</a-button>
        <a-button data-testid="link-reset-btn" @click="reset">{{ $t('views.common.reset') }}</a-button>
      </div>
      <div class="mac-flex-wrap">
        <a-button type="primary" data-testid="link-add-btn" @click="openCreate">
          <template #icon><PlusOutlined /></template>
          {{ $t('views.common.add') }}
        </a-button>
        <a-button data-testid="link-backcheck-btn" @click="openBackCheck">{{ $t('views.link.backCheckTitle') }}</a-button>
        <a-button
          data-testid="link-batch-save-btn"
          :disabled="!selectedKeys.length"
          :loading="batchSaving"
          @click="batchSave"
        >
          {{ $t('views.link.saveCheck') }}
        </a-button>
        <a-button
          danger
          data-testid="link-batch-delete"
          :loading="batchDeleting"
          @click="batchRemove"
        >
          {{ $t('views.link.deleteCheck') }}
        </a-button>
      </div>
    </div>

    <a-table
      :columns="columns"
      :data-source="rows"
      :pagination="pagination"
      :row-selection="rowSelection"
      row-key="link_id"
      size="small"
      :scroll="{ x: 1240 }"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'link_sort'">
          <a-input v-model:value="record.link_sort" size="small" style="width: 88px" />
        </template>
        <template v-else-if="column.key === 'link_type'">
          <a-select
            v-model:value="record.link_type"
            size="small"
            style="width: 96px"
            :options="LINK_TYPE_OPTIONS"
          />
        </template>
        <template v-else-if="column.key === 'link_status'">
          <a-select
            v-model:value="record.link_status"
            size="small"
            style="width: 96px"
            :options="LINK_STATUS_OPTIONS"
          />
        </template>
        <template v-else-if="column.key === 'link_name'">
          <a-input v-model:value="record.link_name" size="small" />
        </template>
        <template v-else-if="column.key === 'link_url'">
          <a-input v-model:value="record.link_url" size="small" />
        </template>
        <template v-else-if="column.key === 'link_logo'">
          <a-input v-model:value="record.link_logo" size="small" :placeholder="$t('views.link.imageAddress')" />
        </template>
        <template v-else-if="column.key === 'action'">
          <a-space size="small">
            <a @click="openEdit(asRow(record))">{{ $t('views.common.edit') }}</a>
            <a class="mac-link__danger" @click="removeOne(asRow(record))">{{ $t('views.common.delete') }}</a>
          </a-space>
        </template>
      </template>
    </a-table>

    <a-drawer
      v-model:open="drawerOpen"
      :title="editModel.link_id ? $t('views.link.editFriendLink') : $t('views.link.addFriendLink')"
      width="560"
      destroy-on-close
      @close="resetDrawer"
    >
      <a-tabs v-model:active-key="drawerTab">
      <a-tab-pane key="base" :tab="$t('views.link.editFriendLink')">
      <a-form layout="vertical" :model="editModel" data-testid="link-edit-form">
        <a-form-item :label="$t('views.link.link')" required>
          <a-input v-model:value="editModel.link_url" placeholder="https://" data-testid="link-url" />
        </a-form-item>
        <a-form-item :label="$t('views.common.name')" required>
          <a-input v-model:value="editModel.link_name" data-testid="link-name" />
        </a-form-item>
        <a-form-item label="Logo">
          <a-input v-model:value="editModel.link_logo" :placeholder="$t('views.link.imageUrl')" data-testid="link-logo" />
        </a-form-item>
        <a-form-item :label="$t('views.common.sort')" :extra="$t('views.link.sortRangeHint', { range: LINK_SORT_RANGE })">
          <a-input v-model:value="editModel.link_sort" style="width: 140px" data-testid="link-sort" />
        </a-form-item>
        <a-form-item
          :label="$t('views.link.type')"
          :extra="editModel.link_type === 1 && !String(editModel.link_logo || '').trim() ? $t('views.link.imageNeedsLogo') : undefined"
        >
          <div data-testid="link-type" :data-option-labels="LINK_TYPE_OPTIONS.map((o) => o.label).join('|')">
            <a-select
              v-model:value="editModel.link_type"
              :options="LINK_TYPE_OPTIONS"
              style="width: 160px"
            />
          </div>
        </a-form-item>
        <a-form-item :label="$t('views.common.status')">
          <a-radio-group v-model:value="editModel.link_status" data-testid="link-status">
            <a-radio v-for="opt in LINK_STATUS_OPTIONS" :key="opt.value" :value="opt.value">
              {{ opt.label }}
            </a-radio>
          </a-radio-group>
        </a-form-item>
      </a-form>
      </a-tab-pane>
      <a-tab-pane key="i18n" :tab="$t('components.contentI18n.tabTitle')">
        <ContentI18nPane v-model="i18nModel" type="link" :source="{ name: editModel.link_name }" test-id-prefix="link" />
      </a-tab-pane>
      </a-tabs>
      <template #footer>
        <a-space>
          <a-button @click="drawerOpen = false">{{ $t('views.common.cancel') }}</a-button>
          <a-button type="primary" data-testid="link-save-btn" :loading="saving" @click="submitDrawer">
            {{ $t('views.common.save') }}
          </a-button>
        </a-space>
      </template>
    </a-drawer>

    <a-modal
      v-model:open="backCheckOpen"
      :title="$t('views.link.backCheckTitle')"
      :confirm-loading="backChecking"
      :ok-text="$t('views.link.backCheckRun')"
      @ok="doBackCheck"
    >
      <div data-testid="link-backcheck-modal">
        <a-form layout="vertical">
          <a-form-item :label="$t('views.link.backCheckUrlLabel')">
            <a-input v-model:value="backCheckUrl" :placeholder="$t('views.link.backCheckUrlPlaceholder')" data-testid="link-backcheck-url" />
          </a-form-item>
        </a-form>
        <a-alert
          v-if="backCheckResult"
          :type="backCheckResult.normal ? 'success' : 'warning'"
          show-icon
          :message="backCheckResultText"
          :data-testid="`link-backcheck-result-${backCheckResult.normal ? 'ok' : 'bad'}`"
        />
      </div>
    </a-modal>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import { Modal, message } from 'ant-design-vue'
  import { ApiError } from '@/adapters/http'
  import { adminLinkCheckBackLink } from '@/api/generated/endpoints/admin-link'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import { PlusOutlined } from '@ant-design/icons-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import {
    LINK_TYPE_OPTIONS,
    LINK_SORT_RANGE,
    LINK_STATUS_OPTIONS,
    batchUpdateLinks,
    createLink,
    fetchLinkI18n,
    fetchLinkList,
    removeLink,
    removeLinks,
    updateLink,
    type LinkRow,
  } from '@/api/link'
  import { useI18n } from '@/hooks/useI18n'
  import ContentI18nPane from '@/components/mac/ContentI18nPane.vue'
  import { changedI18n, cloneI18n, normalizeI18n, type ContentI18nMap } from '@/api/contentI18n'

  const { t } = useI18n()

  defineOptions({ name: 'LinkIndexPage' })

  const pageTitle = computed(() => t('views.link.friendLinkManage'))
  const loading = ref(false)
  const saving = ref(false)
  const batchSaving = ref(false)
  const batchDeleting = ref(false)
  const keyword = ref('')
  /** 列表筛选的状态（'0'/'1'，与契约 AdminLinkListStatus 对应） */
  const statusFilter = ref<string | undefined>(undefined)
  const rows = ref<LinkRow[]>([])
  const selectedKeys = ref<number[]>([])
  const drawerOpen = ref(false)
  const editModel = reactive<LinkRow>({
    link_id: 0,
    link_name: '',
    link_url: '',
    link_logo: '',
    link_type: 0,
    link_sort: 0,
    link_status: 1,
  })

  // ：抽屉的多语言页签；保存只提交与加载时不同的语言
  const drawerTab = ref('base')
  const i18nModel = ref<ContentI18nMap>({})
  let i18nOriginal: ContentI18nMap = {}

  const pager = reactive({
    page: 1,
    limit: 20,
    total: 0,
  })

  const columns = computed(() => [
    { title: 'ID', dataIndex: 'link_id', key: 'link_id', width: 72 },
    { title: t('views.common.sort'), key: 'link_sort', width: 110 },
    { title: t('views.link.type'), key: 'link_type', width: 110 },
    { title: t('views.common.status'), key: 'link_status', width: 110 },
    { title: t('views.common.name'), key: 'link_name', width: 180 },
    { title: t('views.link.link'), key: 'link_url', width: 240 },
    { title: 'Logo', key: 'link_logo', width: 180 },
    { title: t('views.common.action'), key: 'action', width: 160, fixed: 'right' as const },
  ])

  /** 筛选下拉（值用字符串，空值不下发；契约 status 为 0/1） */
  const statusFilterOptions = computed(() => [
    { label: t('views.common.enable'), value: '1' },
    { label: t('views.common.disable'), value: '0' },
  ])

  const pagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.limit,
    total: pager.total,
    showSizeChanger: true,
    showTotal: (n) => t('views.link.total', { n }),
  }))

  const rowSelection = computed(() => ({
    selectedRowKeys: selectedKeys.value,
    onChange: (keys: (string | number)[]) => {
      selectedKeys.value = keys.map((k) => Number(k))
    },
  }))

  /** 表格插槽给出的 record 是宽松类型，这里收敛成行类型 */
  const asRow = (record: unknown) => record as LinkRow

  function normalizeRow(row: LinkRow): LinkRow {

    return {
      link_id: Number(row.link_id || 0),
      link_name: String(row.link_name || ''),
      link_url: String(row.link_url || ''),
      link_logo: String(row.link_logo || ''),
      link_type: Number(row.link_type ?? 0),
      link_sort: Number(row.link_sort ?? 0),
      link_status: Number(row.link_status ?? 1),
    }
  }

  async function load() {
    loading.value = true
    try {
      const data = await fetchLinkList({
        page: pager.page,
        per_page: pager.limit,
        status: statusFilter.value,
        wd: keyword.value,
      })
      rows.value = data.items.map(normalizeRow)
      pager.total = data.total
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

  /** 清空筛选控件（清空后 `search()` 会以空参数重新拉列表） */
  function reset() {
    keyword.value = ''
    statusFilter.value = undefined
    search()
  }

  function onTableChange(pag: TablePaginationConfig) {
    pager.page = pag.current || 1
    pager.limit = pag.pageSize || 20
    load()
  }

  function selectedRows() {
    const set = new Set(selectedKeys.value)
    return rows.value.filter((row) => set.has(row.link_id))
  }

  /** 批量保存：`PUT /admin/links/batch` 单次提交 */
  async function batchSave() {
    const list = selectedRows()
    if (!list.length) return
    batchSaving.value = true
    try {
      await batchUpdateLinks(list)
      message.success(t('views.common.saveSuccess'))
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
    } finally {
      batchSaving.value = false
    }
  }

  /** 批量删除：走 `DELETE /admin/links`（请求体 `{ids}`）；未勾选时只提示，不发空请求 */
  function batchRemove() {
    const ids = [...selectedKeys.value]
    if (!ids.length) {
      message.warning(t('views.link.selectFirst'))
      return
    }
    Modal.confirm({
      title: t('views.link.confirmDeleteSelectedFriendLink'),
      okType: 'danger',
      onOk: async () => {
        batchDeleting.value = true
        try {
          await removeLinks(ids)
          message.success(t('views.common.deleteSuccess'))
          await load()
        } catch (e) {
          message.error(e instanceof Error ? e.message : t('views.common.deleteFailed'))
        } finally {
          batchDeleting.value = false
        }
      },
    })
  }

  function removeOne(record: LinkRow) {
    Modal.confirm({
      title: t('views.link.confirmDeleteFriendLink', { name: record.link_name }),
      okType: 'danger',
      onOk: async () => {
        await removeLink(record.link_id)
        message.success(t('views.common.deleteSuccess'))
        await load()
      },
    })
  }

  function resetDrawer() {
    drawerTab.value = 'base'
    i18nOriginal = {}
    i18nModel.value = {}
    editModel.link_id = 0
    editModel.link_name = ''
    editModel.link_url = ''
    editModel.link_logo = ''
    editModel.link_type = 0
    editModel.link_sort = 0
    editModel.link_status = 1
  }

  /** 回链检测（v10 Index::check_back_link）：抓对方页面看是否含本站地址 */
  const backCheckOpen = ref(false)
  const backChecking = ref(false)
  const backCheckUrl = ref('')
  const backCheckResult = ref<{ normal: boolean; site_url: string; error: string | null } | null>(null)

  /** 后端 LinkBackCheckService 返回的 error 码；未知码回退显示原码 */
  function backCheckErrorLabel(code: string): string {
    switch (code) {
      case 'blocked':
        return t('views.link.backCheckErrBlocked')
      case 'too_large':
        return t('views.link.backCheckErrTooLarge')
      case 'network':
        return t('views.link.backCheckErrNetwork')
      case 'site_url_empty':
        return t('views.link.backCheckErrSiteUrlEmpty')
      default:
        return code
    }
  }

  const backCheckResultText = computed(() => {
    const r = backCheckResult.value
    if (!r) return ''
    if (r.normal) return `${t('views.link.backCheckNormal')} (${r.site_url})`
    const err = r.error ? backCheckErrorLabel(r.error) : ''
    return t('views.link.backCheckAbnormal') + (err ? ` · ${err}` : '')
  })

  function openBackCheck() {
    backCheckResult.value = null
    backCheckUrl.value = ''
    backCheckOpen.value = true
  }

  async function doBackCheck() {
    const url = backCheckUrl.value.trim()
    if (!url) return
    backChecking.value = true
    try {
      backCheckResult.value = (await adminLinkCheckBackLink({ url })) as unknown as {
        normal: boolean
        site_url: string
        error: string | null
      }
    } catch (e) {
      message.error(e instanceof ApiError ? e.message : t('views.common.loadFailed'))
    } finally {
      backChecking.value = false
    }
  }

  function openCreate() {
    resetDrawer()
    drawerOpen.value = true
  }

  async function openEdit(record: LinkRow) {
    resetDrawer()
    Object.assign(editModel, normalizeRow(record))
    try {
      i18nOriginal = normalizeI18n('link', await fetchLinkI18n(record.link_id))
    } catch {
      i18nOriginal = {}
    }
    i18nModel.value = cloneI18n(i18nOriginal)
    drawerOpen.value = true
  }

  async function submitDrawer() {
    if (!String(editModel.link_url || '').trim()) {
      message.warning(t('views.link.pleaseFillLink'))
      return
    }
    if (!String(editModel.link_name || '').trim()) {
      message.warning(t('views.link.pleaseFillName'))
      return
    }
    saving.value = true
    try {
      const i18n = changedI18n('link', i18nOriginal, i18nModel.value)
      if (editModel.link_id) await updateLink(editModel.link_id, editModel, i18n)
      else await createLink(editModel, i18n)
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
</script>

<style lang="less" scoped>
  .mac-link__toolbar {
    margin-bottom: 12px;
  }

  .mac-link__danger {
    color: #ff4d4f;
  }
</style>
