<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <div class="mac-manga__toolbar">
      <div class="mac-flex-wrap mac-manga__filters">
        <a-select
          v-model:value="filters.type"
          allow-clear
          :placeholder="$t('views.manga.category')"
          style="width: 120px"
          :options="typeOptions"
          data-testid="manga-filter-type"
        />
        <a-select
          v-model:value="filters.status"
          allow-clear
          :placeholder="$t('views.manga.auditStatus')"
          style="width: 120px"
          :options="statusOptions"
          data-testid="manga-filter-status"
        />
        <a-select
          v-model:value="filters.level"
          allow-clear
          :placeholder="$t('views.manga.recommend')"
          style="width: 120px"
          :options="MANGA_LEVEL_OPTIONS"
          data-testid="manga-filter-level"
        />
        <a-select
          v-model:value="filters.lock"
          allow-clear
          :placeholder="$t('views.manga.lock')"
          style="width: 120px"
          :options="lockOptions"
          data-testid="manga-filter-lock"
        />
        <a-select
          v-model:value="filters.pic"
          allow-clear
          :placeholder="$t('views.manga.cover')"
          style="width: 120px"
          :options="MANGA_PIC_OPTIONS"
          data-testid="manga-filter-pic"
        />
        <a-select
          v-model:value="filters.check"
          allow-clear
          :placeholder="$t('views.resource_check.filterCheck')"
          style="width: 140px"
          :options="rcCheckOptions"
          data-testid="manga-filter-check"
        />
        <a-input
          v-model:value="filters.wd"
          allow-clear
          :placeholder="$t('views.manga.searchName')"
          style="width: 220px"
          data-testid="manga-search-input"
          @press-enter="search"
        />
        <a-button type="primary" data-testid="manga-search-btn" @click="search">{{ $t('views.common.search') }}</a-button>
      </div>

      <div class="mac-flex-wrap mac-manga__actions">
        <a-button v-if="isRecycle" data-testid="manga-back-btn" @click="goNormalList">{{ $t('views.manga.backList') }}</a-button>
        <a-button v-else data-testid="manga-recycle-btn" @click="goRecycle">{{ $t('views.manga.k2896bd') }}</a-button>
        <a-button type="primary" data-testid="manga-add-btn" @click="goCreate">
          <template #icon><PlusOutlined /></template>
          {{ $t('views.common.add') }}
        </a-button>
        <a-button
          v-if="isRecycle"
          data-testid="manga-restore-btn"
          :disabled="!selectedKeys.length"
          @click="batchRestore"
        >
          {{ $t('views.manga.kb96ea5') }}
        </a-button>
        <a-button
          danger
          data-testid="manga-batch-del-btn"
          :disabled="!selectedKeys.length"
          @click="batchRemove"
        >
          {{ isRecycle ? $t('views.manga.batch.k96d2b7') : $t('views.manga.deleteCheck') }}
        </a-button>
        <a-select
          v-if="!isRecycle"
          :placeholder="$t('views.manga.batchRecommend')"
          style="width: 140px"
          :disabled="!selectedKeys.length"
          :options="MANGA_LEVEL_OPTIONS"
          @change="(v: number) => batchLevel(v)"
        />
        <a-button v-if="!isRecycle" :disabled="!selectedKeys.length" @click="batchStatus('1')">{{ $t('views.manga.auditPass') }}</a-button>
        <a-button v-if="!isRecycle" :disabled="!selectedKeys.length" @click="batchStatus('0')">{{ $t('views.manga.cancelAudit') }}</a-button>

        <a-button
          v-if="!isRecycle"
          :disabled="!selectedKeys.length"
          data-testid="manga-rc-enable-btn"
          @click="rcEnable"
        >{{ $t('views.resource_check.enable') }}</a-button>
        <a-button
          v-if="!isRecycle"
          :disabled="!selectedKeys.length"
          data-testid="manga-rc-disable-btn"
          @click="rcDisable"
        >{{ $t('views.resource_check.disable') }}</a-button>
        <a-button
          v-if="!isRecycle"
          data-testid="manga-rc-log-btn"
          @click="rcOpenLogs()"
        >{{ $t('views.resource_check.logTitle') }}</a-button>
        <GenerateTagsButton v-if="!isRecycle" res="manga" :ids="selectedKeys" @done="load" />
        <a-button :loading="exporting" data-testid="manga-export-btn" @click="doExport">
          {{ $t('views.common.exportList') }}
        </a-button>
        <a-button :loading="importing" data-testid="manga-import-btn" @click="pickImportFile">
          {{ $t('views.common.importList') }}
        </a-button>
        <a-dropdown v-if="isRepeat">
          <a-button danger :loading="deduping" data-testid="manga-dedupe-btn">
            {{ $t('views.common.dedupeRepeats') }}
          </a-button>
          <template #overlay>
            <a-menu @click="onDedupeClick">
              <a-menu-item key="min" data-testid="manga-dedupe-min">{{ $t('views.common.dedupeKeepMin') }}</a-menu-item>
              <a-menu-item key="max" data-testid="manga-dedupe-max">{{ $t('views.common.dedupeKeepMax') }}</a-menu-item>
            </a-menu>
          </template>
        </a-dropdown>
        <input
          ref="importInputRef"
          type="file"
          accept=".csv,.txt,.xlsx"
          style="display: none"
          data-testid="manga-import-file"
          @change="onImportFileChange"
        />
      </div>
    </div>

    <a-alert
      v-if="variantHint"
      type="info"
      show-icon
      :message="variantHint"
      style="margin-bottom: 12px"
      data-testid="manga-variant-hint"
    />

    <a-table
      data-testid="manga-table"
      :columns="columns"
      :data-source="rows"
      :pagination="pagination"
      :row-selection="rowSelection"
      row-key="manga_id"
      size="small"
      :scroll="{ x: 1440 }"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'manga_name'">
          <div class="mac-list-page__name-cell">
            <span
              v-if="typeLabel(record.type_id)"
              class="mac-list-page__type-pill"
              :title="typeLabel(record.type_id)"
            >
              {{ typeLabel(record.type_id) }}
            </span>
            <span class="mac-list-page__name-text">{{ record.manga_name }}</span>
            <a-tag v-if="Number(record.manga_status) === 0" color="red">{{ $t('views.manga.unAudit') }}</a-tag>
            <a-tag v-if="Number(record.manga_lock) === 1" color="default">{{ $t('views.manga.lock') }}</a-tag>
          </div>
        </template>
        <template v-else-if="column.key === 'seo_ai_status'">
          <a-tag :color="seoColor(record.seo_ai_status)">{{ seoLabel(record.seo_ai_status) }}</a-tag>
        </template>
        <template v-else-if="column.key === 'manga_level'">
          <a-tag color="orange">{{ record.manga_level }}</a-tag>
        </template>
        <template v-else-if="column.key === 'manga_time'">
          {{ formatTime(record.manga_time) }}
        </template>
        <template v-else-if="column.key === 'check_status'">
          <ResourceCheckStatusCell
            :check-state="record.check_state"
            :check-reason="record.check_reason"
            :check-time="record.check_time"
            test-id="manga-rc-status"
            @open-logs="rcOpenLogs(Number(record.manga_id))"
          />
        </template>
        <template v-else-if="column.key === 'action'">
          <a-space size="small">
            <a @click="goEdit(asRow(record))">{{ $t('views.common.edit') }}</a>
            <a
              v-if="!isRecycle && Number(record.check_state) >= 2"
              data-testid="manga-rc-row-enable"
              @click="rcEnableOne(Number(record.manga_id))"
            >{{ $t('views.resource_check.btnEnable') }}</a>
            <a
              v-if="!isRecycle && Number(record.check_state) < 3"
              class="mac-manga__danger"
              data-testid="manga-rc-row-disable"
              @click="rcDisableOne(Number(record.manga_id))"
            >{{ $t('views.resource_check.btnDisable') }}</a>
            <a
              class="mac-manga__danger"
              data-testid="manga-del-link"
              @click="removeOne(asRow(record))"
            >
              {{ isRecycle ? $t('views.manga.batch.k96d2b7') : $t('views.common.delete') }}
            </a>
          </a-space>
        </template>
      </template>
    </a-table>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { noticeLookupForbidden } from '@/composables/lookupForbiddenNotice'
  import { computed, onMounted, reactive, ref, watch } from 'vue'
  import { useRoute, useRouter } from 'vue-router'
  import { Modal, message } from 'ant-design-vue'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import { PlusOutlined } from '@ant-design/icons-vue'
  import GenerateTagsButton from '@/components/contentBatch/GenerateTagsButton.vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import { useResourceCheckBatch } from '@/composables/useResourceCheckBatch'
  import ResourceCheckStatusCell from '@/components/resourceCheck/ResourceCheckStatusCell.vue'
  import { listTypeLabel } from '@/composables/useVodTypeOptions'
  import { mangaRouteBase, mangaTypeOptions } from './mangaForm'
  import { fetchTypeList, type TypeRow } from '@/api/type'
  import {
    MANGA_LEVEL_OPTIONS,
    MANGA_PIC_OPTIONS,
    deleteMangas,
    fetchMangaList,
    parseMacParam,
    patchMangaField,
    restoreMangas,
    type MangaRow,
  } from '@/api/manga'
  import { useI18n } from '@/hooks/useI18n'
  import { exportBit, useContentBulkIo, type ContentExportParams } from '@/composables/useContentBulkIo'

  const { t } = useI18n()

  defineOptions({ name: 'MangaIndexPage' })

  type EditableManga = MangaRow & {
    manga_status: number
    manga_level: number
    manga_lock: number
    manga_hits: number
    manga_score: number
  }

  const route = useRoute()
  const router = useRouter()

  function presetFromPath(fullPath: string): Record<string, string> {
    const out: Record<string, string> = {}
    if (fullPath.includes('lock-1')) out.lock = '1'
    if (fullPath.includes('status-0')) out.status = '0'
    if (fullPath.includes('repeat-1')) out.repeat = '1'
    if (fullPath.includes('url-1')) out.url = '1'
    if (fullPath.includes('points-1')) out.points = '1'
    if (fullPath.includes('recycle-1')) out.recycle = '1'
    return out
  }

  const routePreset = computed(() => {
    const fromMeta = parseMacParam(route.meta?.macParam as string | undefined)
    if (Object.keys(fromMeta).length) return fromMeta
    return presetFromPath(route.fullPath)
  })

  const isRecycle = computed(() => routePreset.value.recycle === '1')
  const isRepeat = computed(() => routePreset.value.repeat === '1')
  const isNoUrl = computed(() => routePreset.value.url === '1')
  const isPoints = computed(() => routePreset.value.points === '1')

  const pageTitle = computed(() => {
    const metaTitle = String(route.meta?.title || '')
    if (metaTitle) return metaTitle
    return t('views.manga.mangaManage')
  })

  const variantHint = computed(() => {
    const path = route.fullPath
    const preset = routePreset.value
    if (isRecycle.value || path.includes('recycle-1')) return t('views.manga.kca9cad')
    if (isRepeat.value || path.includes('repeat-1')) return t('views.manga.k5e9ea4')
    if (isNoUrl.value || path.includes('url-1')) return t('views.manga.k3172cc')
    if (isPoints.value || path.includes('points-1')) return t('views.manga.currentNeedPointsManga')
    if (preset.lock === '1' || path.includes('lock-1')) return t('views.manga.currentAlreadyLockManga')
    if (preset.status === '0' || path.includes('status-0')) return t('views.manga.currentUnAuditManga')
    return ''
  })

  const loading = ref(false)
  const rows = ref<EditableManga[]>([])
  const selectedKeys = ref<number[]>([])
  const {
    enableSelected: rcEnableSelected,
    disableSelected: rcDisableSelected,
    openLogs: rcOpenLogs,
    checkStateOptions,
  } = useResourceCheckBatch('manga')
  const rcCheckOptions = computed(() => checkStateOptions())
  async function rcEnable() {
    if (await rcEnableSelected([...selectedKeys.value])) await load()
  }
  async function rcDisable() {
    if (await rcDisableSelected([...selectedKeys.value])) await load()
  }
  async function rcEnableOne(id: number) {
    if (await rcEnableSelected([id])) await load()
  }
  async function rcDisableOne(id: number) {
    if (await rcDisableSelected([id])) await load()
  }

  const mangaTypes = ref<TypeRow[]>([])

  const typeOptions = computed(() =>
    mangaTypeOptions(mangaTypes.value).map((o) => ({ label: o.label, value: String(o.value) })),
  )

  function typeLabel(typeId: number | string | undefined) {
    return listTypeLabel(typeOptions.value, typeId)
  }
  const statusOptions = computed(() => [
    { label: t('views.manga.alreadyAudit'), value: '1' },
    { label: t('views.manga.unAudit'), value: '0' },
  ])
  const lockOptions = computed(() => [
    { label: t('views.manga.unlock'), value: '0' },
    { label: t('views.manga.lock'), value: '1' },
  ])

  const filters = reactive({
    type: undefined as string | undefined,
    status: undefined as string | undefined,
    level: undefined as string | undefined,
    lock: undefined as string | undefined,
    pic: undefined as string | undefined,
    check: undefined as string | undefined,
    wd: '',
  })

  const pager = reactive({
    page: 1,
    limit: 20,
    total: 0,
  })

  const columns = computed(() => [
    { title: 'ID', dataIndex: 'manga_id', key: 'manga_id', width: 72 },
    { title: t('views.common.name'), key: 'manga_name', width: 260 },
    { title: 'AI SEO', key: 'seo_ai_status', width: 100 },
    { title: t('views.manga.popularity'), dataIndex: 'manga_hits', key: 'manga_hits', width: 80 },
    { title: t('views.manga.k108db1'), dataIndex: 'manga_score', key: 'manga_score', width: 72 },
    { title: t('views.manga.recommend'), key: 'manga_level', width: 72 },
    { title: t('views.manga.author'), dataIndex: 'manga_author', key: 'manga_author', width: 100 },
    { title: t('views.manga.updateTime'), key: 'manga_time', width: 160 },
    { title: t('views.resource_check.col_status'), key: 'check_status', width: 220 },
    { title: t('views.common.action'), key: 'action', width: 200, fixed: 'right' as const },
  ])

  const pagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.limit,
    total: pager.total,
    showSizeChanger: true,
    showTotal: (total) => t('views.manga.totalCount', { count: total }),
  }))

  const rowSelection = computed(() => ({
    selectedRowKeys: selectedKeys.value,
    onChange: (keys: (string | number)[]) => {
      selectedKeys.value = keys.map((k) => Number(k))
    },
  }))

  function applyRoutePreset() {
    const preset = routePreset.value
    filters.status = preset.status ?? filters.status
    filters.lock = preset.lock ?? filters.lock
    filters.level = preset.level ?? filters.level
    filters.pic = preset.pic ?? filters.pic
    filters.type = preset.type ?? filters.type
    filters.wd = preset.wd ?? filters.wd
  }

  function seoLabel(status?: number) {
    if (status === 1) return t('views.manga.kf73d61')
    if (status === 2) return t('views.manga.k2981d4')
    return t('views.manga.kb09ed4')
  }

  function seoColor(status?: number) {
    if (status === 1) return 'green'
    if (status === 2) return 'orange'
    return 'default'
  }

  function formatTime(ts?: number) {
    if (!ts) return '-'
    const d = new Date(ts * 1000)
    const pad = (n: number) => String(n).padStart(2, '0')
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}`
  }

  function normalizeRow(row: MangaRow): EditableManga {
    return {
      ...row,
      manga_name: String(row.manga_name || ''),
      manga_status: Number(row.manga_status ?? 1),
      manga_level: Number(row.manga_level ?? 0),
      manga_lock: Number(row.manga_lock ?? 0),
      manga_hits: Number(row.manga_hits ?? 0),
      manga_score: Number(row.manga_score ?? 0),
    }
  }

  /** 表格插槽给出的 record 是宽松类型，这里收敛成行类型 */
  const asRow = (record: unknown) => record as MangaRow

  /** 批量导入导出与去重（`admin-bulk-io`） */
  const { exporting, importing, deduping, exportList, importFile, dedupeRepeats } = useContentBulkIo('manga', load)

  const importInputRef = ref<HTMLInputElement | null>(null)

  function exportParams(): ContentExportParams<'manga'> {
    const preset = routePreset.value
    const num = (v: unknown) => {
      const n = Number(v)
      return Number.isFinite(n) && n > 0 ? n : undefined
    }
    return {
      type_id: num(filters.type),
      status: exportBit(filters.status ?? preset.status),
      level: num(filters.level ?? preset.level),
      wd: filters.wd.trim() || undefined,
      recycle: isRecycle.value ? 1 : undefined,
    }
  }

  function doExport() {
    exportList(exportParams(), 'xlsx')
  }

  function pickImportFile() {
    importInputRef.value?.click()
  }

  async function onImportFileChange(event: Event) {
    const input = event.target as HTMLInputElement
    const file = input.files?.[0]
    input.value = ''
    if (!file) return
    await importFile(file)
  }

  function onDedupeClick({ key }: { key: string | number }) {
    dedupeRepeats(key === 'max' ? 'max' : 'min')
  }

  async function load() {
    loading.value = true
    try {
      const preset = routePreset.value
      const data = await fetchMangaList({
        page: pager.page,
        limit: pager.limit,
        wd: filters.wd.trim(),
        type: filters.type,
        status: filters.status ?? preset.status,
        level: filters.level ?? preset.level,
        lock: filters.lock ?? preset.lock,
        pic: filters.pic ?? preset.pic,
        recycle: preset.recycle,
        repeat: preset.repeat,
        url: preset.url,
        points: preset.points,
        check: filters.check,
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

  function goRecycle() {
    router.push(`${mangaRouteBase(route.meta?.moduleKey)}/manga/data/recycle-1`)
  }

  function goNormalList() {
    router.push(`${mangaRouteBase(route.meta?.moduleKey)}/manga/data`)
  }

  function goCreate() {
    router.push(`${mangaRouteBase(route.meta?.moduleKey)}/manga/info`)
  }

  function goEdit(record: MangaRow) {
    router.push({
      path: `${mangaRouteBase(route.meta?.moduleKey)}/manga/info`,
      query: { id: String(record.manga_id) },
    })
  }

  async function loadMangaTypes() {
    try {
      const data = await fetchTypeList()
      mangaTypes.value = data.list || []
    } catch (e) {
      noticeLookupForbidden(e)
      mangaTypes.value = []
    }
  }

  function batchRemove() {
    const ids = [...selectedKeys.value]
    if (!ids.length) return
    Modal.confirm({
      title: isRecycle.value ? t('views.manga.k97fbe6') : t('views.manga.confirmDeleteSelectedManga'),
      okType: 'danger',
      onOk: async () => {
        await deleteMangas(ids, isRecycle.value)
        message.success(isRecycle.value ? t('views.manga.k696c6b') : t('views.manga.k8d6e3b'))
        await load()
      },
    })
  }

  function removeOne(record: MangaRow) {
    Modal.confirm({
      title: t('views.manga.confirmDeleteOne', { action: isRecycle.value ? t('views.manga.batch.k96d2b7') : t('views.common.delete'), name: record.manga_name }),
      okType: 'danger',
      onOk: async () => {
        await deleteMangas([record.manga_id], isRecycle.value)
        message.success(isRecycle.value ? t('views.manga.k696c6b') : t('views.manga.k8d6e3b'))
        await load()
      },
    })
  }

  async function batchRestore() {
    const ids = [...selectedKeys.value]
    if (!ids.length) return
    try {
      await restoreMangas(ids)
      message.success(t('views.manga.k7de8a0'))
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.manga.k2e827d'))
    }
  }

  async function batchLevel(level: number) {
    const ids = [...selectedKeys.value]
    if (!ids.length) return
    try {
      await patchMangaField(ids, 'manga_level', level)
      message.success(t('views.manga.kbfa19f'))
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
    }
  }

  async function batchStatus(status: '0' | '1') {
    const ids = [...selectedKeys.value]
    if (!ids.length) return
    try {
      await patchMangaField(ids, 'manga_status', status)
      message.success(status === '1' ? t('views.manga.alreadyAudit') : t('views.manga.alreadyCancelAudit'))
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
    }
  }

  watch(
    () => route.fullPath,
    () => {
      applyRoutePreset()
      pager.page = 1
      load()
    },
  )

  onMounted(() => {
    applyRoutePreset()
    loadMangaTypes()
    load()
  })
</script>

<style lang="less" scoped>
  .mac-manga__toolbar {
    display: flex;
    flex-direction: column;
    gap: 12px;
    margin-bottom: 12px;
  }

  .mac-manga__danger {
    color: #ff4d4f;
  }
</style>
