<template>
  <MacPageShell :title="page.title || $t('views.make.opt.generateOptions')" :loading="loading" :show-footer="false" data-testid="make-opt-page">
    <a-alert type="info" show-icon :message="$t('views.make.opt.k5c36cf')" class="mac-make__tip" />

    <a-alert v-if="progressVisible" type="info" show-icon class="mac-make__tip" data-testid="make-opt-progress">
      <template #message>
        <span>{{ $t('views.make.index.k623a9b') }}</span>
        <a-progress :percent="progress" size="small" :status="progress >= 100 ? 'success' : 'active'" />
        <span>{{ progressText }}</span>
      </template>
    </a-alert>

    <a-form layout="vertical" data-testid="make-opt-form">
      <a-row :gutter="[16, 16]">
        <a-col :xs="24" :lg="12">
          <a-card size="small" :title="$t('views.make.opt.videoCategory')">
            <a-select
              v-model:value="vodTypes"
              mode="multiple"
              style="width: 100%"
              :options="vodOptions"
              :placeholder="$t('views.make.opt.selectVideoCategory')"
              data-testid="make-opt-vod-types"
            />
            <div class="mac-flex-wrap mac-make__actions">
              <a-button type="primary" :loading="submitting" @click="runCategory('vod')">{{ $t('views.make.opt.generateCategory') }}</a-button>
              <a-button :loading="submitting" @click="runWarm({ pageType: 'type' })">{{ $t('views.make.opt.allCategory') }}</a-button>
              <a-button :loading="submitting" @click="runWarm({ pageType: 'type', today: true })">{{ $t('views.make.opt.ka4da02') }}</a-button>
              <a-button :loading="submitting" @click="runContent('vod')">{{ $t('views.make.opt.generateContent') }}</a-button>
              <a-button :loading="submitting" @click="runWarm({ pageType: 'vod' })">{{ $t('views.make.opt.allContent') }}</a-button>
              <a-button :loading="submitting" @click="runWarm({ pageType: 'vod', today: true })">{{ $t('views.make.opt.kdeb66c') }}</a-button>
              <a-button :loading="submitting" data-testid="make-opt-vod-unmade" @click="runWarm({ pageType: 'vod', unmade: true })">{{ $t('views.make.opt.unGenerateContent') }}</a-button>
              <a-button :loading="submitting" @click="runWarm({ pageType: 'vod', today: true }, true)">{{ $t('views.make.opt.kf924e3') }}</a-button>
            </div>
            <div class="mac-make__options">
              <span>{{ $t('views.make.opt.vodPages') }}</span>
              <a-checkbox-group v-model:value="vodPages" :options="vodPageOptions" data-testid="make-opt-vod-pages" />
            </div>
            <div class="mac-make__options">
              <a-checkbox v-model:checked="thenTypes" data-testid="make-opt-then-types">{{ $t('views.make.opt.thenTypes') }}</a-checkbox>
            </div>
          </a-card>
        </a-col>

        <a-col :xs="24" :lg="12">
          <a-card size="small" :title="$t('views.make.opt.articleCategory')">
            <a-select
              v-model:value="artTypes"
              mode="multiple"
              style="width: 100%"
              :options="artOptions"
              :placeholder="$t('views.make.opt.selectArticleCategory')"
              data-testid="make-opt-art-types"
            />
            <div class="mac-flex-wrap mac-make__actions">
              <a-button type="primary" :loading="submitting" @click="runCategory('art')">{{ $t('views.make.opt.generateCategory') }}</a-button>
              <a-button :loading="submitting" @click="runWarm({ pageType: 'type' })">{{ $t('views.make.opt.allCategory') }}</a-button>
              <a-button :loading="submitting" @click="runWarm({ pageType: 'type', today: true })">{{ $t('views.make.opt.ka4da02') }}</a-button>
              <a-button :loading="submitting" @click="runContent('art')">{{ $t('views.make.opt.generateContent') }}</a-button>
              <a-button :loading="submitting" @click="runWarm({ pageType: 'art' })">{{ $t('views.make.opt.allContent') }}</a-button>
              <a-button :loading="submitting" @click="runWarm({ pageType: 'art', today: true })">{{ $t('views.make.opt.kdeb66c') }}</a-button>
              <a-button :loading="submitting" data-testid="make-opt-art-unmade" @click="runWarm({ pageType: 'art', unmade: true })">{{ $t('views.make.opt.unGenerateContent') }}</a-button>
              <a-button :loading="submitting" @click="runWarm({ pageType: 'art', today: true }, true)">{{ $t('views.make.opt.kf924e3') }}</a-button>
            </div>
          </a-card>
        </a-col>

        <a-col :xs="24" :lg="12">
          <a-card size="small" :title="$t('views.make.opt.topicList')">
            <a-select
              v-model:value="topicIds"
              mode="multiple"
              style="width: 100%"
              :options="topicOptions"
              :placeholder="$t('views.make.opt.selectTopic')"
              data-testid="make-opt-topic-list"
            />
            <div class="mac-flex-wrap mac-make__actions">
              <a-button type="primary" :loading="submitting" @click="runSelected('topic')">{{ $t('views.make.opt.generateTopic') }}</a-button>
              <a-button :loading="submitting" @click="runWarm({ pageType: 'topic' })">{{ $t('views.make.opt.allTopic') }}</a-button>
              <a-button :loading="submitting" @click="runWarm({ pageType: 'topic_index' })">{{ $t('views.make.opt.k32bd91') }}</a-button>
            </div>
          </a-card>
        </a-col>

        <a-col :xs="24" :lg="12">
          <a-card size="small" :title="$t('views.make.opt.actor')">
            <a-select
              v-model:value="actorIds"
              mode="multiple"
              style="width: 100%"
              :options="actorOptions"
              :placeholder="$t('views.make.opt.selectActor')"
              data-testid="make-opt-actor-list"
            />
            <div class="mac-flex-wrap mac-make__actions">
              <a-button type="primary" :loading="submitting" @click="runSelected('actor')">{{ $t('views.make.opt.generateActor') }}</a-button>
              <a-button :loading="submitting" @click="runWarm({ pageType: 'actor' })">{{ $t('views.make.opt.allActor') }}</a-button>
              <a-button :loading="submitting" @click="runWarm({ pageType: 'actor', today: true })">{{ $t('views.make.opt.k6ebe39') }}</a-button>
              <a-button :loading="submitting" data-testid="make-opt-actor-unmade" @click="runWarm({ pageType: 'actor', unmade: true })">{{ $t('views.make.opt.unGenerateActor') }}</a-button>
              <a-button :loading="submitting" @click="runWarm({ pageType: 'actor_index' })">{{ $t('views.make.opt.ka138b5') }}</a-button>
            </div>
          </a-card>
        </a-col>

        <a-col :xs="24" :lg="12">
          <a-card size="small" :title="$t('views.make.opt.role')">
            <a-select
              v-model:value="roleIds"
              mode="multiple"
              style="width: 100%"
              :options="roleOptions"
              :placeholder="$t('views.make.opt.selectRole')"
              data-testid="make-opt-role-list"
            />
            <div class="mac-flex-wrap mac-make__actions">
              <a-button type="primary" :loading="submitting" @click="runSelected('role')">{{ $t('views.make.opt.generateRole') }}</a-button>
              <a-button :loading="submitting" @click="runWarm({ pageType: 'role' })">{{ $t('views.make.opt.allRole') }}</a-button>
              <a-button :loading="submitting" @click="runWarm({ pageType: 'role', today: true })">{{ $t('views.make.opt.kd79563') }}</a-button>
              <a-button :loading="submitting" data-testid="make-opt-role-unmade" @click="runWarm({ pageType: 'role', unmade: true })">{{ $t('views.make.opt.unGenerateRole') }}</a-button>
              <a-button :loading="submitting" @click="runWarm({ pageType: 'role_index' })">{{ $t('views.make.opt.kb5deb8') }}</a-button>
            </div>
          </a-card>
        </a-col>

        <a-col :xs="24" :lg="12">
          <a-card size="small" :title="$t('views.make.opt.k4325d9')">
            <div class="mac-flex-wrap mac-make__actions">
              <a-button :loading="submitting" data-testid="make-opt-plot-index" @click="runWarm({ pageType: 'plot_index' })">{{ $t('views.make.opt.kd2401d') }}</a-button>
              <a-button :loading="submitting" data-testid="make-opt-plot-all" @click="runWarm({ pageType: 'plot' })">{{ $t('views.make.opt.k2a68ad') }}</a-button>
              <a-button :loading="submitting" data-testid="make-opt-plot-today" @click="runWarm({ pageType: 'plot', today: true })">{{ $t('views.make.opt.k8d29a4') }}</a-button>
            </div>
          </a-card>
        </a-col>

        <a-col :xs="24" :lg="12">
          <a-card size="small" :title="$t('views.make.opt.customPage')">
            <a-select
              v-model:value="labelIds"
              mode="tags"
              style="width: 100%"
              :options="labelOptions"
              :placeholder="$t('views.make.opt.selectCustomPage')"
              data-testid="make-opt-labels"
            />
            <div class="mac-flex-wrap mac-make__actions">
              <a-button type="primary" :loading="submitting" data-testid="make-opt-label-run" @click="runLabels(labelIds)">{{ $t('views.make.opt.generatePage') }}</a-button>
              <a-button
                :loading="submitting"
                :disabled="!labelOptions.length"
                :title="labelOptions.length ? undefined : unsupportedTitle('unsupportedLabel')"
                data-testid="make-opt-label-all"
                @click="runLabels(labelOptions.map((o) => o.value))"
                >{{ $t('views.make.opt.allPage') }}</a-button
              >
            </div>
          </a-card>
        </a-col>

        <a-col :xs="24">
          <a-card size="small" title="SiteMap / RSS">
            <div class="mac-flex-wrap mac-make__actions">
              <a-button :loading="submitting" data-testid="make-opt-map" @click="runWarm({ pageType: 'map' })">{{ $t('views.make.opt.siteMap') }}</a-button>
              <a-button :loading="submitting" data-testid="make-opt-rss-index" @click="runRss('index')">RSS</a-button>
              <a-button :loading="submitting" data-testid="make-opt-rss-google" @click="runRss('google')">Google</a-button>
              <a-button :loading="submitting" data-testid="make-opt-rss-baidu" @click="runRss('baidu')">{{ $t('views.make.opt.ka3f4a5') }}</a-button>
              <a-button :loading="submitting" data-testid="make-opt-rss-so" @click="runRss('so')">360</a-button>
              <a-button :loading="submitting" data-testid="make-opt-rss-sogou" @click="runRss('sogou')">{{ $t('views.make.opt.k10d247') }}</a-button>
              <a-button :loading="submitting" data-testid="make-opt-rss-bing" @click="runRss('bing')">Bing</a-button>
              <a-button :loading="submitting" data-testid="make-opt-rss-sm" @click="runRss('sm')">{{ $t('views.make.opt.k9e5ea3') }}</a-button>
            </div>
          </a-card>
        </a-col>

        <a-col :xs="24" :md="12">
          <a-form-item :label="$t('views.make.opt.k261e1c')">
            <a-input-number
              v-model:value="pageSize"
              :min="1"
              disabled
              :title="unsupportedTitle('unsupportedPageSize')"
              style="width: 160px"
              data-testid="make-opt-ps"
            />
          </a-form-item>
        </a-col>
      </a-row>
    </a-form>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
  import { message } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import { useI18n } from '@/hooks/useI18n'
  import { ApiError } from '@/adapters/http/types'
  import { withDeployPrefix } from '@/utils/deployPath'
  import { fetchActorList } from '@/api/actor'
  import { fetchRoleList } from '@/api/role'
  import { fetchTopicList } from '@/api/topic'
  import { fetchTypeList } from '@/api/type'
  import { fetchTemplateConfig } from '@/api/templateConfig'
  import { fetchTemplateFileTree } from '@/api/templateFiles'
  import {
    createWarmTask,
    fetchWarmTask,
    isWarmTaskRunning,
    warmTaskPercent,
    type PageCacheWarmRequest,
    type StaticWarmTask,
  } from '@/api/pageCache'
  import type { PageCacheWarmRequestRssVariantsItem } from '@/api/generated/models/pageCacheWarmRequestRssVariantsItem'

  /**
   * 一个页型 + 可选主键 / 分类 / 「今日更新」/ 自定义页名 / RSS 变体，对应 `POST /admin/page-cache/warm` 的请求体
   * （`categoryIds`/`labels`/`rssVariants` 是  照 v10 `Make.php` 的 `vodtype`/`label`/`rss` 接上的）
   */
  type WarmTarget = {
    pageType: PageCacheWarmRequest['page_types'] extends (infer T)[] | undefined ? T : never
    ids?: number[]
    categoryIds?: number[]
    today?: boolean
    labels?: string[]
    rssVariants?: PageCacheWarmRequestRssVariantsItem[]
    /** v10 `ac2=nomake` */
    unmade?: boolean
    /** v10 `jump=1`：按分类生成完接着生成这些分类页 */
    thenTypes?: boolean
  }

  /** 影片附带预热的页 */
  type VodPage = NonNullable<PageCacheWarmRequest['vod_pages']>[number]

  /** 自定义页名规则，同前台 `Label::show()` 的路由校验 */
  const LABEL_PATTERN = /^[A-Za-z0-9_-]{1,60}$/

  type MakeOptPage = {
    title?: string
    vod_type_list: { type_id: string | number; type_name: string }[]
    art_type_list: { type_id: string | number; type_name: string }[]
    topic_list: { topic_id: string | number; topic_name: string }[]
    actor_list: { actor_id: string | number; actor_name: string }[]
    role_list?: { role_id: string | number; role_name: string }[]
    label_list?: string[]
  }

  defineOptions({ name: 'MakeOptPage' })

  const { t } = useI18n()

  const loading = ref(false)
  /** 建单请求在途中（只在这段时间禁用/转圈按钮；任务跑起来后按钮恢复可点） */
  const submitting = ref(false)
  /** 正在轮询某个任务（驱动进度区显示） */
  const polling = ref(false)
  const page = ref<MakeOptPage>({
    vod_type_list: [],
    art_type_list: [],
    topic_list: [],
    actor_list: [],
    role_list: [],
    label_list: [],
  })
  const vodTypes = ref<string[]>([])
  const artTypes = ref<string[]>([])
  const topicIds = ref<string[]>([])
  const actorIds = ref<string[]>([])
  const roleIds = ref<string[]>([])
  const labelIds = ref<string[]>([])
  const vodPages = ref<VodPage[]>([])
  const thenTypes = ref(false)
  const vodPageOptions = computed(() => [
    { label: t('views.make.opt.vodPagePlay'), value: 'play' },
    { label: t('views.make.opt.vodPageDown'), value: 'down' },
    { label: t('views.make.opt.vodPageRole'), value: 'role' },
    { label: t('views.make.opt.vodPagePlot'), value: 'plot' },
  ])
  const pageSize = ref(1)
  const task = ref<StaticWarmTask | null>(null)
  const progress = ref(0)
  let timer: ReturnType<typeof setInterval> | null = null

  const vodOptions = computed(() => page.value.vod_type_list.map((t) => ({ label: t.type_name, value: String(t.type_id) })))
  const artOptions = computed(() => page.value.art_type_list.map((t) => ({ label: t.type_name, value: String(t.type_id) })))
  const topicOptions = computed(() => page.value.topic_list.map((t) => ({ label: t.topic_name, value: String(t.topic_id) })))
  const actorOptions = computed(() => page.value.actor_list.map((t) => ({ label: t.actor_name, value: String(t.actor_id) })))
  const roleOptions = computed(() => (page.value.role_list || []).map((t) => ({ label: t.role_name, value: String(t.role_id) })))
  const labelOptions = computed(() => (page.value.label_list || []).map((t) => ({ label: t, value: t })))

  const progressVisible = computed(() => polling.value || progress.value > 0)
  const progressText = computed(() => {
    const current = task.value
    if (!current) return ''
    return t('views.make.opt.progress', {
      done: current.success_count + current.failed_count,
      total: current.total_planned ?? '—',
      ok: current.success_count,
      fail: current.failed_count,
    })
  })

  /** 置灰按钮的悬停原因：v11 没有对应能力，逐项说明（见 #87-A 的映射表；剧情、RSS、自定义页  已接上） */
  function unsupportedTitle(key: string): string {
    return t(`views.make.opt.${key}`)
  }

  function stopPolling() {
    if (timer) clearInterval(timer)
    timer = null
  }

  function applyTask(next: StaticWarmTask) {
    task.value = next
    progress.value = warmTaskPercent(next)
  }

  function reportWarmError(e: unknown) {
    if (e instanceof ApiError) {
      if (e.error === 'static_disabled') {
        message.warning(t('views.make.opt.staticDisabled'))
        return
      }
      if (e.error === 'static_warm_already_running') {
        message.warning(t('views.make.opt.warmRunning'))
        return
      }
      message.error(e.message)
      return
    }
    message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
  }

  function startPolling(id: number, openSite = false) {
    stopPolling()
    polling.value = true
    timer = setInterval(async () => {
      try {
        const next = await fetchWarmTask(id)
        applyTask(next)
        if (isWarmTaskRunning(next)) return
        stopPolling()
        polling.value = false
        if (next.status === 'done') {
          message.success(t('views.make.index.generateDone'))
          // v10 的 `jump=1`：生成完直接去前台看结果
          if (openSite) window.open(withDeployPrefix('/'), '_blank')
        } else {
          message.error(next.error_message || t('views.make.index.generateFailed'))
        }
      } catch (e) {
        stopPolling()
        polling.value = false
        reportWarmError(e)
      }
    }, 2000)
  }

  async function runWarm(target: WarmTarget, openSite = false) {
    if (submitting.value) return
    submitting.value = true
    const body: PageCacheWarmRequest = {
      page_types: [target.pageType],
    }
    if (target.today) {
      // `today` 与 `type_ids` 互斥（服务端 422），可与 `category_ids` 同用
      body.today = true
    } else if (target.unmade) {
      // `unmade` 同样与 `today`/`type_ids` 互斥
      body.unmade = true
    } else if (target.ids && target.ids.length) {
      body.type_ids = target.ids
    }
    // 影片内容（详情页型 vod）一律带上勾选的附带页
    if (target.pageType === 'vod' && vodPages.value.length) body.vod_pages = [...vodPages.value]
    if (target.thenTypes) body.then_types = true
    if (target.categoryIds && target.categoryIds.length) body.category_ids = target.categoryIds
    if (target.labels) body.labels = target.labels
    if (target.rssVariants) body.rss_variants = target.rssVariants
    progress.value = 0
    try {
      const created = await createWarmTask(body)
      applyTask(created)
      message.success(t('views.make.opt.alreadySubmit'))
      startPolling(created.id, openSite)
    } catch (e) {
      polling.value = false
      reportWarmError(e)
    } finally {
      submitting.value = false
    }
  }

  /** 「生成分类」：按选中的分类提交（`type` 页型的 `type_ids` 就是分类 id） */
  function runCategory(kind: 'vod' | 'art') {
    const ids = (kind === 'vod' ? vodTypes.value : artTypes.value).map((id) => Number(id)).filter((id) => id > 0)
    if (!ids.length) {
      message.warning(t('views.make.opt.selectFirst'))
      return
    }
    void runWarm({ pageType: 'type', ids })
  }

  /** 「生成专题/演员/角色」：详情页型的 `type_ids` 就是对象主键 */
  function runSelected(kind: 'topic' | 'actor' | 'role') {
    const source = kind === 'topic' ? topicIds.value : kind === 'actor' ? actorIds.value : roleIds.value
    const ids = source.map((id) => Number(id)).filter((id) => id > 0)
    if (!ids.length) {
      message.warning(t('views.make.opt.selectFirst'))
      return
    }
    void runWarm({ pageType: kind, ids })
  }

  /**
   * 「生成内容」：v10 `Make.php::info()` 按 `vodtype/arttype` 逐个分类生成详情页，这里提交 `category_ids`
   * 由服务端按分类分批取完全部内容；勾了「接着生成分类」时带 `then_types`（v10 `jump=1`）。
   */
  function runContent(kind: 'vod' | 'art') {
    const categoryIds = (kind === 'vod' ? vodTypes.value : artTypes.value).map((id) => Number(id)).filter((id) => id > 0)
    if (!categoryIds.length) {
      message.warning(t('views.make.opt.selectFirst'))
      return
    }
    void runWarm({ pageType: kind, categoryIds, thenTypes: thenTypes.value })
  }

  /** 「生成页面 / 全部页面」：v10 `Make.php::label()`，页名去掉扩展名 */
  function runLabels(names: string[]) {
    const labels = Array.from(new Set(names.map((n) => n.trim().replace(/\.[^.]*$/, '')).filter((n) => n !== '')))
    if (!labels.length) {
      message.warning(t('views.make.opt.selectFirst'))
      return
    }
    if (labels.some((n) => !LABEL_PATTERN.test(n))) {
      message.warning(t('views.make.opt.invalidLabel'))
      return
    }
    void runWarm({ pageType: 'label', labels })
  }

  /** RSS 各变体：v10 `Make.php::rss()` 的 `ac2` */
  function runRss(variant: PageCacheWarmRequestRssVariantsItem) {
    void runWarm({ pageType: 'rss', rssVariants: [variant] })
  }

  /**
   * 自定义页候选：当前 PC 模板包 `<html_dir>/label/` 下的模板文件名（v10 扫模板目录 `label/`）。
   * 取不到（未设模板包、无模板文件读权限）就留空，仍可手工输入页名。
   */
  async function loadLabelOptions() {
    try {
      const tpl = await fetchTemplateConfig()
      if (!tpl.active) return
      const prefix = `${tpl.html_dir ? `${tpl.html_dir}/` : ''}label/`
      const entries = await fetchTemplateFileTree(tpl.active)
      page.value.label_list = entries
        .map((e) => e.path)
        .filter((p) => p.startsWith(prefix) && !p.slice(prefix.length).includes('/'))
        .map((p) => p.slice(prefix.length).replace(/\.[^.]*$/, ''))
        .filter((n) => LABEL_PATTERN.test(n))
    } catch {
      page.value.label_list = []
    }
  }

  /** 下拉一次取的条数（后台列表接口单页上限） */
  const LIST_PAGE_SIZE = 100
  /** 下拉最多列多少条：v10 `Make::opt()` 取启用记录 `listData(..., 1, 999)` */
  const LIST_MAX = 999

  /** 按页取启用记录直到取完或到 {@link LIST_MAX} */
  async function fetchAllEnabled<T>(fetchPage: (page: number) => Promise<{ rows: T[]; total: number }>): Promise<T[]> {
    const all: T[] = []
    for (let p = 1; all.length < LIST_MAX; p++) {
      const { rows, total } = await fetchPage(p)
      all.push(...rows)
      if (!rows.length || all.length >= total) break
    }
    return all.slice(0, LIST_MAX)
  }

  async function load() {
    loading.value = true
    try {
      const [vod, art, topics, actors, roles] = await Promise.all([
        fetchTypeList({ mid: 1 }),
        fetchTypeList({ mid: 2 }),
        fetchAllEnabled(async (p) => {
          const r = await fetchTopicList({ limit: LIST_PAGE_SIZE, page: p, status: '1' })
          return { rows: r.list || [], total: r.total }
        }),
        fetchAllEnabled(async (p) => {
          const r = await fetchActorList({ limit: LIST_PAGE_SIZE, page: p, status: '1' })
          return { rows: r.items || [], total: r.pagination?.total ?? 0 }
        }),
        fetchAllEnabled(async (p) => {
          const r = await fetchRoleList({ limit: LIST_PAGE_SIZE, page: p, status: '1' })
          return { rows: r.list || [], total: r.total ?? 0 }
        }),
      ])
      page.value = {
        ...page.value,
        vod_type_list: (vod.list || []).map((row) => ({ type_id: row.type_id, type_name: row.type_name })),
        art_type_list: (art.list || []).map((row) => ({ type_id: row.type_id, type_name: row.type_name })),
        topic_list: topics.map((row) => ({ topic_id: row.topic_id, topic_name: row.topic_name })),
        actor_list: actors.map((row) => ({ actor_id: row.id, actor_name: row.name })),
        role_list: roles.map((row) => ({ role_id: row.role_id, role_name: row.role_name })),
      }
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      loading.value = false
    }
    void loadLabelOptions()
  }

  onMounted(load)
  onBeforeUnmount(stopPolling)
</script>

<style lang="less" scoped>
  .mac-make__tip {
    margin-bottom: 16px;
  }

  .mac-make__options {
    margin-top: 8px;
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
  }

  .mac-make__actions {
    margin-top: 12px;
    gap: 8px;
  }
</style>
