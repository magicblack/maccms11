<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <div class="mac-annex__toolbar">
      <div class="mac-flex-wrap mac-annex__filters">
        <a-select
          v-model:value="filters.mid"
          allow-clear
          :placeholder="$t('views.annex.kea0022')"
          style="width: 140px"
          :options="ANNEX_MID_OPTIONS"
          data-testid="annex-mid-filter"
        />
        <a-input
          v-model:value="filters.ext"
          allow-clear
          :placeholder="$t('views.annex.k4a63ed')"
          style="width: 120px"
          :maxlength="8"
          data-testid="annex-ext-filter"
          @press-enter="search"
        />
        <a-select
          v-model:value="filters.referenced"
          allow-clear
          :placeholder="$t('views.annex.k888bfe')"
          style="width: 140px"
          :options="ANNEX_REFERENCED_OPTIONS"
          data-testid="annex-referenced-filter"
        />
        <a-select
          v-model:value="filters.type"
          allow-clear
          :placeholder="$t('views.annex.typeGroup')"
          style="width: 120px"
          :options="typeOptions"
          data-testid="annex-type-filter"
        />
        <a-input
          v-model:value="filters.keyword"
          allow-clear
          :placeholder="$t('views.annex.searchKeyword')"
          style="width: 220px"
          :maxlength="100"
          data-testid="annex-search-input"
          @press-enter="search"
        />
        <a-button type="primary" data-testid="annex-search-btn" @click="search">{{ $t('views.common.query') }}</a-button>
      </div>

      <div class="mac-flex-wrap mac-annex__actions">
        <a-radio-group
          v-model:value="viewMode"
          button-style="solid"
          size="small"
          data-testid="annex-view-mode"
        >
          <a-radio-button value="browser">
            <AppstoreOutlined />
            {{ $t('views.annex.viewBrowser') }}
          </a-radio-button>
          <a-radio-button value="table">
            <UnorderedListOutlined />
            {{ $t('views.annex.viewTable') }}
          </a-radio-button>
          <a-radio-button value="folder" data-testid="annex-view-folder">
            <FolderOutlined />
            {{ $t('views.annex.viewFolder') }}
          </a-radio-button>
        </a-radio-group>
        <a-button
          danger
          data-testid="annex-batch-del-btn"
          :disabled="!selectedKeys.length || viewMode === 'folder'"
          @click="batchRemove"
        >
          {{ $t('views.annex.deleteCheck') }}
        </a-button>
        <a-button data-testid="annex-tool-verify" @click="openTool('verify')">
          {{ $t('views.annex.k4a5e40') }}
        </a-button>
        <a-button data-testid="annex-tool-init" @click="openTool('init')">
          {{ $t('views.annex.k9e02ae') }}
        </a-button>
        <a-button data-testid="annex-tool-scan" @click="openTool('scan')">
          {{ $t('views.annex.toolScanStorage') }}
        </a-button>
      </div>
    </div>

    <AnnexToolsPanel v-model:open="toolOpen" :kind="toolKind" @finished="load" />

    <AnnexFolderView v-if="viewMode === 'folder'" ref="folderRef" @remove-path="removePath" />

    <AnnexFileBrowser
      v-else-if="viewMode === 'browser'"
      :items="displayRows"
      :selected-ids="selectedKeys"
      :active-id="activeAnnexId"
      :pagination="browserPagination"
      @update:selected-ids="selectedKeys = $event"
      @update:active-id="activeAnnexId = $event"
      @page-change="onBrowserPageChange"
      @open="openAnnexFile"
      @detail="openDetail"
      @remove="removeOne"
    />

    <a-table
      v-else
      data-testid="annex-table"
      :columns="columns"
      :data-source="displayRows"
      :pagination="pagination"
      :row-selection="rowSelection"
      row-key="id"
      size="small"
      :scroll="{ x: 1320 }"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'size'">
          {{ formatSize(record.size) }}
        </template>
        <template v-else-if="column.key === 'ref'">
          {{ annexReferenceText(record.mid, record.rid) }}
        </template>
        <template v-else-if="column.key === 'created_at'">
          {{ formatTime(record.created_at) }}
        </template>
        <template v-else-if="column.key === 'path'">
          <span class="mac-annex__path" :title="record.path">{{ record.path }}</span>
        </template>
        <template v-else-if="column.key === 'action'">
          <a-space size="small">
            <a data-testid="annex-detail-link" @click="openDetail(asRow(record))">{{ $t('views.common.detail') }}</a>
            <a
              class="mac-annex__danger"
              data-testid="annex-del-link"
              @click="removeOne(asRow(record))"
            >
              {{ $t('views.common.delete') }}
            </a>
          </a-space>
        </template>
      </template>
    </a-table>

    <a-drawer
      v-model:open="detailOpen"
      :title="$t('views.annex.k194d99')"
      width="520"
      destroy-on-close
      data-testid="annex-detail-drawer"
    >
      <a-spin :spinning="detailLoading">
        <a-form v-if="detail" layout="vertical" data-testid="annex-detail-form">
          <a-form-item :label="$t('views.annex.kdf37fb')">
            <a-input :value="detail.original_name" readonly data-testid="annex-original-name" />
          </a-form-item>
          <a-form-item :label="$t('views.annex.k20ab32')">
            <a-input :value="detail.path" readonly data-testid="annex-path" />
          </a-form-item>
          <a-form-item :label="$t('views.annex.fileSize')">
            <a-input :value="formatSize(detail.size)" readonly data-testid="annex-size" />
          </a-form-item>
          <a-form-item :label="$t('views.annex.type')">
            <a-input :value="detail.mime" readonly data-testid="annex-mime" />
          </a-form-item>
          <a-form-item :label="$t('views.annex.k4a63ed')">
            <a-input :value="detail.ext" readonly data-testid="annex-ext" />
          </a-form-item>
          <a-form-item :label="$t('views.annex.k9b66f7')">
            <a-input
              :value="annexReferenceText(detail.mid, detail.rid, $t('views.annex.notReferenced'))"
              readonly
              data-testid="annex-ref"
            />
          </a-form-item>
          <a-form-item :label="$t('views.annex.uploadTime')">
            <a-input :value="formatTime(detail.created_at)" readonly data-testid="annex-created-at" />
          </a-form-item>
        </a-form>
      </a-spin>
    </a-drawer>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, h, onMounted, reactive, ref, watch } from 'vue'
  import { Modal, message } from 'ant-design-vue'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import { AppstoreOutlined, FolderOutlined, UnorderedListOutlined } from '@ant-design/icons-vue'
  import dayjs from 'dayjs'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import AnnexFileBrowser from '@/views/annex/AnnexFileBrowser.vue'
  import AnnexFolderView from '@/views/annex/AnnexFolderView.vue'
  import AnnexToolsPanel from '@/views/annex/AnnexToolsPanel.vue'
  import type { AnnexToolKind } from '@/api/annexTools'
  import {
    ANNEX_MID_OPTIONS,
    ANNEX_REFERENCED_OPTIONS,
    ANNEX_TYPE_GROUPS,
    annexReferenceText,
    batchDeleteAnnexes,
    fetchAnnexDetail,
    fetchAnnexList,
    removeAnnex,
    type Annex,
    type AnnexBatchDeleteResult,
    type AnnexTypeGroup,
  } from '@/api/annex'
  import { ApiError } from '@/adapters/http/types'
  import { formatSize, resolveUploadPreviewUrl } from '@/api/upload'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'AnnexIndexPage' })

  const VIEW_MODE_KEY = 'mac_annex_view_mode'
  type AnnexViewMode = 'browser' | 'table' | 'folder'

  function readViewMode(): AnnexViewMode {
    try {
      const raw = sessionStorage.getItem(VIEW_MODE_KEY)
      return raw === 'table' || raw === 'folder' ? raw : 'browser'
    } catch {
      return 'browser'
    }
  }

  const viewMode = ref<AnnexViewMode>(readViewMode())
  const activeAnnexId = ref<number | null>(null)

  function persistViewMode() {
    try {
      sessionStorage.setItem(VIEW_MODE_KEY, viewMode.value)
    } catch {
      /* ignore */
    }
  }

  watch(viewMode, persistViewMode)

  const pageTitle = computed(() => t('views.annex.attachmentManage'))
  const loading = ref(false)
  const rows = ref<Annex[]>([])
  const folderRef = ref<InstanceType<typeof AnnexFolderView> | null>(null)
  const selectedKeys = ref<number[]>([])
  const detailOpen = ref(false)
  const detailLoading = ref(false)
  const detail = ref<Annex | null>(null)
  const toolOpen = ref(false)
  const toolKind = ref<AnnexToolKind | null>(null)

  function openTool(kind: AnnexToolKind) {
    toolKind.value = kind
    toolOpen.value = true
  }

  const filters = reactive({
    mid: undefined as number | undefined,
    ext: '',
    referenced: undefined as number | undefined,
    type: undefined as AnnexTypeGroup | undefined,
    keyword: '',
  })

  const TYPE_LABEL_KEYS: Record<AnnexTypeGroup, string> = { image: 'typeImage', media: 'typeMedia', file: 'typeFile' }
  const typeOptions = computed(() =>
    ANNEX_TYPE_GROUPS.map((value) => ({ value, label: t(`views.annex.${TYPE_LABEL_KEYS[value]}`) })),
  )

  const pager = reactive({
    page: 1,
    limit: 20,
    total: 0,
  })

  const columns = computed(() => [
    { title: 'ID', dataIndex: 'id', key: 'id', width: 72 },
    { title: t('views.annex.fileSize'), key: 'size', width: 110 },
    { title: t('views.annex.type'), dataIndex: 'mime', key: 'mime', width: 150 },
    { title: t('views.annex.k4a63ed'), dataIndex: 'ext', key: 'ext', width: 90 },
    { title: t('views.annex.kdf37fb'), dataIndex: 'original_name', key: 'original_name', width: 200, ellipsis: true },
    { title: t('views.annex.k9b66f7'), key: 'ref', width: 130 },
    { title: t('views.annex.uploadTime'), key: 'created_at', width: 170 },
    { title: t('views.annex.k20ab32'), key: 'path', ellipsis: true },
    { title: t('views.common.action'), key: 'action', width: 110, fixed: 'right' as const },
  ])

  /** 关键词与大类由服务端筛选 */
  const displayRows = computed(() => rows.value)

  const pagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.limit,
    total: pager.total,
    showSizeChanger: true,
    showTotal: (n) => t('views.annex.total', { n }),
  }))

  const browserPagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.limit,
    total: pager.total,
    showSizeChanger: true,
    size: 'small',
    showTotal: (n) => t('views.annex.total', { n }),
  }))

  const rowSelection = computed(() => ({
    selectedRowKeys: selectedKeys.value,
    onChange: (keys: (string | number)[]) => {
      selectedKeys.value = keys.map((k) => Number(k))
    },
  }))

  /** 表格插槽给出的 record 是宽松类型，这里收敛成行类型 */
  const asRow = (record: unknown) => record as Annex

  function formatTime(value?: string | null) {
    if (!value) return '—'
    const d = dayjs(value)
    return d.isValid() ? d.format('YYYY-MM-DD HH:mm') : value
  }

  function fileUrl(path: string) {
    return resolveUploadPreviewUrl(path)
  }

  function openAnnexFile(record: Annex) {
    const url = fileUrl(record.path)
    if (!url) return
    window.open(url, '_blank', 'noopener,noreferrer')
  }

  function onBrowserPageChange(page: number, pageSize: number) {
    pager.page = page
    pager.limit = pageSize
    load()
  }

  watch(displayRows, (list) => {
    if (!list.length) {
      activeAnnexId.value = null
      return
    }
    if (activeAnnexId.value == null || !list.some((r) => r.id === activeAnnexId.value)) {
      activeAnnexId.value = list[0].id
    }
  })

  async function load() {
    loading.value = true
    try {
      const data = await fetchAnnexList({
        page: pager.page,
        per_page: pager.limit,
        mid: filters.mid ?? null,
        ext: filters.ext,
        referenced: filters.referenced ?? null,
        type: filters.type ?? null,
        keyword: filters.keyword,
      })
      rows.value = data.items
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

  function onTableChange(pag: TablePaginationConfig) {
    pager.page = pag.current || 1
    pager.limit = pag.pageSize || 20
    load()
  }

  async function reloadCurrent() {
    if (viewMode.value === 'folder') await folderRef.value?.reload()
    else await load()
  }

  /** 有真实引用的行列出来，确认后带 force 再删这些 */
  function confirmForce(inUse: AnnexBatchDeleteResult['in_use']) {
    Modal.confirm({
      title: t('views.annex.inUseTitle'),
      content: () =>
        h('div', { 'data-testid': 'annex-force-modal' }, [
          h('p', t('views.annex.inUseDesc')),
          h(
            'ul',
            inUse.map((row) => h('li', t('views.annex.inUseRow', { path: row.path, ref: annexReferenceText(row.mid, row.rid) }))),
          ),
        ]),
      okText: t('views.annex.forceDelete'),
      okType: 'danger',
      onOk: async () => {
        try {
          await batchDeleteAnnexes({ ids: inUse.map((row) => row.id), force: true })
          message.success(t('views.common.deleteSuccess'))
        } catch (e) {
          message.error(e instanceof Error ? e.message : t('views.common.deleteFailed'))
        }
        await reloadCurrent()
      },
    })
  }

  /** 批量端点：ID 或路径，一次合计 ≤200 */
  async function removeMany(body: { ids?: number[]; paths?: string[] }) {
    try {
      const result = await batchDeleteAnnexes(body)
      const failed = result.in_use.length + result.not_found.ids.length + result.not_found.paths.length
      if (failed) message.warning(t('views.annex.batchDeleteResult', { ok: result.deleted.length, failed }))
      else message.success(t('views.common.deleteSuccess'))
      await reloadCurrent()
      if (result.in_use.length) confirmForce(result.in_use)
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.deleteFailed'))
    }
  }

  function removePath(path: string) {
    Modal.confirm({
      title: t('views.annex.deletePathConfirm', { path }),
      okType: 'danger',
      onOk: () => removeMany({ paths: [path] }),
    })
  }

  function batchRemove() {
    const ids = [...selectedKeys.value]
    if (!ids.length) return
    Modal.confirm({
      title: t('views.annex.k955eba'),
      okType: 'danger',
      onOk: () => removeMany({ ids }),
    })
  }

  async function openDetail(record: Annex) {
    detail.value = record
    detailOpen.value = true
    detailLoading.value = true
    try {
      detail.value = await fetchAnnexDetail(record.id)
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      detailLoading.value = false
    }
  }

  function removeOne(record: Annex) {
    Modal.confirm({
      title: t('views.annex.confirmDeleteAnnex', {
        name: record.original_name || record.path,
      }),
      okType: 'danger',
      onOk: async () => {
        try {
          await removeAnnex(record.id)
          message.success(t('views.common.deleteSuccess'))
        } catch (e) {
          if (e instanceof ApiError && e.error === 'annex_in_use' && record.mid != null) {
            confirmForce([{ id: record.id, path: record.path, mid: record.mid, rid: record.rid }])
          } else {
            message.error(e instanceof Error ? e.message : t('views.common.deleteFailed'))
          }
        }
        await load()
      },
    })
  }

  onMounted(load)
</script>

<style lang="less" scoped>
  .mac-annex__toolbar {
    display: flex;
    flex-direction: column;
    gap: 12px;
    margin-bottom: 12px;
  }

  .mac-annex__actions {
    align-items: center;
    gap: 8px;
  }

  .mac-annex__danger {
    color: #ff4d4f;
  }

  .mac-annex__path {
    display: inline-block;
    max-width: 100%;
    overflow: hidden;
    color: rgba(0, 0, 0, 0.65);
    vertical-align: bottom;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

</style>
