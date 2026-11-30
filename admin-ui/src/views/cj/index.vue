<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <div class="mac-cj__toolbar">
      <div class="mac-flex-wrap mac-flex-wrap--8">
        <a-button type="primary" data-testid="cj-add-btn" @click="goCreate">
          <template #icon><PlusOutlined /></template>
          {{ $t('views.common.add') }}
        </a-button>
        <a-button danger data-testid="cj-batch-del-btn" :disabled="!selectedKeys.length" @click="batchRemove">
          {{ $t('views.cj.deleteCheck') }}
        </a-button>
        <a-button data-testid="cj-export-btn" :disabled="!selectedKeys.length" @click="exportSelected">
          {{ $t('views.cj.exportNode') }}
        </a-button>
        <a-button data-testid="cj-import-btn" @click="openImport">
          {{ $t('views.cj.importNode') }}
        </a-button>
      </div>
    </div>

    <a-table
      data-testid="cj-table"
      :columns="columns"
      :data-source="rows"
      :pagination="pagination"
      :row-selection="rowSelection"
      row-key="nodeid"
      size="small"
      :scroll="{ x: 900 }"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'lastdate'">
          {{ formatDate(record.lastdate) }}
        </template>
        <template v-else-if="column.key === 'ops'">
          <div class="mac-flex-wrap mac-flex-wrap--8">
            <a data-testid="cj-col-url-link" @click="goColUrl((record as CjNodeRow))">{{ $t('views.cj.collectUrl') }}</a>
            <a data-testid="cj-col-content-link" @click="goColContent((record as CjNodeRow))">{{ $t('views.cj.collectContent') }}</a>
            <a data-testid="cj-publish-link" @click="goPublish((record as CjNodeRow))">{{ $t('views.cj.publish') }}</a>
          </div>
        </template>
        <template v-else-if="column.key === 'action'">
          <a-space size="small">
            <a @click="goEdit((record as CjNodeRow))">{{ $t('views.common.edit') }}</a>
            <a class="mac-cj__danger" @click="removeOne((record as CjNodeRow))">{{ $t('views.common.delete') }}</a>
          </a-space>
        </template>
      </template>
    </a-table>


    <a-modal
      v-model:open="importOpen"
      :title="$t('views.cj.importNode')"
      :confirm-loading="importing"
      :ok-text="$t('views.cj.importNode')"
      @ok="doImport"
    >
      <div data-testid="cj-import-modal">
        <a-alert type="info" show-icon :message="$t('views.cj.importHint')" class="mac-cj__import-hint" />
        <a-upload-dragger
          :before-upload="handleImportFile"
          :show-upload-list="false"
          accept=".json,.txt"
          data-testid="cj-import-file"
        >
          <p>{{ $t('views.cj.importChooseFile') }}</p>
        </a-upload-dragger>
        <p v-if="importFileName" data-testid="cj-import-filename">{{ importFileName }}</p>
      </div>
    </a-modal>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import { useRoute, useRouter } from 'vue-router'
  import { Modal, message } from 'ant-design-vue'
  import { ApiError } from '@/adapters/http'
  import { adminCjNodeExport, adminCjNodeImport } from '@/api/generated/endpoints/admin-cj'
  import type { CjNodeImportRequest } from '@/api/generated/models/cjNodeImportRequest'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import { PlusOutlined } from '@ant-design/icons-vue'
  import dayjs from 'dayjs'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import { deleteCjNodes, fetchCjList, importCjRuleFile, type CjNodeRow } from '@/api/cj'
  import { useI18n, transformI18n } from '@/hooks/useI18n'
  import { cjRouteBase } from './cjForm'

  const { t } = useI18n()

  defineOptions({ name: 'CjIndexPage' })

  const route = useRoute()
  const router = useRouter()
  const loading = ref(false)
  const rows = ref<CjNodeRow[]>([])
  const selectedKeys = ref<number[]>([])
  const pager = reactive({ page: 1, limit: 20, total: 0 })

  const pageTitle = computed(() => transformI18n(route.meta?.title as string) || t('views.cj.diyRule'))

  const columns = computed(() => [
    { title: 'ID', dataIndex: 'nodeid', key: 'nodeid', width: 72 },
    { title: t('views.common.name'), dataIndex: 'name', key: 'name' },
    { title: t('views.cj.upCollect'), key: 'lastdate', width: 160 },
    { title: t('views.cj.collectAction'), key: 'ops', width: 240 },
    { title: t('views.cj.manage'), key: 'action', width: 120, fixed: 'right' as const },
  ])

  const pagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.limit,
    total: pager.total,
    showTotal: (n) => t('views.cj.totalCount', { n }),
  }))

  const rowSelection = computed(() => ({
    selectedRowKeys: selectedKeys.value,
    onChange: (keys: (string | number)[]) => {
      selectedKeys.value = keys.map((k) => Number(k))
    },
  }))

  function formatDate(ts: number) {
    if (!ts) return '—'
    return dayjs(ts * 1000).format('YYYY-MM-DD HH:mm')
  }

  function moduleBase() {
    const mod = String(route.meta?.moduleKey || '9')
    return `/mac/${mod}`
  }

  function goColUrl(record: CjNodeRow) {
    router.push({ path: `${moduleBase()}/cj/col_url`, query: { id: String(record.nodeid) } })
  }

  function goColContent(record: CjNodeRow) {
    router.push({ path: `${moduleBase()}/cj/col_content`, query: { id: String(record.nodeid) } })
  }

  function goPublish(record: CjNodeRow) {
    router.push({
      path: `${moduleBase()}/cj/publish`,
      query: { id: String(record.nodeid), status: '2' },
    })
  }

  async function load() {
    loading.value = true
    try {
      const data = await fetchCjList({ page: pager.page, limit: pager.limit })
      rows.value = data.list || []
      pager.total = data.total || 0
      pager.page = data.page || pager.page
      selectedKeys.value = []
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  function onTableChange(pag: TablePaginationConfig) {
    pager.page = pag.current || 1
    pager.limit = pag.pageSize || pager.limit
    load()
  }

  function removeOne(record: CjNodeRow) {
    Modal.confirm({
      title: t('views.cj.k3ffe10'),
      onOk: async () => {
        await deleteCjNodes(record.nodeid)
        message.success(t('views.common.deleteSuccess'))
        await load()
      },
    })
  }

  /** 导出选中节点规则（GET /admin/cj-nodes/{id}/export，JSON 文档，v10 是 base64 文本、v11 直下 JSON） */
  async function exportSelected() {
    if (!selectedKeys.value.length) return
    try {
      const docs: unknown[] = []
      for (const id of selectedKeys.value) {
        docs.push(await adminCjNodeExport(Number(id)))
      }
      // 单个节点导出对象；多个节点导出对象数组，本页导入会逐个提交（后端导入端点一次只收一个对象）
      const payload = docs.length === 1 ? docs[0] : docs
      const blob = new Blob([JSON.stringify(payload, null, 2)], { type: 'application/json' })
      const url = URL.createObjectURL(blob)
      const a = document.createElement('a')
      a.href = url
      a.download = `cj-nodes-${Date.now()}.json`
      a.click()
      URL.revokeObjectURL(url)
    } catch (e) {
      message.error(e instanceof ApiError ? e.message : t('views.common.loadFailed'))
    }
  }

  const importOpen = ref(false)
  const importing = ref(false)
  const importFileName = ref('')
  /** 解析后的导入文件：单个规则对象，或规则对象数组（多选导出的产物） */
  let importBody: unknown = null
  /** 不是 JSON 的文件（v10 导出的 `.txt`，`base64(json)`）原样上传，由服务端识别与转换 */
  let importRawFile: File | null = null
  /** 本次导入文件累计已成功导入的节点数与文件内节点总数（失败重试时 importBody 只剩未导入项，提示仍按整个文件计） */
  let importDone = 0
  let importTotal = 0

  function openImport() {
    importBody = null
    importRawFile = null
    importDone = 0
    importTotal = 0
    importFileName.value = ''
    importOpen.value = true
  }

  function isRuleDoc(v: unknown): v is CjNodeImportRequest {
    return typeof v === 'object' && v !== null && !Array.isArray(v)
  }

  function handleImportFile(file: File) {
    const reader = new FileReader()
    reader.onload = () => {
      importRawFile = null
      const text = String(reader.result)
      if (!text.trim().startsWith('{') && !text.trim().startsWith('[')) {
        importBody = null
        importRawFile = file
        importDone = 0
        importTotal = 1
        importFileName.value = file.name
        return
      }
      try {
        const parsed: unknown = JSON.parse(text)
        const valid = Array.isArray(parsed) ? parsed.length > 0 && parsed.every(isRuleDoc) : isRuleDoc(parsed)
        if (!valid) throw new Error('invalid rule document')
        importBody = parsed
        importDone = 0
        importTotal = Array.isArray(parsed) ? parsed.length : 1
        importFileName.value = file.name
      } catch {
        importBody = null
        importFileName.value = ''
        message.error(t('views.cj.importInvalidJson'))
      }
    }
    reader.readAsText(file)
    return false
  }

  /**
   * 导入端点一次只收一个对象（数组 422）：数组逐个提交，遇错中止，已导入的保留并刷新列表；
   * 中止后 importBody 只保留未导入的剩余项，弹窗不关，修正问题后再点导入只会续传，不会把已导入的节点重复新建
   */
  async function doImport() {
    if (importRawFile) {
      importing.value = true
      try {
        await importCjRuleFile(importRawFile)
        importRawFile = null
        message.success(t('views.common.saveSuccess'))
        importOpen.value = false
        await load()
      } catch (e) {
        message.error(e instanceof ApiError ? e.message : t('views.common.loadFailed'))
      } finally {
        importing.value = false
      }
      return
    }
    if (!importBody) {
      message.warning(t('views.cj.importChooseFile'))
      return
    }
    const docs = (Array.isArray(importBody) ? importBody : [importBody]) as CjNodeImportRequest[]
    importing.value = true
    let done = 0
    try {
      for (const doc of docs) {
        await adminCjNodeImport(doc)
        done++
        importDone++
      }
      message.success(t('views.common.saveSuccess'))
      importOpen.value = false
    } catch (e) {
      const reason = e instanceof ApiError ? e.message : t('views.common.loadFailed')
      importBody = docs.slice(done)
      message.error(
        importTotal > 1 ? t('views.cj.importPartialFailed', { done: importDone, total: importTotal, reason }) : reason,
      )
    } finally {
      importing.value = false
      if (done > 0) await load()
    }
  }

  function batchRemove() {
    if (!selectedKeys.value.length) return
    Modal.confirm({
      title: t('views.cj.kf7b87a'),
      okType: 'danger',
      onOk: async () => {
        await deleteCjNodes(selectedKeys.value)
        message.success(t('views.common.deleteSuccess'))
        await load()
      },
    })
  }

  function goCreate() {
    router.push(`${cjRouteBase(route.meta?.moduleKey)}/cj/info`)
  }

  function goEdit(record: CjNodeRow) {
    router.push({
      path: `${cjRouteBase(route.meta?.moduleKey)}/cj/info`,
      query: { id: String(record.nodeid) },
    })
  }

  onMounted(load)
</script>

<style lang="less" scoped>
  .mac-cj__toolbar {
    margin-bottom: 12px;
  }

  .mac-cj__danger {
    color: #ff4d4f;
  }

  .mac-cj__tip {
    margin-bottom: 12px;
  }

  .mac-cj__inline {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
  }

  .mac-cj__diy {
    margin-top: 12px;
    padding-top: 8px;
    border-top: 1px dashed #f0f0f0;
  }

  .mac-cj__diy-del {
    display: flex;
    align-items: center;
    padding-top: 30px;
  }

  .mac-cj__test-out {
    margin: 0;
    max-height: 480px;
    overflow: auto;
    font-size: 12px;
    white-space: pre-wrap;
    word-break: break-all;
  }

  .mac-cj__import-hint {
    margin-bottom: 12px;
  }
</style>
