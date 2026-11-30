<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <div class="mac-collect__toolbar">
      <div class="mac-flex-wrap">
        <a-button type="primary" data-testid="collect-add-btn" @click="openCreate">
          <template #icon><PlusOutlined /></template>
          {{ $t('views.common.add') }}
        </a-button>
        <a-button danger data-testid="collect-batch-del-btn" :disabled="!selectedKeys.length" @click="batchRemove">
          {{ $t('views.collect.deleteCheck') }}
        </a-button>
        <a-button data-testid="collect-clear-bind-btn" @click="clearBind">{{ $t('views.collect.k33804d') }}</a-button>
      </div>

    </div>

    <a-alert v-if="resumable.length" type="warning" show-icon class="mac-collect__resumable" data-testid="collect-resumable">
      <template #message>{{ $t('views.collect.resumableTitle') }}</template>
      <template #description>
        <div v-for="run in resumable" :key="run.id" class="mac-collect__resumable-item" :data-testid="`collect-resumable-${run.id}`">
          <span>{{ $t('views.collect.resumableItem', { name: run.collect_name, page: run.current_page, total: run.total_pages || '—' }) }}</span>
          <a-button size="small" type="link" :loading="resumingId === run.id" :data-testid="`collect-resume-${run.id}`" @click="resume(run)">
            {{ $t('views.collect.resumeBtn') }}
          </a-button>
        </div>
      </template>
    </a-alert>

    <a-table
      data-testid="collect-table"
      :columns="columns"
      :data-source="rows"
      :pagination="pagination"
      :row-selection="rowSelection"
      row-key="collect_id"
      size="small"
      :scroll="{ x: 1100 }"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'collect_type'">
          {{ collectTypeLabel(record.collect_type) }}
        </template>
        <template v-else-if="column.key === 'collect_mid'">
          {{ midLabel(record.collect_mid) }}
        </template>
        <template v-else-if="column.key === 'collect_name'">
          <div class="mac-collect__name">【{{ record.collect_name }}】</div>
          <div class="mac-collect__url">{{ record.collect_url }}</div>
        </template>
        <template v-else-if="column.key === 'action'">
          <a-space size="small" wrap>
            <a data-testid="collect-browse-link" @click="goBrowse((record as CollectRow))">{{ $t('views.collect.browse.entry') }}</a>
            <a data-testid="collect-bind-link" @click="goBinding((record as CollectRow))">{{ $t('views.collect.kf4f12c') }}</a>
            <a data-testid="collect-run-link" @click="goRun((record as CollectRow))">{{ $t('views.collect.collect') }}</a>
            <a @click="openEdit((record as CollectRow))">{{ $t('views.common.edit') }}</a>
            <a class="mac-collect__danger" @click="removeOne((record as CollectRow))">{{ $t('views.common.delete') }}</a>
          </a-space>
        </template>
      </template>
    </a-table>

    <a-drawer
      v-model:open="drawerOpen"
      :title="editModel.collect_id ? $t('views.collect.editApi') : $t('views.collect.addApi')"
      width="640"
      destroy-on-close
      @close="resetDrawer"
    >
      <a-form layout="vertical" :model="editModel" data-testid="collect-edit-form">
        <a-form-item :label="$t('views.collect.k0919f7')" required>
          <a-input v-model:value="editModel.collect_name" data-testid="collect-name" />
        </a-form-item>
        <a-form-item :label="$t('views.collect.apiAddress')" required>
          <a-input v-model:value="editModel.collect_url" placeholder="https://" data-testid="collect-url" />
        </a-form-item>
        <a-form-item :label="$t('views.collect.k837f7d')">
          <a-input v-model:value="editModel.collect_param" placeholder="ac=list&..." />
        </a-form-item>
        <a-form-item :label="$t('views.collect.apiType')">
          <a-radio-group
            v-model:value="editModel.collect_type"
            :options="COLLECT_TYPE_OPTIONS"
            data-testid="collect-type"
          />
        </a-form-item>
        <a-form-item :label="$t('views.collect.k14871a')">
          <a-radio-group
            v-model:value="editModel.collect_mid"
            :options="COLLECT_MID_OPTIONS"
            data-testid="collect-mid"
          />
        </a-form-item>
        <a-form-item :label="$t('views.collect.collectOption')">
          <a-radio-group
            v-model:value="editModel.collect_opt"
            :options="COLLECT_OPT_OPTIONS"
            data-testid="collect-opt"
          />
        </a-form-item>
        <template v-if="Number(editModel.collect_mid) === 1">
          <a-form-item :label="$t('views.collect.ka75a09')">
            <a-radio-group
              v-model:value="editModel.collect_filter"
              :options="COLLECT_FILTER_OPTIONS"
              data-testid="collect-filter"
            />
          </a-form-item>
          <a-form-item :label="$t('views.collect.ka4c2e9')">
            <a-input v-model:value="editModel.collect_filter_from" data-testid="collect-filter-from" />
          </a-form-item>
          <a-form-item :label="$t('views.collect.k8c7bc6')">
            <a-input v-model:value="editModel.collect_filter_year" data-testid="collect-filter-year" />
          </a-form-item>
          <a-form-item :label="$t('components.configFields.addressSecondaryUpdateRule')">
            <a-radio-group v-model:value="editModel.collect_urlrole" data-testid="collect-urlrole">
              <a-radio :value="0">{{ $t('components.configFields.replace') }}</a-radio>
              <a-radio :value="1">{{ $t('components.configFields.merge') }}</a-radio>
            </a-radio-group>
          </a-form-item>
        </template>
        <a-form-item :label="$t('views.collect.k87d030')">
          <a-radio-group
            v-model:value="editModel.collect_sync_pic_opt"
            :options="COLLECT_SYNC_PIC_OPTIONS"
            data-testid="collect-sync-pic"
          />
        </a-form-item>
      </a-form>
      <template #footer>
        <a-space>
          <a-button data-testid="collect-test-btn" :loading="testing" @click="testUrl">{{ $t('views.collect.test') }}</a-button>
          <a-button @click="drawerOpen = false">{{ $t('views.common.cancel') }}</a-button>
          <a-button type="primary" data-testid="collect-save-btn" :loading="saving" @click="submitDrawer">
            {{ $t('views.common.save') }}
          </a-button>
        </a-space>
      </template>
    </a-drawer>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import { useRoute, useRouter } from 'vue-router'
  import { Modal, message } from 'ant-design-vue'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import { PlusOutlined } from '@ant-design/icons-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import {
    COLLECT_FILTER_OPTIONS,
    COLLECT_MID_OPTIONS,
    COLLECT_OPT_OPTIONS,
    COLLECT_SYNC_PIC_OPTIONS,
    COLLECT_TYPE_OPTIONS,
    clearCollectBind,
    collectTypeLabel,
    deleteCollects,
    fetchCollectInfo,
    fetchCollectList,
    midLabel,
    saveCollect,
    fetchResumableRuns,
    probeCollectUrl,
    resumeCollectRun,
    type CollectRow,
    type ResumableRun,
  } from '@/api/collect'
  import { useI18n, transformI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'CollectIndexPage' })

  const route = useRoute()
  const router = useRouter()
  const loading = ref(false)
  const saving = ref(false)
  const testing = ref(false)
  const rows = ref<CollectRow[]>([])
  const selectedKeys = ref<number[]>([])
  const drawerOpen = ref(false)
  const pageTitle = computed(() => transformI18n(route.meta?.title as string) || t('views.collect.customApi'))

  const pager = reactive({ page: 1, limit: 100, total: 0 })

  const editModel = reactive({
    collect_id: 0,
    collect_name: '',
    collect_url: '',
    collect_param: '',
    collect_type: 1,
    collect_mid: 1,
    collect_opt: 0,
    collect_filter: 0,
    collect_filter_from: '',
    collect_filter_year: '',
    collect_sync_pic_opt: 0,
    collect_urlrole: 0,
  })

  const columns = computed(() => [
    { title: 'ID', dataIndex: 'collect_id', key: 'collect_id', width: 72 },
    { title: t('views.collect.apiType'), key: 'collect_type', width: 90 },
    { title: t('views.collect.k14871a'), key: 'collect_mid', width: 90 },
    { title: t('views.collect.k03cfca'), key: 'collect_name' },
    { title: t('views.common.action'), key: 'action', width: 120, fixed: 'right' as const },
  ])

  const pagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.limit,
    total: pager.total,
    showSizeChanger: true,
    showTotal: (n) => t('views.collect.totalCount', { n }),
  }))

  const rowSelection = computed(() => ({
    selectedRowKeys: selectedKeys.value,
    onChange: (keys: (string | number)[]) => {
      selectedKeys.value = keys.map((k) => Number(k))
    },
  }))

  function moduleBase() {
    return `/mac/${String(route.meta?.moduleKey || '9')}`
  }

  function goBinding(record: CollectRow) {
    router.push({ path: `${moduleBase()}/collect/binding`, query: { id: String(record.collect_id) } })
  }

  /** 浏览远端条目并按所选/本类/今日/全部采集（v10 资源站列表点名称进入的 ac=list 页） */
  function goBrowse(record: CollectRow) {
    router.push({ path: `${moduleBase()}/collect/browse`, query: { id: String(record.collect_id) } })
  }

  function goRun(record: CollectRow) {
    router.push({ path: `${moduleBase()}/collect/run`, query: { id: String(record.collect_id) } })
  }

  const resumable = ref<ResumableRun[]>([])
  const resumingId = ref(0)

  async function loadResumable() {
    try {
      resumable.value = await fetchResumableRuns()
    } catch {
      resumable.value = []
    }
  }

  /** 从断点页的下一页继续（沿用原运行），然后进入该资源站的运行页看进度 */
  async function resume(run: ResumableRun) {
    resumingId.value = run.id
    try {
      await resumeCollectRun(run.id)
      message.success(t('views.collect.resumeOk'))
      router.push({ path: `${moduleBase()}/collect/run`, query: { id: String(run.collect_id) } })
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
      await loadResumable()
    } finally {
      resumingId.value = 0
    }
  }

  async function load() {
    loadResumable()
    loading.value = true
    try {
      const data = await fetchCollectList({ page: pager.page, limit: pager.limit })
      rows.value = data.list || []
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

  function onTableChange(pag: TablePaginationConfig) {
    pager.page = pag.current || 1
    pager.limit = pag.pageSize || pager.limit
    load()
  }

  function resetDrawer() {
    editModel.collect_id = 0
    editModel.collect_name = ''
    editModel.collect_url = ''
    editModel.collect_param = ''
    editModel.collect_type = 1
    editModel.collect_mid = 1
    editModel.collect_opt = 0
    editModel.collect_filter = 0
    editModel.collect_filter_from = ''
    editModel.collect_filter_year = ''
    editModel.collect_sync_pic_opt = 0
    editModel.collect_urlrole = 0
  }

  function openCreate() {
    resetDrawer()
    drawerOpen.value = true
  }

  async function openEdit(record: CollectRow) {
    const data = await fetchCollectInfo(record.collect_id)
    const info = data.info || {}
    editModel.collect_id = Number(info.collect_id || record.collect_id)
    editModel.collect_name = String(info.collect_name || '')
    editModel.collect_url = String(info.collect_url || '')
    editModel.collect_param = String(info.collect_param || '')
    editModel.collect_type = Number(info.collect_type || 1)
    editModel.collect_mid = Number(info.collect_mid || 1)
    editModel.collect_opt = Number(info.collect_opt ?? 0)
    editModel.collect_filter = Number(info.collect_filter ?? 0)
    editModel.collect_filter_from = String(info.collect_filter_from || '')
    editModel.collect_filter_year = String(info.collect_filter_year || '')
    editModel.collect_sync_pic_opt = Number(info.collect_sync_pic_opt ?? 0)
    editModel.collect_urlrole = Number(info.collect_urlrole ?? 0)
    drawerOpen.value = true
  }

  /** 测试表单里的地址（未保存也可以，v10 `Collect::test()`），按探测到的格式回填接口类型 */
  async function testUrl() {
    if (!editModel.collect_url.trim()) {
      message.warning(t('views.collect.pleaseFillNameApiAddress'))
      return
    }
    testing.value = true
    try {
      const res = await probeCollectUrl({
        url: editModel.collect_url,
        param: editModel.collect_param,
        mid: Number(editModel.collect_mid),
        collectId: editModel.collect_id || undefined,
      })
      editModel.collect_type = res.type
      message.success(t('views.collect.probeOkHint', { type: collectTypeLabel(res.type), n: res.total }))
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.collect.testFailed'))
    } finally {
      testing.value = false
    }
  }

  async function submitDrawer() {
    if (!editModel.collect_name.trim() || !editModel.collect_url.trim()) {
      message.warning(t('views.collect.pleaseFillNameApiAddress'))
      return
    }
    saving.value = true
    try {
      await saveCollect({ ...editModel })
      message.success(t('views.common.saveSuccess'))
      drawerOpen.value = false
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
    } finally {
      saving.value = false
    }
  }

  function removeOne(record: CollectRow) {
    Modal.confirm({
      title: t('views.collect.k84e435'),
      onOk: async () => {
        await deleteCollects(record.collect_id)
        message.success(t('views.common.deleteSuccess'))
        await load()
      },
    })
  }

  function batchRemove() {
    Modal.confirm({
      title: t('views.collect.confirmDeleteSelected', { n: selectedKeys.value.length }),
      onOk: async () => {
        await deleteCollects(selectedKeys.value)
        message.success(t('views.common.deleteSuccess'))
        await load()
      },
    })
  }

  function clearBind() {
    Modal.confirm({
      title: t('views.collect.k55244a'),
      onOk: async () => {
        await clearCollectBind()
        message.success(t('views.collect.k050595'))
      },
    })
  }

  onMounted(load)
</script>

<style scoped>
  .mac-collect__toolbar {
    display: flex;
    flex-direction: column;
    gap: 12px;
    margin-bottom: 16px;
  }

  .mac-collect__name {
    font-weight: 500;
  }

  .mac-collect__url {
    color: rgba(0, 0, 0, 0.45);
    font-size: 12px;
  }

  .mac-collect__danger {
    color: #ff4d4f;
  }

  .mac-collect__resumable {
    margin-bottom: 12px;
  }

  .mac-collect__resumable-item {
    display: flex;
    align-items: center;
    gap: 8px;
  }
</style>
