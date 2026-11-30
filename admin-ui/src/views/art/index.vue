<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <div class="mac-art__toolbar">
      <div class="mac-flex-wrap mac-art__filters">
        <a-select
          v-model:value="filters.type"
          allow-clear
          :placeholder="$t('views.art.category')"
          style="width: 140px"
          :options="typeOptions"
          :disabled="metaLocked.type"
          data-testid="art-filter-type"
        />
        <a-select
          v-model:value="filters.status"
          allow-clear
          :placeholder="$t('views.art.auditStatus')"
          style="width: 120px"
          :options="ART_STATUS_OPTIONS"
          :disabled="metaLocked.status"
          data-testid="art-filter-status"
        />
        <a-select
          v-model:value="filters.level"
          allow-clear
          :placeholder="$t('views.art.recommend')"
          style="width: 120px"
          :options="ART_LEVEL_OPTIONS"
          data-testid="art-filter-level"
        />
        <a-select
          v-model:value="filters.lock"
          allow-clear
          :placeholder="$t('views.art.lock')"
          style="width: 120px"
          :options="ART_LOCK_OPTIONS"
          :disabled="metaLocked.lock"
          data-testid="art-filter-lock"
        />
        <a-select
          v-model:value="filters.pic"
          allow-clear
          :placeholder="$t('views.art.image')"
          style="width: 120px"
          :options="ART_PIC_OPTIONS"
          data-testid="art-filter-pic"
        />
        <a-select
          v-model:value="filters.order"
          allow-clear
          :placeholder="$t('views.common.sort')"
          style="width: 120px"
          :options="ART_ORDER_OPTIONS"
          data-testid="art-filter-order"
        />
        <a-select
          v-model:value="filters.check"
          allow-clear
          :placeholder="$t('views.resource_check.filterCheck')"
          style="width: 140px"
          :options="rcCheckOptions"
          data-testid="art-filter-check"
        />
        <a-input
          v-model:value="filters.wd"
          allow-clear
          :placeholder="$t('views.art.searchName')"
          style="width: 220px"
          data-testid="art-search-input"
          @press-enter="search"
        />
        <a-button type="primary" data-testid="art-search-btn" @click="search">{{ $t('views.common.search') }}</a-button>
      </div>

      <div class="mac-flex-wrap mac-art__actions">
        <a-button v-if="!isRecycle" data-testid="art-recycle-btn" @click="goRecycle">
          {{ $t('views.art.k2896bd') }}
        </a-button>
        <template v-else>
          <a-button data-testid="art-back-list-btn" @click="goList">{{ $t('views.art.backList') }}</a-button>
          <a-button
            type="primary"
            data-testid="art-restore-btn"
            :disabled="!selectedKeys.length"
            @click="batchRestore"
          >
            {{ $t('views.art.k69de8d') }}
          </a-button>
          <a-button
            danger
            data-testid="art-purge-btn"
            :disabled="!selectedKeys.length"
            @click="batchPurge"
          >
            {{ $t('views.art.k96d2b7') }}
          </a-button>
        </template>
        <ImageLocalizeButton :mid="2" testid-prefix="art" />
        <a-button v-if="!isRecycle" type="primary" data-testid="art-add-btn" @click="goCreate">
          <template #icon><PlusOutlined /></template>
          {{ $t('views.common.add') }}
        </a-button>
        <a-button
          v-if="!isRecycle"
          danger
          data-testid="art-batch-del-btn"
          :disabled="!selectedKeys.length"
          @click="batchRemove"
        >
          {{ $t('views.art.deleteCheck') }}
        </a-button>
        <a-select
          v-if="!isRecycle"
          :placeholder="$t('views.art.batchRecommend')"
          style="width: 140px"
          :disabled="!selectedKeys.length"
          :options="ART_LEVEL_OPTIONS"
          @change="(v: number) => batchLevel(v)"
        />
        <a-button
          v-if="!isRecycle"
          :disabled="!selectedKeys.length"
          @click="batchStatus('1')"
        >
          {{ $t('views.art.auditPass') }}
        </a-button>
        <a-button
          v-if="!isRecycle"
          :disabled="!selectedKeys.length"
          @click="batchStatus('0')"
        >
          {{ $t('views.art.cancelAudit') }}
        </a-button>

        <a-button
          v-if="!isRecycle"
          :disabled="!selectedKeys.length"
          data-testid="art-rc-enable-btn"
          @click="rcEnable"
        >{{ $t('views.resource_check.enable') }}</a-button>
        <a-button
          v-if="!isRecycle"
          :disabled="!selectedKeys.length"
          data-testid="art-rc-disable-btn"
          @click="rcDisable"
        >{{ $t('views.resource_check.disable') }}</a-button>
        <a-button
          v-if="!isRecycle"
          data-testid="art-rc-log-btn"
          @click="rcOpenLogs()"
        >{{ $t('views.resource_check.logTitle') }}</a-button>
        <GenerateTagsButton v-if="!isRecycle" res="art" :ids="selectedKeys" @done="load" />
        <a-button
          v-if="!isRecycle"
          :disabled="!selectedKeys.length"
          @click="batchLock('1')"
        >
          {{ $t('views.art.lock') }}
        </a-button>
        <a-dropdown v-if="!isRecycle" :disabled="!selectedKeys.length">
          <a-button :disabled="!selectedKeys.length" data-testid="art-row-field-menu">
            {{ $t('components.rowFields.menu') }} <DownOutlined />
          </a-button>
          <template #overlay>
            <a-menu @click="onRowFieldMenu">
              <a-menu-item v-for="k in ART_ROW_FIELDS" :key="k" :data-testid="`art-row-field-${k}`">
                {{ k === 'hits' ? $t('components.rowFields.popularity') : $t(`components.rowFields.${k}`) }}
              </a-menu-item>
            </a-menu>
          </template>
        </a-dropdown>
        <RowFieldModal
          v-if="!isRecycle"
          v-model:open="rowFieldOpen"
          :kind="rowFieldKind"
          :title="rowFieldTitle"
          :type-options="typeOptions"
          :on-submit="submitRowField"
        />
        <a-button
          v-if="!isRecycle"
          data-testid="art-batch-modal-btn"
          @click="batchModalOpen = true"
        >
          {{ $t('views.art.batchAction') }}
        </a-button>
        <a-button :loading="exporting" data-testid="art-export-btn" @click="doExport">
          {{ $t('views.common.exportList') }}
        </a-button>
        <a-button :loading="importing" data-testid="art-import-btn" @click="pickImportFile">
          {{ $t('views.common.importList') }}
        </a-button>
        <a-dropdown v-if="isRepeat">
          <a-button danger :loading="deduping" data-testid="art-repeat-btn">
            {{ $t('views.common.dedupeRepeats') }}
          </a-button>
          <template #overlay>
            <a-menu @click="onDedupeClick">
              <a-menu-item key="min" data-testid="art-repeat-min-btn">{{ $t('views.common.dedupeKeepMin') }}</a-menu-item>
              <a-menu-item key="max" data-testid="art-repeat-max-btn">{{ $t('views.common.dedupeKeepMax') }}</a-menu-item>
            </a-menu>
          </template>
        </a-dropdown>
        <input
          ref="importInputRef"
          type="file"
          accept=".csv,.txt,.xlsx"
          style="display: none"
          data-testid="art-import-file"
          @change="onImportFileChange"
        />
      </div>
    </div>

    <a-table
      :columns="columns"
      :data-source="rows"
      :pagination="pagination"
      :row-selection="rowSelection"
      row-key="art_id"
      size="small"
      :scroll="{ x: 1440 }"
      data-testid="art-table"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'art_name'">
          <div class="mac-list-page__name-cell">
            <span
              v-if="typeLabel(record.type_id)"
              class="mac-list-page__type-pill"
              :title="typeLabel(record.type_id)"
            >
              {{ typeLabel(record.type_id) }}
            </span>
            <span class="mac-list-page__name-text">{{ record.art_name }}</span>
            <a-tag v-if="Number(record.art_status) === 0" color="red">{{ $t('views.art.unAudit') }}</a-tag>
            <a-tag v-if="Number(record.art_lock) === 1" color="orange">{{ $t('views.art.lock') }}</a-tag>
          </div>
        </template>
        <template v-else-if="column.key === 'seo_ai_status'">
          <a-tag :color="seoTagColor(record.seo_ai_status)">{{ seoTagLabel(record.seo_ai_status) }}</a-tag>
        </template>
        <template v-else-if="column.key === 'art_level'">
          <a-tag color="orange">{{ record.art_level }}</a-tag>
        </template>
        <template v-else-if="column.key === 'art_time'">
          {{ formatTime(record.art_time) }}
        </template>
        <template v-else-if="column.key === 'check_status'">
          <ResourceCheckStatusCell
            :check-state="record.check_state"
            :check-reason="record.check_reason"
            :check-time="record.check_time"
            test-id="art-rc-status"
            @open-logs="rcOpenLogs(Number(record.art_id))"
          />
        </template>
        <template v-else-if="column.key === 'action'">
          <a-space size="small">
            <template v-if="isRecycle">
              <a data-testid="art-restore-link" @click="restoreOne(record as EditableArt)">{{ $t('views.art.k69de8d') }}</a>
              <a class="mac-art__danger" @click="purgeOne(record as EditableArt)">{{ $t('views.art.k96d2b7') }}</a>
            </template>
            <template v-else>
              <a data-testid="art-seo-link" @click="seoOne(record as EditableArt)">AI SEO</a>
              <a data-testid="art-edit-link" @click="goEdit(record as EditableArt)">{{ $t('views.common.edit') }}</a>
              <a
                v-if="Number(record.check_state) >= 2"
                data-testid="art-rc-row-enable"
                @click="rcEnableOne(Number(record.art_id))"
              >{{ $t('views.resource_check.btnEnable') }}</a>
              <a
                v-if="Number(record.check_state) < 3"
                class="mac-art__danger"
                data-testid="art-rc-row-disable"
                @click="rcDisableOne(Number(record.art_id))"
              >{{ $t('views.resource_check.btnDisable') }}</a>
              <a class="mac-art__danger" data-testid="art-del-link" @click="removeOne(record as EditableArt)">{{ $t('views.common.delete') }}</a>
            </template>
          </a-space>
        </template>
      </template>
    </a-table>

    <a-modal
      v-model:open="batchModalOpen"
      :title="$t('views.art.batchActionArticle')"
      :width="760"
      :confirm-loading="batchRunning"
      :ok-text="$t('views.art.startExecute')"
      :cancel-text="$t('views.common.close')"
      data-testid="art-batch-modal"
      @ok="submitBatch"
    >
      <a-form layout="vertical" :model="batchModel">
        <a-divider orientation="left">{{ $t('views.art.filterItem') }}</a-divider>
        <a-row :gutter="12">
          <a-col :span="8">
            <a-form-item :label="$t('views.art.category')">
              <a-select v-model:value="batchModel.type" allow-clear :options="typeOptions" />
            </a-form-item>
          </a-col>
          <a-col :span="8">
            <a-form-item :label="$t('views.art.audit')">
              <a-select v-model:value="batchModel.status" allow-clear :options="ART_STATUS_OPTIONS" />
            </a-form-item>
          </a-col>
          <a-col :span="8">
            <a-form-item :label="$t('views.art.lock')">
              <a-select v-model:value="batchModel.lock" allow-clear :options="ART_LOCK_OPTIONS" />
            </a-form-item>
          </a-col>
        </a-row>
        <a-divider orientation="left">{{ $t('views.art.batchDelete') }}</a-divider>
        <a-radio-group v-model:value="batchModel.ck_del">
          <a-radio :value="undefined">{{ $t('views.art.kb09dd5') }}</a-radio>
          <a-radio :value="1">{{ $t('views.art.k1e96a9') }}</a-radio>
          <a-radio :value="4">{{ $t('views.art.k96d2b7') }}</a-radio>
        </a-radio-group>
        <a-divider orientation="left">{{ $t('views.art.batchSet') }}</a-divider>
        <a-space direction="vertical" style="width: 100%">
          <a-checkbox v-model:checked="batchModel.ck_level">{{ $t('views.art.modifyRecommend') }}</a-checkbox>
          <a-select
            v-model:value="batchModel.val_level"
            style="width: 160px"
            :options="ART_LEVEL_OPTIONS"
            :disabled="!batchModel.ck_level"
          />
          <a-checkbox v-model:checked="batchModel.ck_status">{{ $t('views.art.modifyAudit') }}</a-checkbox>
          <a-select
            v-model:value="batchModel.val_status"
            style="width: 160px"
            :options="ART_STATUS_OPTIONS"
            :disabled="!batchModel.ck_status"
          />
          <a-checkbox v-model:checked="batchModel.ck_lock">{{ $t('views.art.modifyLock') }}</a-checkbox>
          <a-select
            v-model:value="batchModel.val_lock"
            style="width: 160px"
            :options="ART_LOCK_OPTIONS"
            :disabled="!batchModel.ck_lock"
          />
          <a-checkbox v-model:checked="batchModel.ck_type">{{ $t('views.art.modifyCategory') }}</a-checkbox>
          <a-select
            v-model:value="batchModel.val_type"
            style="width: 200px"
            :options="typeOptions"
            :disabled="!batchModel.ck_type"
          />
          <a-checkbox v-model:checked="batchModel.ck_replace">{{ $t('views.art.k17a9aa') }}</a-checkbox>
          <a-space>
            <a-select
              v-model:value="batchModel.replace_field"
              style="width: 140px"
              :options="ART_BATCH_REPLACE_FIELDS"
              :disabled="!batchModel.ck_replace"
            />
            <a-input
              v-model:value="batchModel.replace_search"
              :placeholder="$t('views.art.kdc5d07')"
              style="width: 160px"
              :disabled="!batchModel.ck_replace"
            />
            <a-input
              v-model:value="batchModel.replace_with"
              :placeholder="$t('views.art.k160570')"
              style="width: 160px"
              :disabled="!batchModel.ck_replace"
            />
          </a-space>
        </a-space>
        <a-form-item :label="$t('views.art.kb269f0')" style="margin-top: 16px">
          <a-input-number v-model:value="batchModel.limit" :min="1" :max="500" />
        </a-form-item>
        <a-alert v-if="batchMessage" :message="batchMessage" type="info" show-icon style="margin-top: 12px" />
      </a-form>
    </a-modal>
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
  import { useI18n, transformI18n } from '@/hooks/useI18n'
  import { exportBit, useContentBulkIo, type ContentExportParams } from '@/composables/useContentBulkIo'
  import {
    ART_BATCH_REPLACE_FIELDS,
    ART_LEVEL_OPTIONS,
    ART_LOCK_OPTIONS,
    ART_ORDER_OPTIONS,
    ART_PIC_OPTIONS,
    ART_STATUS_OPTIONS,
    deleteArts,
    fetchArtList,
    parseArtMacParam,
    patchArtField,
    restoreArts,
    runArtBatch,
    seoAiGenerateArt,
    type ArtRow,
    type ArtTypeTreeNode,
  } from '@/api/art'
  import { listTypeLabel } from '@/composables/useVodTypeOptions'
  import { artRouteBase, artTypeOptions } from './artForm'

  const { t } = useI18n()

  defineOptions({ name: 'ArtIndexPage' })

  type EditableArt = ArtRow & {
    art_status: number
    art_level: number
    art_lock: number
    art_hits: number
    art_hits_month: number
    art_hits_week: number
    art_hits_day: number
    art_score: number
    art_score_all: number
    art_score_num: number
    art_up: number
    art_down: number
    type_id: number
  }

  const route = useRoute()
  const router = useRouter()

  const loading = ref(false)
  const batchRunning = ref(false)
  const batchMessage = ref('')
  const rows = ref<EditableArt[]>([])
  const selectedKeys = ref<number[]>([])
  const {
    enableSelected: rcEnableSelected,
    disableSelected: rcDisableSelected,
    openLogs: rcOpenLogs,
    checkStateOptions,
  } = useResourceCheckBatch('art')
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
  const batchModalOpen = ref(false)
  const typeTree = ref<ArtTypeTreeNode[]>([])

  const filters = reactive({
    type: undefined as string | undefined,
    status: undefined as string | undefined,
    level: undefined as string | undefined,
    lock: undefined as string | undefined,
    pic: undefined as string | undefined,
    order: undefined as string | undefined,
    check: undefined as string | undefined,
    wd: '',
    recycle: undefined as string | undefined,
    repeat: undefined as string | undefined,
  })

  const metaLocked = reactive({
    type: false,
    status: false,
    lock: false,
    repeat: false,
  })

  const pager = reactive({ page: 1, limit: 20, total: 0 })

  const batchModel = reactive({
    type: undefined as string | undefined,
    status: undefined as string | undefined,
    level: undefined as string | undefined,
    lock: undefined as string | undefined,
    pic: undefined as string | undefined,
    wd: '',
    ck_del: undefined as number | undefined,
    ck_level: false,
    val_level: 0,
    ck_status: false,
    val_status: 1,
    ck_lock: false,
    val_lock: 0,
    ck_type: false,
    val_type: undefined as number | undefined,
    ck_replace: false,
    replace_field: undefined as string | undefined,
    replace_search: '',
    replace_with: '',
    limit: 100,
  })

  const pageTitle = computed(
    () => transformI18n(route.meta?.title as string) || t('views.art.articleManage'),
  )
  const isRecycle = computed(() => filters.recycle === '1')
  const isRepeat = computed(() => filters.repeat === '1')

  const typeOptions = computed(() => artTypeOptions(typeTree.value))

  function typeLabel(typeId: number | string | undefined) {
    return listTypeLabel(typeOptions.value, typeId)
  }

  const columns = computed(() => [
    { title: 'ID', dataIndex: 'art_id', key: 'art_id', width: 72 },
    { title: t('views.common.name'), key: 'art_name', width: 260 },
    { title: 'AI SEO', key: 'seo_ai_status', width: 100 },
    { title: t('views.art.popularity'), dataIndex: 'art_hits', key: 'art_hits', width: 80 },
    { title: t('views.art.k108db1'), dataIndex: 'art_score', key: 'art_score', width: 72 },
    { title: t('views.art.recommend'), key: 'art_level', width: 72 },
    { title: t('views.art.author'), dataIndex: 'art_author', key: 'art_author', width: 100 },
    { title: t('views.art.updateTime'), key: 'art_time', width: 160 },
    { title: t('views.resource_check.col_status'), key: 'check_status', width: 220 },
    { title: t('views.common.action'), key: 'action', width: 240, fixed: 'right' as const },
  ])

  const pagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.limit,
    total: pager.total,
    showSizeChanger: true,
    showTotal: (total) => t('views.art.totalCount', { count: total }),
  }))

  const rowSelection = computed(() => ({
    selectedRowKeys: selectedKeys.value,
    onChange: (keys: (string | number)[]) => {
      selectedKeys.value = keys.map((k) => Number(k))
    },
  }))

  function applyRouteMeta() {
    const macParam = parseArtMacParam(route.meta?.macParam as string)
    metaLocked.type = false
    metaLocked.status = false
    metaLocked.lock = false
    metaLocked.repeat = false

    filters.type = macParam.type || undefined
    filters.status = macParam.status !== undefined ? String(macParam.status) : undefined
    filters.lock = macParam.lock !== undefined ? String(macParam.lock) : undefined
    filters.repeat = macParam.repeat !== undefined ? String(macParam.repeat) : undefined
    filters.recycle = macParam.recycle !== undefined ? String(macParam.recycle) : undefined

    if (macParam.status !== undefined) metaLocked.status = true
    if (macParam.lock !== undefined) metaLocked.lock = true
    if (macParam.repeat !== undefined) metaLocked.repeat = true
  }

  function formatTime(ts?: number) {
    if (!ts) return '-'
    const d = new Date(ts * 1000)
    const pad = (n: number) => String(n).padStart(2, '0')
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}`
  }

  function seoTagLabel(status?: number) {
    if (status === 1) return t('views.art.kf73d61')
    if (status === 2) return t('views.art.k2981d4')
    return t('views.art.kd81bb2')
  }

  function seoTagColor(status?: number) {
    if (status === 1) return 'green'
    if (status === 2) return 'orange'
    return 'default'
  }

  function normalizeRow(row: ArtRow): EditableArt {
    return {
      ...row,
      art_name: String(row.art_name || ''),
      art_status: Number(row.art_status ?? 1),
      art_level: Number(row.art_level ?? 0),
      art_lock: Number(row.art_lock ?? 0),
      type_id: Number(row.type_id ?? 0),
      art_hits: Number(row.art_hits ?? 0),
      art_hits_month: Number(row.art_hits_month ?? 0),
      art_hits_week: Number(row.art_hits_week ?? 0),
      art_hits_day: Number(row.art_hits_day ?? 0),
      art_score: Number(row.art_score ?? 0),
      art_score_all: Number(row.art_score_all ?? 0),
      art_score_num: Number(row.art_score_num ?? 0),
      art_up: Number(row.art_up ?? 0),
      art_down: Number(row.art_down ?? 0),
    }
  }

  async function load() {
    loading.value = true
    try {
      const data = await fetchArtList({
        page: pager.page,
        limit: pager.limit,
        type: filters.type,
        level: filters.level,
        status: filters.status,
        lock: filters.lock,
        pic: filters.pic,
        wd: filters.wd.trim(),
        recycle: filters.recycle,
        repeat: filters.repeat,
        order: filters.order,
        check: filters.check,
      })
      rows.value = (data.list || []).map(normalizeRow)
      pager.total = data.total || 0
      pager.page = data.page || pager.page
      pager.limit = data.limit || pager.limit
      if (data.type_tree?.length) typeTree.value = data.type_tree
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
    filters.recycle = '1'
    pager.page = 1
    load()
  }

  function goList() {
    filters.recycle = undefined
    pager.page = 1
    load()
  }

  function goCreate() {
    router.push(`${artRouteBase(route.meta?.moduleKey)}/art/info`)
  }

  function goEdit(record: EditableArt) {
    router.push({
      path: `${artRouteBase(route.meta?.moduleKey)}/art/info`,
      query: { id: String(record.art_id) },
    })
  }

  function batchRemove() {
    const ids = [...selectedKeys.value]
    if (!ids.length) return
    Modal.confirm({
      title: t('views.art.confirmDeleteSelectedArticle'),
      okType: 'danger',
      onOk: async () => {
        await deleteArts(ids)
        message.success(t('views.art.k8d6e3b'))
        await load()
      },
    })
  }

  function removeOne(record: EditableArt) {
    Modal.confirm({
      title: t('views.art.confirmDeleteOne', { name: record.art_name }),
      okType: 'danger',
      onOk: async () => {
        await deleteArts([record.art_id])
        message.success(t('views.art.k8d6e3b'))
        await load()
      },
    })
  }

  function batchRestore() {
    const ids = [...selectedKeys.value]
    if (!ids.length) return
    Modal.confirm({
      title: t('views.art.k0e12d9'),
      onOk: async () => {
        await restoreArts(ids)
        message.success(t('views.art.k4c7f25'))
        await load()
      },
    })
  }

  function restoreOne(record: EditableArt) {
    Modal.confirm({
      title: t('views.art.confirmRestoreOne', { name: record.art_name }),
      onOk: async () => {
        await restoreArts([record.art_id])
        message.success(t('views.art.k4c7f25'))
        await load()
      },
    })
  }

  function batchPurge() {
    const ids = [...selectedKeys.value]
    if (!ids.length) return
    Modal.confirm({
      title: t('views.art.k08fdda'),
      okType: 'danger',
      onOk: async () => {
        await deleteArts(ids, { purge: true })
        message.success(t('views.art.k696c6b'))
        await load()
      },
    })
  }

  function purgeOne(record: EditableArt) {
    Modal.confirm({
      title: t('views.art.confirmPurgeOne', { name: record.art_name }),
      okType: 'danger',
      onOk: async () => {
        await deleteArts([record.art_id], { purge: true })
        message.success(t('views.art.k696c6b'))
        await load()
      },
    })
  }

  async function batchLevel(level: number) {
    const ids = [...selectedKeys.value]
    if (!ids.length) return
    try {
      await patchArtField(ids, 'art_level', level)
      message.success(t('views.art.kbfa19f'))
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
    }
  }

  // ：勾选行快捷修改分类与人气（v10 `Art.php:464-515`；等级/状态/锁定已有按钮）
  const ART_ROW_FIELDS: RowFieldKind[] = ['type', 'hits']
  const { rowFieldOpen, rowFieldKind, rowFieldTitle, onRowFieldMenu } = useRowField('popularity')
  async function submitRowField(p: RowFieldPayload) {
    await patchArtField([...selectedKeys.value], rowFieldKind.value === 'hits' ? 'art_hits' : 'type_id', p.value, p.range)
    await load()
  }

  async function batchStatus(status: '0' | '1') {
    const ids = [...selectedKeys.value]
    if (!ids.length) return
    try {
      await patchArtField(ids, 'art_status', status)
      message.success(status === '1' ? t('views.art.alreadyAudit') : t('views.art.alreadyCancelAudit'))
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
    }
  }

  async function batchLock(lock: '0' | '1') {
    const ids = [...selectedKeys.value]
    if (!ids.length) return
    try {
      await patchArtField(ids, 'art_lock', lock)
      message.success(lock === '1' ? t('views.art.alreadyLock') : t('views.art.alreadyUnlock'))
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
    }
  }

  /** 批量导入导出与去重（`admin-bulk-io`）；去重从旧 `deleteArts(repeat)` 改走 `POST /admin/arts/dedupe` */
  const { exporting, importing, deduping, exportList, importFile, dedupeRepeats } = useContentBulkIo('art', load)

  const importInputRef = ref<HTMLInputElement | null>(null)

  function exportParams(): ContentExportParams<'art'> {
    const num = (v: unknown) => {
      const n = Number(v)
      return Number.isFinite(n) && n > 0 ? n : undefined
    }
    return {
      type_id: num(filters.type),
      status: exportBit(filters.status),
      level: num(filters.level),
      wd: filters.wd.trim() || undefined,
      recycle: exportBit(filters.recycle),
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

  async function seoOne(record: EditableArt) {
    try {
      await seoAiGenerateArt(record.art_id)
      message.success(t('views.art.aiSeoAlreadyGenerate'))
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.art.generateFailed'))
    }
  }

  async function submitBatch() {
    batchRunning.value = true
    batchMessage.value = ''
    try {
      let page = 1
      let done = false
      while (!done) {
        const res = await runArtBatch({
          ...batchModel,
          ck_level: batchModel.ck_level ? 1 : undefined,
          ck_status: batchModel.ck_status ? 1 : undefined,
          ck_lock: batchModel.ck_lock ? 1 : undefined,
          ck_type: batchModel.ck_type ? 1 : undefined,
          ck_replace: batchModel.ck_replace ? 1 : undefined,
          page,
        })
        batchMessage.value = res.message || t('views.art.processing')
        done = !!res.done
        page = Number((res as { page?: number }).page || page + 1)
        if (!done && page > 20) break
      }
      message.success(t('views.art.batchActionDone'))
      batchModalOpen.value = false
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.art.batchActionFailed'))
    } finally {
      batchRunning.value = false
    }
  }

  watch(
    () => [route.meta?.macParam, route.meta?.macAction, route.path],
    () => {
      applyRouteMeta()
      pager.page = 1
      load()
      if (String(route.meta?.macAction || '') === 'batch') {
        batchModalOpen.value = true
      }
    },
  )

  onMounted(() => {
    applyRouteMeta()
    load()
    if (String(route.meta?.macAction || '') === 'batch') {
      batchModalOpen.value = true
    }
  })
</script>

<style lang="less" scoped>
  .mac-art__toolbar {
    display: flex;
    flex-direction: column;
    gap: 12px;
    margin-bottom: 12px;
  }

  .mac-art__danger {
    color: #ff4d4f;
  }
</style>
