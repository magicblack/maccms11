<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <div class="mac-vod__toolbar">
      <div class="mac-flex-wrap mac-vod__filters">
        <a-select
          v-model:value="filters.type"
          allow-clear
          :placeholder="$t('views.vod.category')"
          style="width: 120px"
          :options="typeOptions"
          data-testid="vod-filter-type"
        />
        <a-select
          v-model:value="filters.status"
          allow-clear
          :placeholder="$t('views.vod.auditStatus')"
          style="width: 120px"
          :options="VOD_STATUS_OPTIONS"
          :disabled="metaLocked.status"
          data-testid="vod-filter-status"
        />
        <a-select
          v-model:value="filters.level"
          allow-clear
          :placeholder="$t('views.vod.recommend')"
          style="width: 120px"
          :options="VOD_LEVEL_OPTIONS"
          data-testid="vod-filter-level"
        />
        <a-select
          v-model:value="filters.lock"
          allow-clear
          :placeholder="$t('views.vod.lock')"
          style="width: 120px"
          :options="VOD_LOCK_OPTIONS"
          :disabled="metaLocked.lock"
          data-testid="vod-filter-lock"
        />
        <a-select
          v-model:value="filters.pic"
          allow-clear
          :placeholder="$t('views.vod.cover')"
          style="width: 120px"
          :options="VOD_PIC_OPTIONS"
          data-testid="vod-filter-pic"
        />
        <a-select
          v-model:value="filters.order"
          allow-clear
          :placeholder="$t('views.common.sort')"
          style="width: 120px"
          :options="VOD_ORDER_OPTIONS"
          data-testid="vod-filter-order"
        />
        <a-select
          v-model:value="filters.role"
          allow-clear
          :placeholder="$t('views.vod.roleFilter')"
          style="width: 120px"
          :options="VOD_ROLE_OPTIONS"
          data-testid="vod-filter-role"
        />
        <a-select
          v-model:value="filters.check"
          allow-clear
          :placeholder="$t('views.resource_check.filterCheck')"
          style="width: 140px"
          :options="rcCheckOptions"
          data-testid="vod-filter-check"
        />
        <a-select
          v-model:value="filters.player"
          allow-clear
          :placeholder="$t('views.vod.player')"
          style="width: 140px"
          :options="playerOptions"
          data-testid="vod-filter-player"
        />
        <a-input
          v-model:value="filters.wd"
          allow-clear
          :placeholder="$t('views.vod.kb24b95')"
          style="width: 220px"
          data-testid="vod-search-input"
          @press-enter="search"
        />
        <a-button type="primary" data-testid="vod-search-btn" @click="search">{{ $t('views.common.search') }}</a-button>
      </div>

      <div class="mac-flex-wrap mac-vod__actions">
        <a-button v-if="isRecycle" data-testid="vod-back-btn" @click="goNormalList">{{ $t('views.vod.backList') }}</a-button>
        <a-button v-else data-testid="vod-recycle-btn" @click="goRecycle">{{ $t('views.vod.k2896bd') }}</a-button>
        <ImageLocalizeButton :mid="1" testid-prefix="vod" />
        <a-button type="primary" data-testid="vod-add-btn" @click="goCreate">
          <template #icon><PlusOutlined /></template>
          {{ $t('views.common.add') }}
        </a-button>
        <a-button
          v-if="isRecycle"
          data-testid="vod-restore-btn"
          :disabled="!selectedKeys.length"
          @click="batchRestore"
        >
          {{ $t('views.vod.kb96ea5') }}
        </a-button>
        <a-button
          danger
          data-testid="vod-batch-del-btn"
          :disabled="!selectedKeys.length"
          @click="batchRemove"
        >
          {{ isRecycle ? $t('views.vod.batch.k96d2b7') : $t('views.vod.deleteCheck') }}
        </a-button>
        <a-select
          v-if="!isRecycle"
          :placeholder="$t('views.vod.batchRecommend')"
          style="width: 140px"
          :disabled="!selectedKeys.length"
          :options="VOD_LEVEL_OPTIONS"
          @change="(v: number) => batchLevel(v)"
        />
        <a-button v-if="!isRecycle" :disabled="!selectedKeys.length" @click="batchStatus('1')">{{ $t('views.vod.auditPass') }}</a-button>
        <a-button v-if="!isRecycle" :disabled="!selectedKeys.length" @click="batchStatus('0')">{{ $t('views.vod.cancelAudit') }}</a-button>

        <a-button
          v-if="!isRecycle"
          :disabled="!selectedKeys.length"
          data-testid="vod-rc-enable-btn"
          @click="rcEnable"
        >{{ $t('views.resource_check.enable') }}</a-button>
        <a-button
          v-if="!isRecycle"
          :disabled="!selectedKeys.length"
          data-testid="vod-rc-disable-btn"
          @click="rcDisable"
        >{{ $t('views.resource_check.disable') }}</a-button>
        <a-button
          v-if="!isRecycle"
          data-testid="vod-rc-log-btn"
          @click="rcOpenLogs()"
        >{{ $t('views.resource_check.logTitle') }}</a-button>
        <GenerateTagsButton v-if="!isRecycle" res="vod" :ids="selectedKeys" @done="load" />
        <template v-if="!isRecycle">
          <a-tooltip :title="$t('views.vod.aiSeoList.skipHint')">
            <a-checkbox v-model:checked="seoSkipExisting" data-testid="vod-seo-skip">{{ $t('views.vod.aiSeoList.skipLabel') }}</a-checkbox>
          </a-tooltip>
          <a-button :disabled="!selectedKeys.length" data-testid="vod-seo-batch-btn" @click="seoBatch">
            {{ $t('views.vod.aiSeoList.batchBtn') }}
          </a-button>
          <a-button :disabled="!selectedKeys.length" :loading="makeSubmitting" data-testid="vod-make-btn" @click="makePages">
            {{ $t('views.make.opt.generatePage') }}
          </a-button>
        </template>
        <a-dropdown v-if="!isRecycle" :disabled="!selectedKeys.length">
          <a-button :disabled="!selectedKeys.length" data-testid="vod-row-field-menu">
            {{ $t('components.rowFields.menu') }} <DownOutlined />
          </a-button>
          <template #overlay>
            <a-menu @click="onRowFieldMenu">
              <a-menu-item v-for="k in VOD_ROW_FIELDS" :key="k" :data-testid="`vod-row-field-${k}`">
                {{ $t(`components.rowFields.${k}`) }}
              </a-menu-item>
            </a-menu>
          </template>
        </a-dropdown>
        <RowFieldModal
          v-model:open="rowFieldOpen"
          :kind="rowFieldKind"
          :title="rowFieldTitle"
          :type-options="typeOptions"
          :status-options="vodRowStatusOptions"
          :on-submit="submitRowField"
        />
        <a-button
          v-if="!isRecycle"
          data-testid="vod-batch-player-btn"
          @click="batchPlayerOpen = true"
        >
          {{ $t('views.vod.k5bf558') }}
        </a-button>
        <a-button :loading="exporting" data-testid="vod-export-btn" @click="doExport">
          {{ $t('views.common.exportList') }}
        </a-button>
        <a-button :loading="importing" data-testid="vod-import-btn" @click="pickImportFile">
          {{ $t('views.common.importList') }}
        </a-button>
        <a-dropdown v-if="isRepeat">
          <a-button danger :loading="deduping" data-testid="vod-dedupe-btn">
            {{ $t('views.common.dedupeRepeats') }}
          </a-button>
          <template #overlay>
            <a-menu @click="onDedupeClick">
              <a-menu-item key="min" data-testid="vod-dedupe-min">{{ $t('views.common.dedupeKeepMin') }}</a-menu-item>
              <a-menu-item key="max" data-testid="vod-dedupe-max">{{ $t('views.common.dedupeKeepMax') }}</a-menu-item>
            </a-menu>
          </template>
        </a-dropdown>
        <input
          ref="importInputRef"
          type="file"
          accept=".csv,.txt,.xlsx"
          style="display: none"
          data-testid="vod-import-file"
          @change="onImportFileChange"
        />
      </div>
    </div>

    <BatchPlayerReplaceDialog v-model:open="batchPlayerOpen" />

    <a-modal
      :open="seoBatchState.running.value"
      :title="$t('views.vod.aiSeoList.progressTitle')"
      :closable="false"
      :mask-closable="false"
      :footer="null"
      data-testid="vod-seo-batch-modal"
    >
      <div data-testid="vod-seo-batch-line">{{ seoProgressLine }}</div>
      <a-progress :percent="seoProgressPct" status="active" />
      <div class="mac-vod__seo-sub" data-testid="vod-seo-batch-sub">
        {{ $t('views.vod.aiSeoList.progressSub', { ok: seoStats.ok, fail: seoStats.fail, skip: seoStats.skip }) }}
      </div>
      <div class="mac-vod__seo-cancel">
        <a-button data-testid="vod-seo-batch-cancel" @click="seoBatchState.cancel()">{{ $t('views.vod.aiSeoList.cancel') }}</a-button>
      </div>
    </a-modal>

    <a-alert
      v-if="variantHint"
      type="info"
      show-icon
      :message="variantHint"
      style="margin-bottom: 12px"
      data-testid="vod-variant-hint"
    />

    <a-table
      data-testid="vod-table"
      :columns="columns"
      :data-source="rows"
      :pagination="pagination"
      :row-selection="rowSelection"
      row-key="vod_id"
      size="small"
      :scroll="{ x: 1540 }"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'vod_name'">
          <div class="mac-list-page__name-cell">
            <span
              v-if="typeLabel(record.type_id)"
              class="mac-list-page__type-pill"
              :title="typeLabel(record.type_id)"
            >
              {{ typeLabel(record.type_id) }}
            </span>
            <span class="mac-list-page__name-text">{{ record.vod_name }}</span>
            <a-tag
              v-if="Number(record.vod_status) !== 1"
              :color="vodStatusColor(record.vod_status)"
            >
              {{ vodStatusLabel(record.vod_status) }}
            </a-tag>
            <a-tag v-if="Number(record.vod_lock) === 1" color="default">{{ $t('views.vod.lock') }}</a-tag>
            <a-tag v-if="Number(record.vod_role) === 1" color="blue">{{ $t('views.vod.role') }}</a-tag>
          </div>
        </template>
        <template v-else-if="column.key === 'seo_ai_status'">
          <a-tag :color="seoColor(record.seo_ai_status)">{{ seoLabel(record.seo_ai_status) }}</a-tag>
        </template>
        <template v-else-if="column.key === 'vod_level'">
          <a-tag color="orange">{{ record.vod_level }}</a-tag>
        </template>
        <template v-else-if="column.key === 'vod_time'">
          {{ formatTime(record.vod_time) }}
        </template>
        <template v-else-if="column.key === 'check_status'">
          <ResourceCheckStatusCell
            :check-state="record.check_state"
            :check-reason="record.check_reason"
            :check-time="record.check_time"
            test-id="vod-rc-status"
            @open-logs="rcOpenLogs(Number(record.vod_id))"
          />
        </template>
        <template v-else-if="column.key === 'action'">
          <a-space size="small">
            <a v-if="!isRecycle" data-testid="vod-seo-link" @click="seoOne(record as EditableVod)">AI SEO</a>
            <a @click="goEdit(record as EditableVod)">{{ $t('views.common.edit') }}</a>
            <a
              v-if="!isRecycle && Number(record.check_state) >= 2"
              data-testid="vod-rc-row-enable"
              @click="rcEnableOne(Number(record.vod_id))"
            >{{ $t('views.resource_check.btnEnable') }}</a>
            <a
              v-if="!isRecycle && Number(record.check_state) < 3"
              class="mac-vod__danger"
              data-testid="vod-rc-row-disable"
              @click="rcDisableOne(Number(record.vod_id))"
            >{{ $t('views.resource_check.btnDisable') }}</a>
            <a
              class="mac-vod__danger"
              data-testid="vod-del-link"
              @click="removeOne(record as EditableVod)"
            >
              {{ isRecycle ? $t('views.vod.batch.k96d2b7') : $t('views.common.delete') }}
            </a>
          </a-space>
        </template>
      </template>
    </a-table>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref, watch } from 'vue'
  import { useRoute, useRouter } from 'vue-router'
  import { Modal, message } from 'ant-design-vue'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import { DownOutlined, PlusOutlined } from '@ant-design/icons-vue'
  import GenerateTagsButton from '@/components/contentBatch/GenerateTagsButton.vue'
  import RowFieldModal, { type RowFieldKind, type RowFieldPayload } from '@/components/rowFields/RowFieldModal.vue'
  import { useRowField } from '@/components/rowFields/useRowField'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import { useResourceCheckBatch } from '@/composables/useResourceCheckBatch'
  import ResourceCheckStatusCell from '@/components/resourceCheck/ResourceCheckStatusCell.vue'
  import ImageLocalizeButton from '@/components/imageLocalize/ImageLocalizeButton.vue'
  import BatchPlayerReplaceDialog from '@/components/data/BatchPlayerReplaceDialog.vue'
  import { vodRouteBase } from './vodForm'
  import { useVodTypeOptions } from '@/composables/useVodTypeOptions'
  import { exportVodStatus, useContentBulkIo, type ContentExportParams } from '@/composables/useContentBulkIo'
  import { parseMacParam } from '@/utils/macParam'
  import {
    VOD_LEVEL_OPTIONS,
    VOD_LOCK_OPTIONS,
    VOD_ORDER_OPTIONS,
    VOD_PIC_OPTIONS,
    VOD_ROLE_OPTIONS,
    VOD_STATUS_OPTIONS,
    deleteVods,
    fetchVodList,
    generateVodSeo,
    patchVodField,
    restoreVods,
    vodStatusColor,
    vodStatusLabel,
    type VodRow,
  } from '@/api/vod'
  import { fetchVodConfigList } from '@/api/vodConfig'
  import { taskIdOf, waitContentAiTask } from '@/api/aiContentTask'
  import { createWarmTask } from '@/api/pageCache'
  import { ApiError } from '@/adapters/http/types'
  import { useAiSeoBatch } from '@/composables/useAiSeoBatch'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'VodIndexPage' })

  type EditableVod = VodRow & {
    vod_status: number
    vod_level: number
    vod_lock: number
    vod_hits: number
    vod_score: number
  }

  const route = useRoute()
  const router = useRouter()

  function presetFromPath(fullPath: string): Record<string, string> {
    const out: Record<string, string> = {}
    if (fullPath.includes('lock-1')) out.lock = '1'
    if (fullPath.includes('status-0')) out.status = '0'
    if (fullPath.includes('status-2')) out.status = '2'
    if (fullPath.includes('status-3')) out.status = '3'
    if (fullPath.includes('status-4')) out.status = '4'
    if (fullPath.includes('repeat-1')) out.repeat = '1'
    if (fullPath.includes('url-1')) out.url = '1'
    if (fullPath.includes('points-1')) out.points = '1'
    if (fullPath.includes('plot-1')) out.plot = '1'
    if (fullPath.includes('recycle-1')) out.recycle = '1'
    return out
  }

  const routePreset = computed(() => {
    const fromMeta = parseMacParam(route.meta?.macParam as string | undefined)
    if (Object.keys(fromMeta).length) return fromMeta
    return presetFromPath(route.fullPath)
  })

  const metaLocked = computed(() => ({
    status: routePreset.value.status != null,
    lock: routePreset.value.lock != null,
  }))

  const isRecycle = computed(() => routePreset.value.recycle === '1')
  const isRepeat = computed(() => routePreset.value.repeat === '1')
  const isNoUrl = computed(() => routePreset.value.url === '1')
  const isPoints = computed(() => routePreset.value.points === '1')
  const isPlot = computed(() => routePreset.value.plot === '1')

  const pageTitle = computed(() => {
    const metaTitle = String(route.meta?.title || '')
    if (metaTitle) return metaTitle
    return t('views.vod.videoManage')
  })

  const variantHint = computed(() => {
    const path = route.fullPath
    const preset = routePreset.value
    if (isRecycle.value || path.includes('recycle-1')) return t('views.vod.kca9cad')
    if (isRepeat.value || path.includes('repeat-1')) return t('views.vod.kf782ec')
    if (isNoUrl.value || path.includes('url-1')) return t('views.vod.k12ce1b')
    if (isPoints.value || path.includes('points-1')) return t('views.vod.currentNeedPointsVideo')
    if (isPlot.value || path.includes('plot-1')) return t('views.vod.k645431')
    if (preset.lock === '1' || path.includes('lock-1')) return t('views.vod.currentAlreadyLockVideo')
    if (preset.status === '0' || path.includes('status-0')) return t('views.vod.currentUnAuditVideo')
    if (preset.status === '2' || path.includes('status-2')) return t('views.vod.currentAlreadyRejectVideo')
    if (preset.status === '3' || path.includes('status-3')) return t('views.vod.currentDraftVideo')
    if (preset.status === '4' || path.includes('status-4')) return t('views.vod.k4032d6')
    return ''
  })

  const loading = ref(false)
  const rows = ref<EditableVod[]>([])
  const selectedKeys = ref<number[]>([])
  const {
    enableSelected: rcEnableSelected,
    disableSelected: rcDisableSelected,
    openLogs: rcOpenLogs,
    checkStateOptions,
  } = useResourceCheckBatch('vod')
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
  const batchPlayerOpen = ref(false)

  const { typeOptions, resolveTypeLabel } = useVodTypeOptions()

  /** 无分类时返回空串（不展示占位 pill） */
  function typeLabel(typeId: number | string | undefined): string {
    const label = resolveTypeLabel(typeId)
    return label === '—' ? '' : label
  }

  const filters = reactive({
    type: undefined as string | undefined,
    status: undefined as string | undefined,
    level: undefined as string | undefined,
    lock: undefined as string | undefined,
    pic: undefined as string | undefined,
    order: undefined as string | undefined,
    role: undefined as string | undefined,
    check: undefined as string | undefined,
    player: undefined as string | undefined,
    wd: '',
  })

  const playerOptions = ref<{ label: string; value: string }[]>([])
  async function loadPlayerOptions() {
    try {
      const { list } = await fetchVodConfigList('vodplayer')
      playerOptions.value = list.map((row) => ({ label: `${row.show || row.from} (${row.from})`, value: String(row.from) }))
    } catch {
      playerOptions.value = []
    }
  }

  const pager = reactive({ page: 1, limit: 20, total: 0 })

  const columns = computed(() => [
    { title: 'ID', dataIndex: 'vod_id', key: 'vod_id', width: 72 },
    { title: t('views.common.name'), key: 'vod_name', width: 280 },
    { title: 'AI SEO', key: 'seo_ai_status', width: 100 },
    { title: t('views.vod.popularity'), dataIndex: 'vod_hits', key: 'vod_hits', width: 80 },
    { title: t('views.vod.k108db1'), dataIndex: 'vod_score', key: 'vod_score', width: 72 },
    { title: t('views.vod.recommend'), key: 'vod_level', width: 72 },
    // ：列表契约无演员字段，空列已移除；详情/搜索仍用 vod_actor
    { title: t('views.vod.updateTime'), key: 'vod_time', width: 160 },
    { title: t('views.resource_check.col_status'), key: 'check_status', width: 220 },
    { title: t('views.common.action'), key: 'action', width: 200, fixed: 'right' as const },
  ])

  const pagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.limit,
    total: pager.total,
    showSizeChanger: true,
    showTotal: (total) => t('views.vod.totalCount', { count: total }),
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
    if (status === 1) return t('views.vod.kf73d61')
    if (status === 2) return t('views.vod.k2981d4')
    return t('views.vod.kb09ed4')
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

  function normalizeRow(row: VodRow): EditableVod {
    return {
      ...row,
      vod_name: String(row.vod_name || ''),
      vod_status: Number(row.vod_status ?? 1),
      vod_level: Number(row.vod_level ?? 0),
      vod_lock: Number(row.vod_lock ?? 0),
      vod_hits: Number(row.vod_hits ?? 0),
      vod_score: Number(row.vod_score ?? 0),
    }
  }

  /**
   * 批量导入导出与去重（`admin-bulk-io`）。导出维度只支持 type_id/level/status/wd/recycle，
   * 列表页的 lock/pic/order/role/points/plot 等预设维度不在导出参数里，不做假映射。
   */
  const {
    exporting,
    importing,
    deduping,
    exportList,
    importFile,
    dedupeRepeats,
  } = useContentBulkIo('vod', load)

  const importInputRef = ref<HTMLInputElement | null>(null)

  function exportParams(): ContentExportParams<'vod'> {
    const preset = routePreset.value
    const num = (v: unknown) => {
      const n = Number(v)
      return Number.isFinite(n) && n > 0 ? n : undefined
    }
    return {
      type_id: num(filters.type),
      status: exportVodStatus(filters.status ?? preset.status),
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
      const data = await fetchVodList({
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
        role: filters.role,
        points: preset.points,
        plot: preset.plot,
        order: filters.order,
        check: filters.check,
        player: filters.player,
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
    router.push(`${vodRouteBase(route.meta?.moduleKey)}/vod/data/recycle-1`)
  }

  function goNormalList() {
    router.push(`${vodRouteBase(route.meta?.moduleKey)}/vod/data`)
  }

  function goCreate() {
    router.push(`${vodRouteBase(route.meta?.moduleKey)}/vod/info`)
  }

  function goEdit(record: EditableVod) {
    router.push({
      path: `${vodRouteBase(route.meta?.moduleKey)}/vod/info`,
      query: { id: String(record.vod_id) },
    })
  }

  function batchRemove() {
    const ids = [...selectedKeys.value]
    if (!ids.length) return
    Modal.confirm({
      title: isRecycle.value ? t('views.vod.kdbeb9d') : t('views.vod.confirmDeleteSelectedVideo'),
      okType: 'danger',
      onOk: async () => {
        await deleteVods(ids, isRecycle.value)
        message.success(isRecycle.value ? t('views.vod.k696c6b') : t('views.vod.k8d6e3b'))
        await load()
      },
    })
  }

  function removeOne(record: EditableVod) {
    Modal.confirm({
      title: t('views.vod.confirmDeleteOne', { action: isRecycle.value ? t('views.vod.batch.k96d2b7') : t('views.common.delete'), name: record.vod_name }),
      okType: 'danger',
      onOk: async () => {
        await deleteVods([record.vod_id], isRecycle.value)
        message.success(isRecycle.value ? t('views.vod.k696c6b') : t('views.vod.k8d6e3b'))
        await load()
      },
    })
  }

  async function batchRestore() {
    const ids = [...selectedKeys.value]
    if (!ids.length) return
    try {
      await restoreVods(ids)
      message.success(t('views.vod.k7de8a0'))
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.vod.k2e827d'))
    }
  }

  async function batchLevel(level: number) {
    const ids = [...selectedKeys.value]
    if (!ids.length) return
    try {
      await patchVodField(ids, 'vod_level', level)
      message.success(t('views.vod.kbfa19f'))
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
    }
  }

  // ：勾选行快捷修改（v10 `Vod.php` field() + `public/select_vod_status.html`）
  const VOD_ROW_FIELDS: RowFieldKind[] = ['type', 'hits', 'lock', 'copyright', 'status']
  const VOD_ROW_COLUMN = {
    type: 'type_id',
    hits: 'vod_hits',
    lock: 'vod_lock',
    copyright: 'vod_copyright',
    level: 'vod_level',
    status: 'vod_status',
  } as const
  const { rowFieldOpen, rowFieldKind, rowFieldTitle, onRowFieldMenu } = useRowField('hits')
  const vodRowStatusOptions = computed(() =>
    (['statusUnaudited', 'statusAudited', 'statusRejected', 'statusDraft', 'statusScheduled'] as const).map((k, value) => ({
      label: t(`components.rowFields.${k}`),
      value,
    })),
  )
  async function submitRowField(p: RowFieldPayload) {
    await patchVodField([...selectedKeys.value], VOD_ROW_COLUMN[rowFieldKind.value], p.value, p.range, {
      remark: p.remark,
      publishedAt: p.publishedAt,
    })
    await load()
  }

  async function batchStatus(status: '0' | '1') {
    const ids = [...selectedKeys.value]
    if (!ids.length) return
    try {
      await patchVodField(ids, 'vod_status', status)
      message.success(status === '1' ? t('views.vod.alreadyAudit') : t('views.vod.alreadyCancelAudit'))
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
    }
  }

  /**
   * ：逐行「AI SEO」与批量（v10 `vod/aiSeoGenerate` + `ai_seo_list.js`）。v11 生成可能入队，等任务结束再算成败，
   * 失败如实计数（同影片编辑页）；全部结束后刷新列表，「AI SEO」列显示最新状态。
   */
  async function runSeo(id: number, signal?: AbortSignal) {
    const result = await generateVodSeo(id)
    const taskId = taskIdOf(result)
    const task = taskId ? await waitContentAiTask(taskId, { signal }) : null
    if (task?.state === 'failed') {
      throw new Error(String(task.error || t('views.vod.aiSeoFailed')))
    }
  }

  const seoSkipExisting = ref(false)
  const seoBatchState = useAiSeoBatch((id, signal) => runSeo(id, signal))
  const seoStats = seoBatchState.stats
  const seoProgressPct = computed(() => (seoStats.total > 0 ? Math.min(100, Math.round((seoStats.completed / seoStats.total) * 100)) : 100))
  const seoProgressLine = computed(() =>
    t('views.vod.aiSeoList.progressLine', { current: seoStats.completed, total: seoStats.total, pct: seoProgressPct.value }),
  )

  async function seoOne(record: EditableVod) {
    const hide = message.loading('AI SEO…', 0)
    try {
      await runSeo(Number(record.vod_id))
      message.success(t('views.vod.aiSeoList.rowOk'))
    } catch (e) {
      const reason = e instanceof Error ? e.message : ''
      message.error(reason === 'content_ai_task_timeout' ? t('views.vod.aiTaskTimeout') : reason || t('views.vod.aiSeoFailed'))
    } finally {
      hide()
      await load()
    }
  }

  async function seoBatch() {
    const picked = new Set(selectedKeys.value.map(Number))
    const items = rows.value.filter((r) => picked.has(Number(r.vod_id))).map((r) => ({ id: Number(r.vod_id), seoStatus: r.seo_ai_status }))
    if (!items.length) {
      message.warning(t('views.vod.aiSeoList.noSelection'))
      return
    }
    const done = await seoBatchState.start(items, seoSkipExisting.value)
    const vars = { total: done.total, completed: done.completed, ok: done.ok, fail: done.fail, skip: done.skip }
    if (done.cancelled) {
      message.warning(t('views.vod.aiSeoList.summaryCancelled', vars))
    } else if (done.fail > 0) {
      message.warning(t('views.vod.aiSeoList.summary', vars))
    } else {
      message.success(t('views.vod.aiSeoList.summary', vars))
    }
    await load()
  }

  /** ：批量「生成页面」= v10 `make/make?ac=info&tab=vod&ids=…`，v11 为只预热这些影片详情页的预热任务。 */
  const makeSubmitting = ref(false)
  async function makePages() {
    const ids = selectedKeys.value.map(Number).filter((id) => id > 0)
    if (!ids.length) {
      message.warning(t('views.make.opt.selectFirst'))
      return
    }
    makeSubmitting.value = true
    try {
      await createWarmTask({ page_types: ['vod'], type_ids: ids, force_refresh: true })
      message.success(t('views.make.opt.alreadySubmit'))
    } catch (e) {
      if (e instanceof ApiError && e.error === 'static_disabled') {
        message.warning(t('views.make.opt.staticDisabled'))
      } else if (e instanceof ApiError && e.error === 'static_warm_already_running') {
        message.warning(t('views.make.opt.warmRunning'))
      } else {
        message.error(e instanceof Error ? e.message : t('views.make.opt.submitFailed'))
      }
    } finally {
      makeSubmitting.value = false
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
    loadPlayerOptions()
    load()
  })
</script>

<style lang="less" scoped>
  .mac-vod__toolbar {
    display: flex;
    flex-direction: column;
    gap: 12px;
    margin-bottom: 12px;
  }

  .mac-vod__danger {
    color: #ff4d4f;
  }

  .mac-vod__seo-sub {
    margin-top: 8px;
    color: #666;
    font-size: 12px;
  }

  .mac-vod__seo-cancel {
    margin-top: 12px;
    text-align: center;
  }

</style>
