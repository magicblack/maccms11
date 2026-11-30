<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <div class="mac-collect-browse__toolbar mac-flex-wrap mac-flex-wrap--8">
      <a-button @click="goBack">{{ $t('views.collect.run.backApiList') }}</a-button>
      <a-input-search
        v-model:value="keyword"
        :placeholder="$t('views.collect.browse.keyword')"
        allow-clear
        style="width: 260px"
        data-testid="collect-browse-wd"
        @search="search"
      />
    </div>

    <div class="mac-collect-browse__body">
      <div class="mac-collect-browse__types" data-testid="collect-browse-types">
        <div
          class="mac-collect-browse__type"
          :class="{ 'is-active': !currentType }"
          data-testid="collect-browse-type-all"
          @click="selectType('')"
        >
          {{ $t('views.collect.browse.allTypes') }}
        </div>
        <div
          v-for="cat in categories"
          :key="cat.id"
          class="mac-collect-browse__type"
          :class="{ 'is-active': currentType === cat.id }"
          :data-testid="`collect-browse-type-${cat.id}`"
        >
          <span class="mac-collect-browse__type-name" @click="selectType(cat.id)">{{ cat.name }}</span>
          <a-select
            :value="cat.type_id ?? undefined"
            size="small"
            :placeholder="$t('views.collect.browse.bind')"
            :options="typeOptions"
            :class="{ 'is-unbound': cat.type_id == null }"
            style="width: 120px"
            :data-testid="`collect-browse-bind-${cat.id}`"
            @change="(v: unknown) => bindType(cat, Number(v))"
          />
        </div>
      </div>

      <div class="mac-collect-browse__main">
        <a-table
          data-testid="collect-browse-table"
          :columns="columns"
          :data-source="items"
          :pagination="pagination"
          :row-selection="rowSelection"
          row-key="remote_id"
          size="small"
          @change="onTableChange"
        >
          <template #bodyCell="{ column, record }">
            <template v-if="column.key === 'type'">
              {{ record.remote_type_name }}
              <a-tag v-if="record.bound_type_id == null" color="orange" class="mac-collect-browse__unbound">
                {{ $t('views.collect.browse.unbound') }}
              </a-tag>
            </template>
          </template>
        </a-table>

        <div class="mac-flex-wrap mac-flex-wrap--8">
          <a-button
            type="primary"
            :disabled="!selectedKeys.length"
            :loading="starting"
            data-testid="collect-browse-run-selected"
            @click="run({ ac: 'ids', ids: selectedKeys })"
          >
            {{ $t('views.collect.browse.collectSelected') }}
          </a-button>
          <a-button
            :disabled="!currentType"
            :loading="starting"
            data-testid="collect-browse-run-type"
            @click="run({ ac: 'all', t: Number(currentType) })"
          >
            {{ $t('views.collect.browse.collectType') }}
          </a-button>
          <a-button :loading="starting" data-testid="collect-browse-run-today" @click="run(withFilters({ ac: 'hours', h: 24 }))">
            {{ $t('views.collect.browse.collectToday') }}
          </a-button>
          <a-button :loading="starting" data-testid="collect-browse-run-all" @click="run(withFilters({ ac: 'all' }))">
            {{ $t('views.collect.browse.collectAll') }}
          </a-button>
        </div>
      </div>
    </div>
  </MacPageShell>
</template>

<script setup lang="ts">
  import { computed, onMounted, reactive, ref } from 'vue'
  import { useRoute, useRouter } from 'vue-router'
  import { message } from 'ant-design-vue'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import type { CollectRunStartRequest } from '@/api/generated/models/collectRunStartRequest'
  import {
    bindCollectCategories,
    fetchCollectInfo,
    fetchRemoteItems,
    startCollectRun,
    type RemoteBrowseCategory,
    type RemoteBrowseItem,
  } from '@/api/collect'
  import { useI18n, transformI18n } from '@/hooks/useI18n'

  /**
   * 资源站远端条目浏览：
   * 远端分类侧栏（点击即按 `t` 过滤、就地绑定只列本模块分类）、关键词、分页、勾选；
   * 采集所选（ac=ids）、采集本类（t）、采集今日（ac=hours&h=24，带当前分类与关键词）、采集全部（带当前分类与关键词）。
   */
  defineOptions({ name: 'CollectBrowsePage' })

  const { t } = useI18n()
  const route = useRoute()
  const router = useRouter()

  const collectId = computed(() => Number(route.query.id || 0))
  const collectName = ref('')
  const loading = ref(false)
  const starting = ref(false)
  const keyword = ref('')
  const currentType = ref('')
  const appliedWd = ref('')
  const categories = ref<RemoteBrowseCategory[]>([])
  const items = ref<RemoteBrowseItem[]>([])
  const localTypes = ref<Array<{ id: number; name: string; pid: number }>>([])
  const selectedKeys = ref<string[]>([])
  const pager = reactive({ page: 1, total: 0, pageSize: 20 })

  const pageTitle = computed(
    () => `${transformI18n(route.meta?.title as string) || t('views.collect.browse.title')}${collectName.value ? ` · ${collectName.value}` : ''}`,
  )

  const columns = computed(() => [
    { title: t('views.collect.browse.name'), dataIndex: 'name', key: 'name' },
    { title: t('views.collect.browse.type'), key: 'type', width: 200 },
    { title: t('views.collect.browse.extra'), dataIndex: 'extra', key: 'extra', width: 160 },
    { title: t('views.collect.browse.time'), dataIndex: 'time', key: 'time', width: 170 },
  ])

  /** 就地绑定的下拉：服务端只返回与资源站同 mid 的本站分类，子分类缩进显示 */
  const typeOptions = computed(() => {
    const byPid = new Map<number, Array<{ id: number; name: string; pid: number }>>()
    for (const row of localTypes.value) {
      const list = byPid.get(row.pid) || []
      list.push(row)
      byPid.set(row.pid, list)
    }
    const known = new Set(localTypes.value.map((row) => row.id))
    const out: Array<{ label: string; value: number }> = []
    const walk = (pid: number, depth: number) => {
      for (const row of byPid.get(pid) || []) {
        out.push({ label: `${'　'.repeat(depth)}${row.name}`, value: row.id })
        walk(row.id, depth + 1)
      }
    }
    walk(0, 0)
    for (const row of localTypes.value) {
      if (row.pid !== 0 && !known.has(row.pid)) out.push({ label: row.name, value: row.id })
    }
    return out
  })

  const pagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.pageSize,
    total: pager.total,
    showSizeChanger: false,
    showTotal: (n) => t('views.collect.totalCount', { n }),
  }))

  const rowSelection = computed(() => ({
    selectedRowKeys: selectedKeys.value,
    onChange: (keys: (string | number)[]) => {
      selectedKeys.value = keys.map((k) => String(k))
    },
  }))

  function moduleBase() {
    return `/mac/${String(route.meta?.moduleKey || '9')}`
  }

  function goBack() {
    router.push(`${moduleBase()}/collect/index`)
  }

  async function load() {
    if (!collectId.value) return
    loading.value = true
    try {
      const data = await fetchRemoteItems(collectId.value, { pg: pager.page, t: currentType.value, wd: appliedWd.value })
      categories.value = data.categories
      items.value = data.items
      localTypes.value = data.local_types
      pager.total = data.pagination.total
      // 远端每页条数由资源站决定，按「总数 / 总页数」还原，翻页才能对上远端的 pg
      const { total, pagecount } = data.pagination
      pager.pageSize = pagecount > 0 && total > 0 ? Math.max(1, Math.ceil(total / pagecount)) : pager.pageSize
      selectedKeys.value = []
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  function selectType(id: string) {
    currentType.value = id
    pager.page = 1
    load()
  }

  function search() {
    appliedWd.value = keyword.value.trim()
    pager.page = 1
    load()
  }

  function onTableChange(pag: TablePaginationConfig) {
    pager.page = pag.current || 1
    load()
  }

  /** 「采集今日」「采集全部」带上当前分类与关键词（v10 按钮链接带 `$p1_str`） */
  function withFilters(body: CollectRunStartRequest): CollectRunStartRequest {
    const out = { ...body }
    if (currentType.value) out.t = Number(currentType.value)
    if (appliedWd.value) out.wd = appliedWd.value
    return out
  }

  async function run(body: CollectRunStartRequest) {
    starting.value = true
    try {
      await startCollectRun(collectId.value, body)
      message.success(t('views.collect.browse.runStarted'))
      router.push({ path: `${moduleBase()}/collect/run`, query: { id: String(collectId.value) } })
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
    } finally {
      starting.value = false
    }
  }

  async function bindType(cat: RemoteBrowseCategory, typeId: number) {
    if (!typeId) return
    try {
      await bindCollectCategories(collectId.value, { [cat.id]: typeId })
      cat.type_id = typeId
      for (const row of items.value) {
        if (row.remote_type_id === cat.id) row.bound_type_id = typeId
      }
      message.success(t('views.common.saveSuccess'))
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
    }
  }

  onMounted(async () => {
    if (!collectId.value) {
      message.warning(t('views.collect.binding.ke3a2ef'))
      return
    }
    try {
      collectName.value = String((await fetchCollectInfo(collectId.value)).info.collect_name || '')
    } catch {
      collectName.value = ''
    }
    await load()
  })
</script>

<style lang="less" scoped>
  .mac-collect-browse__toolbar {
    margin-bottom: 12px;
  }

  .mac-collect-browse__body {
    display: flex;
    gap: 16px;
    align-items: flex-start;
  }

  .mac-collect-browse__types {
    flex: 0 0 240px;
    max-height: 70vh;
    overflow-y: auto;
  }

  .mac-collect-browse__type {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    padding: 4px 8px;
    border-radius: 4px;
    cursor: pointer;

    &.is-active {
      background: #e6f4ff;
      color: #1677ff;
    }
  }

  .mac-collect-browse__type-name {
    flex: 1;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  .mac-collect-browse__main {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 12px;
  }

  .mac-collect-browse__unbound {
    margin-left: 4px;
  }

  .is-unbound :deep(.ant-select-selector) {
    border-color: #fa8c16;
  }
</style>
