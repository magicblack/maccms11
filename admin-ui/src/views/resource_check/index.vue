<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <div class="mac-rc__toolbar">
      <div class="mac-flex-wrap mac-rc__filters">
        <a-select
          v-model:value="filters.date"
          allow-clear
          :placeholder="$t('views.resource_check.date')"
          style="width: 150px"
          :options="dateOptions"
          data-testid="rc-filter-date"
          @change="search"
        />
        <a-select
          v-model:value="filters.module"
          allow-clear
          :placeholder="$t('views.resource_check.module')"
          style="width: 130px"
          :options="moduleOptions"
          data-testid="rc-filter-module"
          @change="onModuleChange"
        />
        <a-select
          v-model:value="filters.kind"
          allow-clear
          :placeholder="$t('views.resource_check.kind')"
          style="width: 150px"
          :options="kindOptions"
          data-testid="rc-filter-kind"
          @change="search"
        />
        <a-input
          v-model:value="filters.id"
          allow-clear
          placeholder="ID"
          style="width: 100px"
          data-testid="rc-filter-id"
          @press-enter="search"
        />
        <a-input
          v-model:value="filters.wd"
          allow-clear
          :placeholder="$t('views.resource_check.wd')"
          style="width: 180px"
          data-testid="rc-filter-wd"
          @press-enter="search"
        />
        <a-button type="primary" data-testid="rc-search-btn" @click="search">{{ $t('views.common.search') }}</a-button>
      </div>
      <div class="mac-flex-wrap">
        <a-button data-testid="rc-link-vod" @click="goList('vod')">{{ $t('views.resource_check.listVod') }}</a-button>
        <a-button data-testid="rc-link-art" @click="goList('art')">{{ $t('views.resource_check.listArt') }}</a-button>
        <a-button data-testid="rc-link-manga" @click="goList('manga')">{{ $t('views.resource_check.listManga') }}</a-button>
      </div>
    </div>

    <div v-if="meta.progress" class="mac-rc__progress" data-testid="rc-progress">{{ meta.progress }}</div>

    <div v-if="record" class="mac-rc__record" data-testid="rc-record">
      <b>#{{ record.id }} {{ record.name }}</b>
      <a-tag>{{ stateLabel(record.check_state) }}</a-tag>
      <span>{{ $t('views.common.status') }}: {{ record.status }}</span>
      <span v-if="record.check_reason" class="mac-rc__reason">{{ record.check_reason }}</span>
      <a-button
        v-if="record.check_state >= 2"
        size="small"
        type="primary"
        data-testid="rc-record-enable"
        @click="toggleOne('enable', record.id)"
      >
        {{ $t('views.resource_check.btnEnable') }}
      </a-button>
      <a-button
        v-if="record.check_state < 3"
        size="small"
        danger
        data-testid="rc-record-disable"
        @click="toggleOne('disable', record.id)"
      >
        {{ $t('views.resource_check.btnDisable') }}
      </a-button>
    </div>

    <a-table
      data-testid="rc-table"
      :columns="columns"
      :data-source="rows"
      :pagination="pagination"
      row-key="id"
      size="small"
      :scroll="{ x: 1100 }"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record: row }">
        <template v-if="column.key === 'time'">{{ formatTime(row.created_at) }}</template>
        <template v-else-if="column.key === 'module'">{{ moduleLabel(row.module) }}</template>
        <template v-else-if="column.key === 'kind'">
          <a-tag :color="kindColor(row.kind)">{{ kindLabel(row.kind) }}</a-tag>
        </template>
        <template v-else-if="column.key === 'content'">
          <a @click="openContent(row.module, row.content_id)">#{{ row.content_id }} {{ row.name }}</a>
        </template>
        <template v-else-if="column.key === 'action'">
          <!-- 照 v10：只有停用类日志（disable / admin_disable / fail）行内给「启用」 -->
          <a
            v-if="row.content_id > 0 && ROW_ENABLE_KINDS.includes(row.kind) && isCheckableModule(row.module)"
            data-testid="rc-row-enable"
            @click="toggleOne('enable', row.content_id, row.module)"
          >{{ $t('views.resource_check.btnEnable') }}</a>
        </template>
      </template>
    </a-table>
  </MacPageShell>
</template>

<script setup lang="ts">
  import { computed, onMounted, reactive, ref } from 'vue'
  import { useI18n } from 'vue-i18n'
  import { useRoute, useRouter } from 'vue-router'
  import { useMenuStore } from '@/store/modules/menu'
  import { message } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import {
    disableResourceCheck,
    enableResourceCheck,
    fetchResourceCheckLogs,
    fetchResourceCheckMeta,
    fetchResourceCheckRecord,
    RESOURCE_CHECK_MID,
    isCheckableModule,
    type ResourceCheckKind,
    type ResourceCheckLogModule,
    type ResourceCheckLogRow,
    type ResourceCheckMeta,
    type ResourceCheckModule,
    type ResourceCheckRecord,
  } from '@/api/resource_check'

  const { t } = useI18n()
  const route = useRoute()
  const router = useRouter()
  const menuStore = useMenuStore()

  const ROW_ENABLE_KINDS: ResourceCheckKind[] = ['disable', 'admin_disable', 'fail']
  const pageTitle = computed(() => t('views.resource_check.title'))

  const loading = ref(false)
  const rows = ref<ResourceCheckLogRow[]>([])
  const total = ref(0)
  const page = ref(1)
  const perPage = ref(50)
  const meta = reactive<ResourceCheckMeta>({ dates: [], modules: [], progress: '' })
  const record = ref<ResourceCheckRecord | null>(null)

  const filters = reactive({
    // ：列表行「日志」带 date='' 表示不限日期；缺省仍默认今天
    date: route.query.date !== undefined ? String(route.query.date) : today(),
    module: (route.query.module as string) || undefined,
    kind: (route.query.kind as string) || undefined,
    id: (route.query.id as string) || '',
    wd: (route.query.wd as string) || '',
  })

  function today() {
    const d = new Date()
    const p = (n: number) => String(n).padStart(2, '0')
    return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}`
  }

  const dateOptions = computed(() => {
    const set = new Set<string>(meta.dates)
    if (filters.date) set.add(filters.date)
    return [...set].map((d) => ({ label: d, value: d }))
  })
  const moduleOptions = computed(() =>
    (meta.modules.length ? meta.modules : (['vod', 'manga', 'art', 'actor', 'role', 'website'] as const)).map((m) => ({
      label: moduleLabel(m),
      value: m,
    })),
  )
  const kindOptions = computed(() =>
    (['disable', 'admin_disable', 'fail', 'partial', 'enable', 'recollect', 'summary'] as const).map((k) => ({
      label: kindLabel(k),
      value: k,
    })),
  )

  const columns = computed(() => [
    { title: t('views.resource_check.colTime'), key: 'time', width: 160 },
    { title: t('views.resource_check.colModule'), key: 'module', width: 90 },
    { title: t('views.resource_check.colKind'), key: 'kind', width: 110 },
    { title: t('views.resource_check.colContent'), key: 'content', width: 240 },
    { title: t('views.resource_check.colMsg'), dataIndex: 'msg', key: 'msg' },
    { title: t('views.common.action'), key: 'action', width: 120 },
  ])

  const pagination = computed(() => ({
    current: page.value,
    pageSize: perPage.value,
    total: total.value,
    showSizeChanger: true,
    pageSizeOptions: ['20', '50', '100'],
  }))

  function moduleLabel(m: string) {
    return t(`views.resource_check.m_${m}`)
  }
  function kindLabel(k: string) {
    return t(`views.resource_check.kind_${k}`)
  }
  function kindColor(k: string) {
    if (k === 'disable' || k === 'admin_disable') return 'red'
    if (k === 'fail') return 'orange'
    if (k === 'partial') return 'default'
    if (k === 'summary') return 'blue'
    return 'green'
  }
  function stateLabel(s: number) {
    return t(`views.resource_check.st_${s}`)
  }
  function formatTime(v: string) {
    return v ? v.replace('T', ' ').slice(0, 19) : '—'
  }

  async function loadMeta() {
    Object.assign(meta, await fetchResourceCheckMeta())
  }

  async function load() {
    loading.value = true
    try {
      const res = await fetchResourceCheckLogs({
        page: page.value,
        per_page: perPage.value,
        date: filters.date === undefined ? '' : filters.date,
        module: filters.module,
        kind: filters.kind,
        id: filters.id,
        wd: filters.wd,
      })
      rows.value = res.items
      total.value = res.total
      await loadRecord()
    } finally {
      loading.value = false
    }
  }

  async function loadRecord() {
    record.value = null
    const id = Number(filters.id)
    const mod = filters.module
    // 演员/角色/网址没有检测列（只写日志），不查当前状态
    if (!isCheckableModule(mod) || !id) return
    try {
      record.value = await fetchResourceCheckRecord(mod, id)
    } catch {
      record.value = null
    }
  }

  function search() {
    page.value = 1
    void load()
  }
  function onModuleChange() {
    search()
  }
  function onTableChange(pag: { current?: number; pageSize?: number }) {
    page.value = pag.current || 1
    perPage.value = pag.pageSize || 50
    void load()
  }

  /* 列表页挂在 /mac/{组 id}/{mod}/data：组 id 从菜单里按 controller 查 */
  function goList(mod: ResourceCheckModule) {
    const group = menuStore.modules.find((m) => m.items.some((it) => it.controller === mod && it.action === 'data'))
    if (!group) return
    router.push({ path: `/mac/${group.id}/${mod}/data` })
  }
  function openContent(mod: ResourceCheckLogModule, id: number) {
    filters.module = mod
    filters.id = String(id)
    filters.date = undefined as unknown as string
    search()
  }

  function midOf(mod?: string): 1 | 2 | 12 {
    const m = (mod || filters.module || 'vod') as ResourceCheckModule
    return RESOURCE_CHECK_MID[m]
  }

  async function toggleOne(act: 'enable' | 'disable', id: number, mod?: string) {
    const mid = midOf(mod)
    if (act === 'enable') {
      // 照 v10 弹窗：启用原因可选，点取消不提交
      const reason = window.prompt(t('views.resource_check.reasonPhOptional'), '')
      if (reason === null) return
      const n = await enableResourceCheck(mid, [id], reason.trim())
      message.success(t('views.resource_check.enableOk', { n }))
      await load()
      return
    }
    const reason = window.prompt(t('views.resource_check.reasonPhRequired'), '')
    if (reason === null) return
    if (!reason.trim()) {
      message.error(t('views.resource_check.reasonRequired'))
      return
    }
    const n = await disableResourceCheck(mid, [id], reason.trim())
    message.success(t('views.resource_check.disableOk', { n }))
    await load()
  }

  onMounted(async () => {
    await loadMeta()
    if (route.query.id && !route.query.date) {
      filters.date = undefined as unknown as string
    }
    await load()
  })
</script>

<style scoped>
  .mac-rc__toolbar {
    display: flex;
    flex-wrap: wrap;
    gap: 12px;
    justify-content: space-between;
    margin-bottom: 12px;
  }
  .mac-rc__filters {
    gap: 8px;
  }
  .mac-rc__progress,
  .mac-rc__record {
    background: #fff;
    border: 1px solid #e6e6e6;
    border-radius: 6px;
    padding: 8px 14px;
    margin-bottom: 10px;
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    align-items: center;
  }
  .mac-rc__reason {
    color: #ff5722;
  }
</style>
