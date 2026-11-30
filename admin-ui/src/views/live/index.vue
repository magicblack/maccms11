<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <div class="mac-live__toolbar">
      <div class="mac-flex-wrap mac-live__filters">
        <a-select
          v-model:value="filters.cate_id"
          allow-clear
          :placeholder="$t('views.live.allCategory')"
          style="width: 140px"
          :options="cateOptions"
          data-testid="live-filter-cate"
        />
        <a-select
          v-model:value="filters.status"
          allow-clear
          :placeholder="$t('views.live.allStatus')"
          style="width: 120px"
          :options="liveStatusOptions"
          data-testid="live-filter-status"
        />
        <a-input
          v-model:value="filters.wd"
          allow-clear
          :placeholder="$t('views.live.searchChannelName')"
          style="width: 220px"
          data-testid="live-search-input"
          @press-enter="search"
        />
        <a-button type="primary" data-testid="live-search-btn" @click="search">{{ $t('views.common.search') }}</a-button>
      </div>

      <div class="mac-flex-wrap">
        <a-button type="primary" data-testid="live-add-btn" @click="openCreate">
          <template #icon><PlusOutlined /></template>
          {{ $t('views.common.add') }}
        </a-button>
        <a-button danger data-testid="live-batch-del-btn" :disabled="!selectedKeys.length" @click="batchRemove">
          {{ $t('views.live.deleteCheck') }}
        </a-button>
        <a-button :disabled="!selectedKeys.length" @click="batchStatus(1)">{{ $t('views.common.enable') }}</a-button>
        <a-button :disabled="!selectedKeys.length" @click="batchStatus(0)">{{ $t('views.common.disable') }}</a-button>
      </div>
    </div>

    <a-table
      data-testid="live-table"
      :columns="columns"
      :data-source="rows"
      :pagination="pagination"
      :row-selection="rowSelection"
      row-key="live_id"
      size="small"
      :scroll="{ x: 1000 }"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'cate_id'">
          {{ cateLabel(record.cate_id) }}
        </template>
        <template v-else-if="column.key === 'live_name'">
          <a @click="openEdit((record as LiveRow))">{{ record.live_name }}</a>
        </template>
        <template v-else-if="column.key === 'live_status'">
          <a-tag :color="Number(record.live_status) === 1 ? 'green' : 'default'">
            {{ Number(record.live_status) === 1 ? $t('views.common.enable') : $t('views.common.disable') }}
          </a-tag>
        </template>
        <template v-else-if="column.key === 'action'">
          <a-space size="small">
            <a @click="openEdit((record as LiveRow))">{{ $t('views.common.edit') }}</a>
            <a class="mac-live__danger" @click="removeOne((record as LiveRow))">{{ $t('views.common.delete') }}</a>
          </a-space>
        </template>
      </template>
    </a-table>

    <a-drawer
      v-model:open="drawerOpen"
      :title="editModel.live_id ? $t('views.live.editChannel') : $t('views.live.addChannel')"
      width="720"
      destroy-on-close
      @close="resetDrawer"
    >
      <a-tabs v-model:active-key="drawerTab">
      <a-tab-pane key="base" :tab="$t('views.live.editChannel')">
      <a-form layout="vertical" :model="editModel" data-testid="live-edit-form">
        <a-form-item :label="$t('views.live.category2')">
          <a-select v-model:value="editModel.cate_id" :options="cateOptions" data-testid="live-cate" />
        </a-form-item>
        <a-form-item :label="$t('views.live.channelName')" required>
          <a-input v-model:value="editModel.live_name" data-testid="live-name" />
        </a-form-item>
        <a-row :gutter="12">
          <a-col :span="12">
            <a-form-item :label="$t('views.live.subTitle')">
              <a-input v-model:value="editModel.live_sub" data-testid="live-sub" />
            </a-form-item>
          </a-col>
          <a-col :span="12">
            <a-form-item :label="$t('views.live.enName')">
              <a-input v-model:value="editModel.live_en" data-testid="live-en" />
            </a-form-item>
          </a-col>
        </a-row>
        <a-form-item :label="$t('views.live.blurb')">
          <a-textarea v-model:value="editModel.live_blurb" :rows="2" data-testid="live-blurb" />
        </a-form-item>
        <a-form-item :label="$t('views.live.content')">
          <a-textarea v-model:value="editModel.live_content" :rows="4" data-testid="live-content" />
        </a-form-item>
        <a-form-item :label="$t('views.live.coverImage')">
          <a-input v-model:value="editModel.live_pic" :placeholder="$t('views.live.imageUrl')" />
        </a-form-item>
        <a-form-item :label="$t('views.live.kc6f925')">
          <a-input v-model:value="editModel.live_play_from" placeholder="hls / flv / rtmp" data-testid="live-from" />
        </a-form-item>
        <a-form-item :label="$t('views.live.k46e805')">
          <a-textarea v-model:value="editModel.live_url" :rows="4" data-testid="live-url" />
        </a-form-item>
        <a-row :gutter="12">
          <a-col :span="8">
            <a-form-item :label="$t('views.common.sort')">
              <a-input-number v-model:value="editModel.live_sort" :min="0" style="width: 100%" />
            </a-form-item>
          </a-col>
          <a-col :span="8">
            <a-form-item :label="$t('views.live.k95e0d7')">
              <a-input-number v-model:value="editModel.live_level" :min="0" style="width: 100%" />
            </a-form-item>
          </a-col>
          <a-col :span="8">
            <a-form-item :label="$t('views.common.status')">
              <div data-testid="live-status" :data-option-labels="liveStatusOptions.map((o) => o.label).join('|')">
                <a-select
                  v-model:value="editModel.live_status"
                  :options="liveStatusOptions"
                  style="width: 100%"
                />
              </div>
            </a-form-item>
          </a-col>
        </a-row>
      </a-form>
      </a-tab-pane>
      <a-tab-pane key="i18n" :tab="$t('components.contentI18n.tabTitle')">
        <ContentI18nPane v-model="i18nModel" type="live" :source="i18nSource" test-id-prefix="live" />
      </a-tab-pane>
      </a-tabs>
      <template #footer>
        <a-space>
          <a-button @click="drawerOpen = false">{{ $t('views.common.cancel') }}</a-button>
          <a-button type="primary" data-testid="live-save-btn" :loading="saving" @click="submitDrawer">{{ $t('views.common.save') }}</a-button>
        </a-space>
      </template>
    </a-drawer>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import { useRoute } from 'vue-router'
  import { Modal, message } from 'ant-design-vue'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import { PlusOutlined } from '@ant-design/icons-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import ContentI18nPane from '@/components/mac/ContentI18nPane.vue'
  import { changedI18n, cloneI18n, normalizeI18n, type ContentI18nMap } from '@/api/contentI18n'
  import {
    LIVE_STATUS_OPTIONS,
    deleteLives,
    fetchLiveInfo,
    fetchLiveList,
    patchLiveField,
    saveLive,
    type LiveCateRow,
    type LiveRow,
  } from '@/api/live'
  import { useI18n, transformI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  const liveStatusOptions = computed(() =>
    LIVE_STATUS_OPTIONS.map((o) => ({ ...o, label: o.value === 1 ? t('views.common.enable') : t('views.common.disable') })),
  )

  defineOptions({ name: 'LiveIndexPage' })

  const route = useRoute()
  const loading = ref(false)
  const saving = ref(false)
  const rows = ref<LiveRow[]>([])
  const cateList = ref<LiveCateRow[]>([])
  const selectedKeys = ref<number[]>([])
  const drawerOpen = ref(false)

  const pageTitle = computed(
    () => transformI18n(route.meta?.title as string) || transformI18n('views.live.pageTitle'),
)

  const filters = reactive({
    cate_id: undefined as string | undefined,
    status: undefined as string | undefined,
    wd: '',
  })

  const pager = reactive({ page: 1, limit: 20, total: 0 })

  const editModel = reactive({
    live_id: 0,
    cate_id: 0,
    live_name: '',
    live_sub: '',
    live_en: '',
    live_blurb: '',
    live_content: '',
    live_pic: '',
    live_play_from: 'hls',
    live_url: '',
    live_sort: 0,
    live_level: 0,
    live_status: 1,
  })

  // ：抽屉的多语言页签；保存只提交与加载时不同的语言
  const drawerTab = ref('base')
  const i18nModel = ref<ContentI18nMap>({})
  let i18nOriginal: ContentI18nMap = {}
  const i18nSource = computed(() => ({
    name: editModel.live_name,
    sub: editModel.live_sub,
    blurb: editModel.live_blurb,
    content: editModel.live_content,
  }))

  const columns = computed(() => [
    { title: 'ID', dataIndex: 'live_id', key: 'live_id', width: 72 },
    { title: t('views.common.sort'), dataIndex: 'live_sort', key: 'live_sort', width: 72 },
    { title: t('views.live.category2'), key: 'cate_id', width: 120 },
    { title: t('views.common.name'), key: 'live_name' },
    { title: t('views.live.source'), dataIndex: 'live_play_from', key: 'live_play_from', width: 80 },
    { title: t('views.live.popularity'), dataIndex: 'live_hits', key: 'live_hits', width: 80 },
    { title: t('views.common.status'), key: 'live_status', width: 80 },
    { title: t('views.common.action'), key: 'action', width: 120, fixed: 'right' as const },
  ])

  /** 0 = 无分类（v10 `live/info.html` 的选项；删除分类后频道也落到这里） */
  const cateOptions = computed(() => [
    { label: t('views.live.noCategory'), value: 0 },
    ...cateList.value.map((c) => ({ label: c.cate_name, value: Number(c.cate_id) })),
  ])

  const pagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.limit,
    total: pager.total,
    showSizeChanger: true,
    showTotal: (n) => t('views.live.total', { n }),
  }))

  const rowSelection = computed(() => ({
    selectedRowKeys: selectedKeys.value,
    onChange: (keys: (string | number)[]) => {
      selectedKeys.value = keys.map((k) => Number(k))
    },
  }))

  function cateLabel(id: number | string | undefined) {
    if (Number(id) === 0) return t('views.live.noCategory')
    const hit = cateList.value.find((c) => Number(c.cate_id) === Number(id))
    return hit?.cate_name || '—'
  }

  async function load() {
    loading.value = true
    try {
      const data = await fetchLiveList({
        page: pager.page,
        limit: pager.limit,
        wd: filters.wd.trim(),
        cate_id: filters.cate_id,
        status: filters.status,
      })
      rows.value = data.list || []
      cateList.value = data.cate_list || []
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
    pager.limit = pag.pageSize || pager.limit
    load()
  }

  function resetDrawer() {
    drawerTab.value = 'base'
    i18nOriginal = {}
    i18nModel.value = {}
    editModel.live_id = 0
    editModel.cate_id = cateOptions.value[0]?.value || 0
    editModel.live_name = ''
    editModel.live_sub = ''
    editModel.live_en = ''
    editModel.live_blurb = ''
    editModel.live_content = ''
    editModel.live_pic = ''
    editModel.live_play_from = 'hls'
    editModel.live_url = ''
    editModel.live_sort = 0
    editModel.live_level = 0
    editModel.live_status = 1
  }

  async function openCreate() {
    resetDrawer()
    try {
      const data = await fetchLiveInfo()
      cateList.value = data.cate_list || cateList.value
      editModel.cate_id = Number(data.info?.cate_id || cateOptions.value[0]?.value || 0)
    } catch {
      // 分类拉取失败时仍打开空表单，避免「添加」无响应
      editModel.cate_id = cateOptions.value[0]?.value || 0
    }
    drawerOpen.value = true
  }

  async function openEdit(record: LiveRow) {
    const data = await fetchLiveInfo(record.live_id)
    cateList.value = data.cate_list || cateList.value
    const info = data.info || {}
    editModel.live_id = Number(info.live_id || record.live_id)
    editModel.cate_id = Number(info.cate_id || 0)
    editModel.live_name = String(info.live_name || '')
    editModel.live_sub = String(info.live_sub || '')
    editModel.live_en = String(info.live_en || '')
    editModel.live_blurb = String(info.live_blurb || '')
    editModel.live_content = String(info.live_content || '')
    editModel.live_pic = String(info.live_pic || '')
    editModel.live_play_from = String(info.live_play_from || 'hls')
    editModel.live_url = String(info.live_url || '')
    editModel.live_sort = Number(info.live_sort || 0)
    editModel.live_level = Number(info.live_level || 0)
    editModel.live_status = Number(info.live_status ?? 1)
    i18nOriginal = normalizeI18n('live', data.i18n)
    i18nModel.value = cloneI18n(i18nOriginal)
    drawerOpen.value = true
  }

  async function submitDrawer() {
    if (!editModel.live_name.trim()) {
      message.warning(t('views.live.pleaseFillChannelName'))
      return
    }
    saving.value = true
    try {
      await saveLive({ ...editModel, i18n: changedI18n('live', i18nOriginal, i18nModel.value) })
      message.success(t('views.common.saveSuccess'))
      drawerOpen.value = false
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
    } finally {
      saving.value = false
    }
  }

  function removeOne(record: LiveRow) {
    Modal.confirm({
      title: t('views.live.k9ed2d2'),
      onOk: async () => {
        await deleteLives([record.live_id])
        message.success(t('views.common.deleteSuccess'))
        await load()
      },
    })
  }

  function batchRemove() {
    Modal.confirm({
      title: t('views.live.confirmDeleteSelectedChannel', { n: selectedKeys.value.length }),
      onOk: async () => {
        await deleteLives(selectedKeys.value)
        message.success(t('views.common.deleteSuccess'))
        await load()
      },
    })
  }

  async function batchStatus(val: number) {
    await patchLiveField(selectedKeys.value, 'live_status', val)
    message.success(t('views.live.batchStatusUpdateSuccess'))
    await load()
  }

  onMounted(load)
</script>

<style scoped>
  .mac-live__toolbar {
    display: flex;
    flex-direction: column;
    gap: 12px;
    margin-bottom: 16px;
  }

  .mac-live__danger {
    color: #ff4d4f;
  }
</style>
