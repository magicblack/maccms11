<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <div class="mac-website__toolbar">
      <div class="mac-flex-wrap mac-website__filters">
        <a-select
          v-model:value="filters.type"
          allow-clear
          :placeholder="$t('views.website.category')"
          style="width: 150px"
          :options="typeOptions"
          data-testid="website-filter-type"
        />
        <a-select
          v-model:value="filters.status"
          allow-clear
          :placeholder="$t('views.common.status')"
          style="width: 120px"
          :options="WEBSITE_STATUS_OPTIONS"
          :disabled="metaLocked.status"
          data-testid="website-filter-status"
        />
        <a-select
          v-model:value="filters.lock"
          allow-clear
          :placeholder="$t('views.website.lock')"
          style="width: 120px"
          :options="WEBSITE_LOCK_OPTIONS"
          :disabled="metaLocked.lock"
          data-testid="website-filter-lock"
        />
        <a-select
          v-model:value="filters.level"
          allow-clear
          :placeholder="$t('views.website.recommend')"
          style="width: 120px"
          :options="WEBSITE_LEVEL_OPTIONS"
          data-testid="website-filter-level"
        />
        <a-select
          v-model:value="filters.pic"
          allow-clear
          :placeholder="$t('views.website.image')"
          style="width: 120px"
          :options="WEBSITE_PIC_OPTIONS"
          data-testid="website-filter-pic"
        />
        <a-select
          v-model:value="filters.order"
          allow-clear
          :placeholder="$t('views.common.sort')"
          style="width: 130px"
          :options="WEBSITE_ORDER_OPTIONS"
          data-testid="website-filter-order"
        />
        <a-input
          v-model:value="filters.wd"
          allow-clear
          :placeholder="$t('views.website.searchName')"
          style="width: 220px"
          data-testid="website-search-input"
          @press-enter="search"
        />
        <a-button type="primary" data-testid="website-search-btn" @click="search">{{ $t('views.common.search') }}</a-button>
      </div>

      <div class="mac-flex-wrap mac-website__actions">
        <ImageLocalizeButton :mid="11" testid-prefix="website" />
        <a-button data-testid="website-visit-log-btn" @click="openVisitLog('')">{{ $t('views.website.visitLog') }}</a-button>
        <a-button type="primary" data-testid="website-add-btn" @click="goCreate">
          <template #icon><PlusOutlined /></template>
          {{ $t('views.common.add') }}
        </a-button>
        <a-button danger data-testid="website-batch-del-btn" :disabled="!selectedKeys.length" @click="batchRemove">
          {{ $t('views.website.deleteCheck') }}
        </a-button>
        <a-select
          :placeholder="$t('views.website.batchRecommend')"
          style="width: 140px"
          :disabled="!selectedKeys.length"
          :options="WEBSITE_LEVEL_OPTIONS"
          @change="(v: number) => batchLevel(v)"
        />
        <a-button :disabled="!selectedKeys.length" @click="batchStatus('1')">{{ $t('views.website.auditPass') }}</a-button>
        <a-button :disabled="!selectedKeys.length" @click="batchStatus('0')">{{ $t('views.website.cancelAudit') }}</a-button>
        <a-dropdown>
          <a-button data-testid="website-repeat-del-btn">{{ $t('views.website.repeatDelete') }}</a-button>
          <template #overlay>
            <a-menu @click="onRepeatMenuClick">
              <a-menu-item key="min" data-testid="website-repeat-del-min">{{ $t('views.website.repeatKeepMin') }}</a-menu-item>
              <a-menu-item key="max" data-testid="website-repeat-del-max">{{ $t('views.website.repeatKeepMax') }}</a-menu-item>
            </a-menu>
          </template>
        </a-dropdown>
      </div>
    </div>

    <a-table
      data-testid="website-table"
      :columns="columns"
      :data-source="rows"
      :pagination="pagination"
      :row-selection="rowSelection"
      row-key="website_id"
      size="small"
      :scroll="{ x: 1200 }"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'website_name'">
          <div class="mac-list-page__name-cell">
            <span
              v-if="typeLabel(record.type_id)"
              class="mac-list-page__type-pill"
              :title="typeLabel(record.type_id)"
            >
              {{ typeLabel(record.type_id) }}
            </span>
            <a
              class="mac-list-page__name-text"
              :href="record.website_jumpurl"
              target="_blank"
              rel="noopener noreferrer"
            >
              {{ record.website_name }}
            </a>
            <a-tag v-if="Number(record.website_status) === 0" color="red">{{ $t('views.website.unAudit') }}</a-tag>
            <a-tag v-if="Number(record.website_lock) === 1" color="orange">{{ $t('views.website.lock') }}</a-tag>
          </div>
        </template>
        <template v-else-if="column.key === 'website_level'">
          <a-tag color="orange">{{ record.website_level }}</a-tag>
        </template>
        <template v-else-if="column.key === 'ismake'">
          <a-tag :color="Number(record.ismake) === 1 ? 'green' : 'default'">
            {{ Number(record.ismake) === 1 ? 'Y' : 'N' }}
          </a-tag>
        </template>
        <template v-else-if="column.key === 'website_time'">
          {{ formatTime(record.website_time) }}
        </template>
        <template v-else-if="column.key === 'action'">
          <a-space size="small">
            <a
              v-if="asRow(record).website_jumpurl"
              :data-testid="`website-backcheck-${asRow(record).website_id}`"
              @click="checkBackLink(asRow(record))"
              >{{ backChecking === asRow(record).website_id ? '…' : $t('views.link.backCheckRun') }}</a
            >
            <a
              v-if="asRow(record).website_jumpurl"
              :data-testid="`website-referer-${asRow(record).website_id}`"
              @click="openVisitLog(jumpHost(asRow(record).website_jumpurl))"
              >{{ $t('views.website.referer') }}</a
            >
            <a @click="goEdit(asRow(record))">{{ $t('views.common.edit') }}</a>
            <a class="mac-website__danger" @click="removeOne(asRow(record))">{{ $t('views.common.delete') }}</a>
          </a-space>
        </template>
      </template>
    </a-table>

    <!-- 来路访问记录 -->
    <a-drawer
      v-model:open="visitLogOpen"
      :title="$t('views.website.visitLog')"
      width="1040"
      destroy-on-close
    >
      <VisitLogPanel :referer="visitLogReferer" />
    </a-drawer>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref, watch } from 'vue'
  import { useRoute, useRouter } from 'vue-router'
  import { Modal, message } from 'ant-design-vue'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import { PlusOutlined } from '@ant-design/icons-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import ImageLocalizeButton from '@/components/imageLocalize/ImageLocalizeButton.vue'
  import VisitLogPanel from '@/components/visit/VisitLogPanel.vue'
  import {
    WEBSITE_LEVEL_OPTIONS,
    WEBSITE_LOCK_OPTIONS,
    WEBSITE_ORDER_OPTIONS,
    WEBSITE_PIC_OPTIONS,
    WEBSITE_STATUS_OPTIONS,
    deleteWebsites,
    fetchWebsiteList,
    parseWebsiteMacParam,
    patchWebsiteField,
    type WebsiteRow,
    type WebsiteTypeTreeNode,
  } from '@/api/website'
  import { adminWebsiteCheckBackLink, adminWebsiteDeleteRepeats } from '@/api/generated/endpoints/admin-website'
  import { ApiError } from '@/adapters/http'
  import { listTypeLabel } from '@/composables/useVodTypeOptions'
  import { websiteRouteBase, websiteTypeOptions } from './websiteForm'
  import { useI18n, transformI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'WebsiteIndexPage' })

  const route = useRoute()
  const router = useRouter()
  const loading = ref(false)
  const rows = ref<WebsiteRow[]>([])
  const selectedKeys = ref<number[]>([])
  const typeTree = ref<WebsiteTypeTreeNode[]>([])

  const pageTitle = computed(() => transformI18n(route.meta?.title as string) || t('views.website.urlData'))

  const filters = reactive({
    type: undefined as string | undefined,
    status: undefined as string | undefined,
    lock: undefined as string | undefined,
    repeat: undefined as string | undefined,
    level: undefined as string | undefined,
    pic: undefined as string | undefined,
    order: undefined as string | undefined,
    wd: '',
  })

  const metaLocked = reactive({
    status: false,
    lock: false,
  })

  const pager = reactive({ page: 1, limit: 20, total: 0 })

  /* 来路访问记录抽屉：v10 每行「来路」带 `wd=<jump_url 的域名>` 打开 `visit/index` */
  const visitLogOpen = ref(false)
  const visitLogReferer = ref('')
  function openVisitLog(referer: string) {
    visitLogReferer.value = referer
    visitLogOpen.value = true
  }
  function jumpHost(url: string | undefined): string {
    try {
      return new URL(String(url || '')).host
    } catch {
      return ''
    }
  }

  const columns = computed(() => [
    { title: 'ID', dataIndex: 'website_id', key: 'website_id', width: 72 },
    { title: t('views.common.name'), key: 'website_name', width: 260 },
    { title: 'URL', dataIndex: 'website_jumpurl', key: 'website_jumpurl', ellipsis: true },
    { title: t('views.website.popularity'), dataIndex: 'website_hits', key: 'website_hits', width: 80 },
    { title: t('views.website.k19906d'), dataIndex: 'website_referer', key: 'website_referer', width: 80 },
    { title: t('views.website.recommend'), key: 'website_level', width: 72 },
    { title: t('views.website.k9c5c5c'), key: 'ismake', width: 72 },
    { title: t('views.website.updateTime'), key: 'website_time', width: 160 },
    { title: t('views.common.action'), key: 'action', width: 160, fixed: 'right' as const },
  ])

  const typeOptions = computed(() => websiteTypeOptions(typeTree.value))

  function typeLabel(typeId: number | string | undefined) {
    return listTypeLabel(typeOptions.value, typeId)
  }

  const pagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.limit,
    total: pager.total,
    showSizeChanger: true,
    showTotal: (total) => t('views.website.totalCount', { count: total }),
  }))

  const rowSelection = computed(() => ({
    selectedRowKeys: selectedKeys.value,
    onChange: (keys: (string | number)[]) => {
      selectedKeys.value = keys.map((k) => Number(k))
    },
  }))

  function applyRouteMeta() {
    const preset = parseWebsiteMacParam(route.meta.macParam as string)
    metaLocked.status = false
    metaLocked.lock = false

    filters.type = preset.type || undefined
    filters.status = preset.status !== undefined ? String(preset.status) : undefined
    filters.lock = preset.lock !== undefined ? String(preset.lock) : undefined
    filters.pic = preset.pic || undefined
    filters.repeat = preset.repeat === '1' ? '1' : undefined

    if (preset.status !== undefined) metaLocked.status = true
    if (preset.lock !== undefined) metaLocked.lock = true
  }

  function goCreate() {
    router.push(`${websiteRouteBase(route.meta?.moduleKey)}/website/info`)
  }

  /** 表格插槽给出的 record 是宽松类型，这里收敛成行类型 */
  const asRow = (record: unknown) => record as WebsiteRow

  function goEdit(record: WebsiteRow) {
    router.push({
      path: `${websiteRouteBase(route.meta?.moduleKey)}/website/info`,
      query: { id: String(record.website_id) },
    })
  }

  function formatTime(ts?: number) {
    if (!ts) return '-'
    const d = new Date(ts * 1000)
    const pad = (n: number) => String(n).padStart(2, '0')
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}`
  }

  async function load() {
    loading.value = true
    try {
      // 阶段 18R：筛选参数在 api 层落成服务端契约名——「状态」→ `audit`、
      // 「锁定」→ `status`、分类 `type` → `type_id`、排序 `order` 走枚举映射。
      // `repeat` 只由「重名网址数据」菜单的 macParam 带入，页面上没有对应控件。
      const data = await fetchWebsiteList({
        page: pager.page,
        limit: pager.limit,
        type: filters.type,
        status: filters.status,
        lock: filters.lock,
        level: filters.level,
        pic: filters.pic,
        wd: filters.wd.trim(),
        order: filters.order,
        repeat: filters.repeat,
      })
      rows.value = data.list || []
      typeTree.value = data.type_tree || []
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

  /** 回链检测：抓网址的跳转地址，看对方页面是否含本站地址 */
  const backChecking = ref(0)

  function backCheckErrorLabel(code: string): string {
    switch (code) {
      case 'blocked':
        return t('views.link.backCheckErrBlocked')
      case 'too_large':
        return t('views.link.backCheckErrTooLarge')
      case 'network':
        return t('views.link.backCheckErrNetwork')
      case 'site_url_empty':
        return t('views.link.backCheckErrSiteUrlEmpty')
      default:
        return code
    }
  }

  async function checkBackLink(record: WebsiteRow) {
    const url = String(record.website_jumpurl || '').trim()
    if (!url || backChecking.value) return
    backChecking.value = record.website_id
    try {
      const r = (await adminWebsiteCheckBackLink({ url })) as unknown as {
        normal: boolean
        site_url: string
        wap_url: string
        error: string | null
      }
      if (r.normal) {
        message.success(`${t('views.link.backCheckNormal')  } (${r.site_url})`)
      } else {
        message.warning(t('views.link.backCheckAbnormal') + (r.error ? ` · ${backCheckErrorLabel(r.error)}` : ''))
      }
    } catch (e) {
      message.error(e instanceof ApiError ? e.message : t('views.common.loadFailed'))
    } finally {
      backChecking.value = 0
    }
  }

  function removeOne(record: WebsiteRow) {
    Modal.confirm({
      title: t('views.website.k4a24c3'),
      onOk: async () => {
        await deleteWebsites([record.website_id])
        message.success(t('views.common.deleteSuccess'))
        await load()
      },
    })
  }

  function batchRemove() {
    Modal.confirm({
      title: t('views.website.confirmDeleteSelected', { count: selectedKeys.value.length }),
      onOk: async () => {
        await deleteWebsites(selectedKeys.value)
        message.success(t('views.common.deleteSuccess'))
        await load()
      },
    })
  }

  async function batchLevel(level: number) {
    await patchWebsiteField(selectedKeys.value, 'website_level', level)
    message.success(t('views.website.batchSetRecommendSuccess'))
    await load()
  }

  async function batchStatus(val: string) {
    await patchWebsiteField(selectedKeys.value, 'website_status', val)
    message.success(t('views.website.batchAuditSuccess'))
    await load()
  }

  /** 重复网址清理（v10 Website::del?repeat=1&retain=min|max）：每组只留最小/最大 id */
  function onRepeatMenuClick({ key }: { key: string | number }) {
    removeRepeats(key === 'max' ? 'max' : 'min')
  }

  function removeRepeats(retain: 'min' | 'max') {
    Modal.confirm({
      title: t('views.website.repeatConfirm'),
      onOk: async () => {
        try {
          const data = (await adminWebsiteDeleteRepeats({ retain })) as unknown as {
            deleted?: number
            groups?: number
          }
          message.success(
            t('views.website.repeatDone', { groups: Number(data.groups) || 0, deleted: Number(data.deleted) || 0 }),
          )
          await load()
        } catch (e) {
          message.error(e instanceof ApiError ? e.message : t('views.common.loadFailed'))
        }
      },
    })
  }

  onMounted(() => {
    applyRouteMeta()
    load()
  })

  watch(
    () => [route.meta?.macParam, route.meta?.macAction, route.path],
    () => {
      applyRouteMeta()
      pager.page = 1
      load()
    },
  )
</script>

<style scoped>
  .mac-website__toolbar {
    display: flex;
    flex-direction: column;
    gap: 12px;
    margin-bottom: 16px;
  }

  .mac-website__danger {
    color: #ff4d4f;
  }
</style>
