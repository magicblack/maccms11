import { computed, onMounted, reactive, ref } from 'vue'
import { Modal, message } from 'ant-design-vue'
import type { TableColumnsType } from 'ant-design-vue'
import {
  batchDeleteVodConfig,
  deleteVodConfig,
  fetchVodConfigInfo,
  fetchVodConfigList,
  patchVodConfigField,
  patchVodPlayerParseUrl,
  saveVodConfig,
  saveVodConfigSorts,
  type VodConfigLangEntry,
  type VodConfigModule,
  type VodConfigRow,
} from '@/api/vodConfig'
import { useI18n } from '@/hooks/useI18n'

export type VodConfigPageMode = 'simple' | 'extended'

export interface UseVodConfigListOptions {
  module: VodConfigModule
  /** 返回已翻译文案的 getter：在 computed 里求值，切换语言后随之更新 */
  pageTitle: () => string
  testIdPrefix: string
  mode: VodConfigPageMode
  desLabel?: () => string
}

export function useVodConfigList(options: UseVodConfigListOptions) {
  const { t } = useI18n()

  /** 表格列/标签文案在渲染期取词（computed 依赖 locale，切语言即时生效） */
  function statusTag(status: number | string) {
    return Number(status) === 1 ? t('components.configFields.enable') : t('components.configFields.disable')
  }

  function targetLabel(target?: string) {
    return target === '_blank' ? t('components.configFields.newWindow') : t('components.configFields.currentWindow')
  }

  const loading = ref(false)
  const saving = ref(false)
  const rows = ref<VodConfigRow[]>([])
  const selectedKeys = ref<string[]>([])
  const drawerOpen = ref(false)
  const drawerTab = ref('base')
  const drawerMode = ref<'create' | 'edit'>('create')

  const editModel = reactive({
    from: '',
    show: '',
    des: '',
    tip: '',
    sort: 0,
    status: 1,
    ps: 0,
    target: '_self',
    parse: '',
    /** 播放器 JS（`options.js`） */
    code: '',
    /** 编辑时回带的内部名、原 options、译文（见 `vodConfig.ts`），新建前必须清掉，免得带进另一条 */
    name: '',
    rawOptions: undefined as Record<string, unknown> | undefined,
    i18n: {} as Record<string, VodConfigLangEntry>,
  })

  const isEdit = computed(() => drawerMode.value === 'edit')

  const columns = computed<TableColumnsType>(() => {
    const base: TableColumnsType = [
      { title: t('components.configFields.sort'), dataIndex: 'sort', key: 'sort', width: 110 },
      { title: t('components.configFields.code'), dataIndex: 'from', key: 'from', width: 100 },
      { title: t('components.configFields.name'), dataIndex: 'show', key: 'show', width: 160 },
      { title: t('components.configFields.status'), key: 'status', width: 88 },
    ]
    if (options.mode === 'extended') {
      base.push(
        { title: t('components.configFields.parseColumn'), key: 'ps', width: 88 },
        { title: t('components.configFields.windowColumn'), key: 'target', width: 100 },
        { title: t('components.configFields.standaloneApi'), dataIndex: 'parse', key: 'parse', width: 140, ellipsis: true },
      )
    }
    base.push(
      { title: options.desLabel?.() || t('components.configFields.remark'), dataIndex: 'des', key: 'des', width: 140, ellipsis: true },
      { title: t('components.configFields.tip'), dataIndex: 'tip', key: 'tip', width: 160, ellipsis: true },
      { title: t('components.configFields.action'), key: 'action', width: options.mode === 'extended' ? 200 : 140, fixed: 'right' },
    )
    return base
  })

  /** 三页都可勾选（v10 `BatchPlayer` 与下载器、服务器组列表的批量操作） */
  const rowSelection = computed(() => ({
    selectedRowKeys: selectedKeys.value,
    onChange: (keys: (string | number)[]) => {
      selectedKeys.value = keys.map(String)
    },
  }))

  /** 列表里直接改的排序值：编码 => 新 sort；「保存排序」一次提交（v10 `BatchPlayer::batchSort()`） */
  const sortDrafts = reactive<Record<string, number>>({})
  const sortDirty = computed(() =>
    rows.value.some((row) => sortDrafts[row.from] !== undefined && sortDrafts[row.from] !== Number(row.sort)),
  )

  function sortValue(row: VodConfigRow) {
    return sortDrafts[row.from] ?? Number(row.sort || 0)
  }

  function setSortDraft(row: VodConfigRow, value: number | string | null) {
    sortDrafts[row.from] = Math.max(0, Math.min(65535, Number(value ?? 0) || 0))
  }

  async function load() {
    loading.value = true
    try {
      const data = await fetchVodConfigList(options.module)
      rows.value = (data.list || []).map((row) => ({
        ...row,
        sort: Number(row.sort || 0),
        status: Number(row.status ?? 1),
        ps: Number(row.ps ?? 0),
        target: row.target || '_self',
      }))
      selectedKeys.value = []
      for (const key of Object.keys(sortDrafts)) delete sortDrafts[key]
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('components.configFields.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  function resetDrawer() {
    editModel.from = ''
    editModel.show = ''
    editModel.des = ''
    editModel.tip = ''
    editModel.sort = 0
    editModel.status = 1
    editModel.ps = 0
    editModel.target = '_self'
    editModel.parse = ''
    editModel.code = ''
    editModel.name = ''
    editModel.rawOptions = undefined
    editModel.i18n = {}
    drawerTab.value = 'base'
  }

  async function openCreate() {
    resetDrawer()
    drawerMode.value = 'create'
    try {
      const data = await fetchVodConfigInfo(options.module)
      Object.assign(editModel, data.info || {})
      editModel.from = ''
    } catch {
      /* 空表单 */
    }
    drawerOpen.value = true
  }

  async function openEdit(record: VodConfigRow) {
    resetDrawer()
    drawerMode.value = 'edit'
    try {
      const data = await fetchVodConfigInfo(options.module, record.from)
      Object.assign(editModel, data.info || record)
    } catch {
      Object.assign(editModel, record)
    }
    drawerOpen.value = true
  }

  async function submitDrawer() {
    const from = String(editModel.from || '').trim()
    if (!from) {
      message.warning(t('components.configFields.pleaseFillCode'))
      return
    }
    if (!String(editModel.show || '').trim()) {
      message.warning(t('components.configFields.pleaseFillName'))
      return
    }
    saving.value = true
    try {
      await saveVodConfig(options.module, { ...editModel, __edit: drawerMode.value === 'edit' })
      message.success(t('components.configFields.saveSuccess'))
      drawerOpen.value = false
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('components.configFields.saveFailed'))
    } finally {
      saving.value = false
    }
  }

  function removeOne(record: VodConfigRow) {
    Modal.confirm({
      title: t('components.configFields.deleteConfirm', { name: record.show || record.from }),
      okType: 'danger',
      onOk: async () => {
        await deleteVodConfig(options.module, record.from)
        message.success(t('components.configFields.deleteSuccess'))
        await load()
      },
    })
  }

  async function saveSorts() {
    const items = rows.value
      .filter((row) => sortDrafts[row.from] !== undefined && sortDrafts[row.from] !== Number(row.sort))
      .map((row) => ({ code: row.from, sort: sortDrafts[row.from] }))
    if (!items.length) {
      message.info(t('components.configFields.dictNoSortChange'))
      return
    }
    try {
      const res = await saveVodConfigSorts(options.module, items)
      message.success(t('components.configFields.dictSortsSaved', { count: res.updated }))
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('components.configFields.operateFailed'))
    }
  }

  function batchRemove() {
    const codes = [...selectedKeys.value]
    if (!codes.length) return
    Modal.confirm({
      title: t('components.configFields.dictBatchDeleteConfirm', { count: codes.length }),
      okType: 'danger',
      onOk: async () => {
        try {
          const res = await batchDeleteVodConfig(options.module, codes)
          const lines = res.skipped.map((s) =>
            t(s.reason === 'in_use' ? 'components.configFields.dictSkippedInUse' : 'components.configFields.dictSkippedNotFound', {
              code: s.code,
            }),
          )
          const summary = t('components.configFields.dictBatchDeleteResult', { count: res.deleted.length })
          if (lines.length) {
            Modal.warning({ title: summary, content: lines.join('\n'), class: 'mac-vodcfg__skipped' })
          } else {
            message.success(summary)
          }
          await load()
        } catch (e) {
          message.error(e instanceof Error ? e.message : t('components.configFields.operateFailed'))
        }
      },
    })
  }

  /** 播放器批量设解析接口（v10 `BatchPlayer::batchParse()`），空串表示清除 */
  const parseUrlOpen = ref(false)
  const parseUrlValue = ref('')
  async function submitParseUrl() {
    if (!selectedKeys.value.length) return
    try {
      await patchVodPlayerParseUrl(selectedKeys.value, parseUrlValue.value.trim())
      message.success(t('components.configFields.saveSuccess'))
      parseUrlOpen.value = false
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('components.configFields.operateFailed'))
    }
  }

  async function batchField(col: 'status' | 'ps', val: '0' | '1') {
    if (!selectedKeys.value.length) return
    try {
      await patchVodConfigField(options.module, selectedKeys.value, col, val)
      message.success(t('components.configFields.saveSuccess'))
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('components.configFields.operateFailed'))
    }
  }

  onMounted(load)

  return {
    loading,
    saving,
    rows,
    selectedKeys,
    drawerOpen,
    drawerTab,
    editModel,
    isEdit,
    columns,
    rowSelection,
    pageTitle: computed(() => options.pageTitle()),
    testIdPrefix: options.testIdPrefix,
    mode: options.mode,
    desLabel: computed(() => options.desLabel?.() || t('components.configFields.remark')),
    statusTag,
    targetLabel,
    load,
    openCreate,
    openEdit,
    submitDrawer,
    removeOne,
    batchField,
    batchRemove,
    sortValue,
    setSortDraft,
    sortDirty,
    saveSorts,
    parseUrlOpen,
    parseUrlValue,
    submitParseUrl,
    resetDrawer,
  }
}
