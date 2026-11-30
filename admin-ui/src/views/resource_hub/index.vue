<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <div class="mac-rh__toolbar mac-flex-wrap">
      <a-button :loading="loading || catalogLoading" data-testid="resource-hub-refresh" @click="reloadAll">
        {{ $t('views.common.refresh') }}
      </a-button>
      <!-- ：v10 资源站中心「视频海报管理」入口（`resourcehub/index.html:34`） -->
      <a-button data-testid="resource-hub-poster" @click="openPoster">
        {{ $t('views.resource_hub.poster.title') }}
      </a-button>
      <!-- ：v10 资源站中心「多窗口采集」入口（`ResourceHub::multiCollect`） -->
      <a-button data-testid="resource-hub-multi" @click="openMulti">
        {{ $t('views.resource_hub.multi.title') }}
      </a-button>
    </div>

    <a-alert
      v-if="cloudUnavailable"
      type="warning"
      show-icon
      :message="$t('views.resource_hub.cloudUnavailable')"
      class="mac-rh__alert"
      data-testid="resource-hub-cloud-unavailable"
    />

    <!--
      云端目录：按分类分区（顺序 = 固定六类 → 未知分类 → custom）。
      `custom` 这一类不在这里渲染——它来自本站的「自定义数据源」，下面那一区
      已经带增删改，重复渲染会出现两套可操作同一批数据的卡片。
    -->
    <template v-for="key in cloudKeys" :key="key">
      <div class="mac-rh__zone" data-testid="resource-hub-catalog">
        <div class="mac-rh__zone-title">
          {{ categoryLabel(key) }}
          <span class="mac-rh__zone-count">{{ (catalog[key] || []).length }}</span>
        </div>
        <div class="mac-rh__grid">
          <div v-for="site in catalog[key] || []" :key="site.url" class="mac-rh__card" data-testid="resource-hub-site">
            <div class="mac-rh__card-name">
              <span class="mac-rh__dot" :class="healthDotClass(site)" :title="healthText(site)" />
              {{ site.name }}
              <a-tag v-if="site.recommend === 1" color="green" class="mac-rh__tag">
                {{ $t('views.resource_hub.recommended') }}
              </a-tag>
              <a-tag v-if="site.verified === 1" color="blue" class="mac-rh__tag">
                {{ $t('views.resource_hub.verified') }}
              </a-tag>
            </div>
            <div class="mac-rh__card-url">{{ site.url }}</div>
            <div class="mac-rh__card-meta">
              {{ healthText(site) }}
              <template v-if="site.remark"> · {{ site.remark }}</template>
            </div>
            <div class="mac-rh__card-actions">
              <a-button
                size="small"
                :loading="checkingUrl === site.url"
                data-testid="resource-hub-site-check"
                @click="checkSite(site)"
              >
                {{ $t('views.resource_hub.detect') }}
              </a-button>
              <a-tag v-if="isSiteCollected(site)" class="mac-rh__tag">
                {{ $t('views.resource_hub.collected') }}
              </a-tag>
              <a-button v-else size="small" data-testid="resource-hub-site-collect" @click="collectSite(site)">
                {{ $t('views.resource_hub.kfdd15d') }}
              </a-button>
              <a-button
                size="small"
                :loading="busyKey === `sync:${site.url}`"
                data-testid="resource-hub-site-sync-types"
                @click="syncTypes(site.url)"
              >
                {{ $t('views.resource_hub.syncTypes') }}
              </a-button>
              <a-button
                size="small"
                :loading="busyKey === `config:${site.url}`"
                data-testid="resource-hub-site-auto-config"
                @click="autoConfig(site.url, Number(site.type) || undefined)"
              >
                {{ $t('views.resource_hub.autoConfig') }}
              </a-button>
              <a-button size="small" data-testid="resource-hub-site-timing" @click="openTiming(site.url)">
                {{ $t('views.resource_hub.addTiming') }}
              </a-button>
              <a-button
                size="small"
                type="primary"
                :loading="busyKey === `quick:${site.url}`"
                data-testid="resource-hub-site-quick-collect"
                @click="quickCollect(site.url, Number(site.type) || undefined)"
              >
                {{ $t('views.resource_hub.quickCollect') }}
              </a-button>
            </div>
          </div>
        </div>
      </div>
    </template>

    <div class="mac-rh__zone-title" data-testid="resource-hub-custom-title">
      {{ $t('views.resource_hub.category.custom') }}
      <span class="mac-rh__zone-count">{{ rows.length }}</span>
    </div>

    <div class="mac-rh__grid" data-testid="resource-hub-table">
      <div v-for="record in rows" :key="record.id" class="mac-rh__card">
        <div class="mac-rh__card-name">
          <span class="mac-rh__dot" :class="record.enabled ? 'is-on' : 'is-off'" />
          {{ record.name }}
        </div>
        <div class="mac-rh__card-url">{{ record.conf_url || '—' }}</div>
        <div class="mac-rh__card-meta">
          {{ record.type }} · {{ record.code || '—' }}
          <template v-if="record.last_sync">
            · {{ syncStatusLabel(record.last_sync.status) }} {{ record.last_sync.success }}/{{
              record.last_sync.total
            }}
          </template>
          <template v-else>{{ $t('views.resource_hub.kcc88f4') }}</template>
        </div>
        <div class="mac-rh__card-actions">
          <a-button
            size="small"
            :loading="!!checkingUrl && checkingUrl === record.conf_url"
            data-testid="resource-hub-check"
            @click="checkRow(record)"
          >{{ $t('views.resource_hub.detect') }}</a-button>
          <a-button size="small" @click="addCollect(record)">{{ $t('views.resource_hub.kfdd15d') }}</a-button>
          <a-button
            size="small"
            :loading="busyKey === `sync:row${record.id}`"
            data-testid="resource-hub-sync-types"
            @click="withRowUrl(record, `sync:row${record.id}`, (url) => syncTypes(url))"
          >{{ $t('views.resource_hub.syncTypes') }}</a-button>
          <a-button
            size="small"
            :loading="busyKey === `config:row${record.id}`"
            data-testid="resource-hub-auto-config"
            @click="withRowUrl(record, `config:row${record.id}`, (url, type) => autoConfig(url, type))"
          >{{ $t('views.resource_hub.autoConfig') }}</a-button>
          <a-button
            size="small"
            data-testid="resource-hub-timing"
            @click="withRowUrl(record, `timing:row${record.id}`, (url) => openTiming(url))"
          >{{ $t('views.resource_hub.addTiming') }}</a-button>
          <a-button
            size="small"
            type="primary"
            :loading="busyKey === `quick:row${record.id}`"
            data-testid="resource-hub-quick-collect"
            @click="withRowUrl(record, `quick:row${record.id}`, (url, type) => quickCollect(url, type))"
          >{{ $t('views.resource_hub.quickCollect') }}</a-button>
          <a-button size="small" data-testid="resource-hub-edit" @click="openEdit(record)">{{ $t('views.common.edit') }}</a-button>
          <a-button size="small" @click="openDetail(record)">{{ $t('views.common.detail') }}</a-button>
          <a-button size="small" danger @click="removeRow(record)">{{ $t('views.common.delete') }}</a-button>
        </div>
      </div>
    </div>

    <a-pagination
      v-if="pager.total > pager.limit"
      class="mac-rh__pager"
      :current="pager.page"
      :page-size="pager.limit"
      :total="pager.total"
      :show-size-changer="true"
      :show-total="(n: number) => $t('views.resource_hub.totalCount', { n })"
      @change="onPageChange"
    />

    <a-modal
      v-model:open="formOpen"
      :title="editId ? $t('views.resource_hub.editDataSourceTitle', { id: editId }) : $t('views.resource_hub.addApiDataSource')"
      :ok-text="$t('views.common.save')"
      :cancel-text="$t('views.common.cancel')"
      :confirm-loading="formSaving"
      @ok="submitForm"
    >
      <a-form layout="vertical" data-testid="resource-hub-custom-form">
        <a-form-item :label="$t('views.common.name')" required>
          <a-input v-model:value="form.name" data-testid="resource-hub-custom-name" />
        </a-form-item>
        <a-form-item :label="$t('views.resource_hub.kd95995')" required>
          <a-input
            v-model:value="form.code"
            :disabled="!!editId"
            data-testid="resource-hub-custom-code"
            :placeholder="$t('views.resource_hub.ka3a978')"
          />
        </a-form-item>
        <a-form-item :label="$t('views.resource_hub.apiAddress')" required>
          <a-input v-model:value="form.url" data-testid="resource-hub-custom-url" />
        </a-form-item>
        <a-form-item :label="$t('views.resource_hub.contentType')">
          <a-radio-group v-model:value="form.mid" :options="midOptions" />
        </a-form-item>
        <a-form-item :label="$t('views.resource_hub.k34715f')">
          <a-radio-group v-model:value="form.collect_type" :options="EXT_COLLECT_TYPE_OPTIONS" />
        </a-form-item>
        <template v-if="editId">
          <a-form-item :label="$t('views.common.status')">
            <a-radio-group v-model:value="form.enabled" :options="EXT_ENABLED_OPTIONS" />
          </a-form-item>
          <a-form-item label="appid">
            <a-input v-model:value="form.appid" />
          </a-form-item>
          <a-form-item label="appkey">
            <a-input v-model:value="form.appkey" :placeholder="$t('views.resource_hub.k1b56ee')" />
            <div v-if="appkeyIsMask" class="mac-rh__hint">
              {{ $t('views.resource_hub.k2fd28e') }}
            </div>
          </a-form-item>
          <a-form-item :label="$t('views.resource_hub.kbdfa46')">
            <a-input v-model:value="form.param" />
          </a-form-item>
        </template>
      </a-form>
    </a-modal>

    <a-modal
      v-model:open="timingOpen"
      :title="$t('views.resource_hub.addTiming')"
      :ok-text="$t('views.resource_hub.timingConfirm')"
      :cancel-text="$t('views.common.cancel')"
      :confirm-loading="timingSaving"
      @ok="submitTiming"
    >
      <a-form layout="vertical">
        <a-form-item :label="$t('views.resource_hub.timingRange')">
          <a-select v-model:value="timingHours" data-testid="resource-hub-timing-hours" :options="timingOptions" />
        </a-form-item>
      </a-form>
    </a-modal>

    <a-drawer v-model:open="detailOpen" :title="$t('views.resource_hub.k7ad0ea')" width="560" destroy-on-close>
      <pre v-if="detailJson" class="mac-rh__detail">{{ detailJson }}</pre>
    </a-drawer>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import { useRoute, useRouter } from 'vue-router'
  import { Modal, message } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import {
    EXT_APPKEY_MASK,
    EXT_COLLECT_TYPE_OPTIONS,
    EXT_MID_OPTIONS,
    RESOURCE_HUB_TIMING_HOURS,
    addCatalogSiteToCollect,
    addResourceHubToCollect,
    addResourceSiteTiming,
    autoConfigResourceSite,
    checkResourceSite,
    createResourceHubProvider,
    deleteResourceHubProvider,
    fetchResourceHubCatalog,
    fetchResourceHubProvider,
    fetchResourceHubProviders,
    isSiteCollected,
    orderedCatalogKeys,
    quickCollectResourceSite,
    syncResourceSiteTypes,
    updateResourceHubProvider,
    type ResourceHubProviderRow,
    type ResourceHubTimingHours,
    type ResourceHubSite,
  } from '@/api/resourceHub'
  import { useI18n, transformI18n } from '@/hooks/useI18n'
  import { ApiError } from '@/adapters/http'

  const { t } = useI18n()

  defineOptions({ name: 'ResourceHubIndexPage' })

  const route = useRoute()
  const router = useRouter()

  function openPoster() {
    router.push(`/mac/${String(route.meta?.moduleKey || '9')}/resource_hub/poster`)
  }

  function openMulti() {
    router.push(`/mac/${String(route.meta?.moduleKey || '9')}/resource_hub/multi`)
  }
  const loading = ref(false)
  const formSaving = ref(false)
  const formOpen = ref(false)
  /** 空 = 新增；非空 = 编辑该 id 的数据源 */
  const editId = ref<number | null>(null)
  const detailOpen = ref(false)
  const detailJson = ref('')
  const rows = ref<ResourceHubProviderRow[]>([])
  const pager = reactive({ page: 1, limit: 20, total: 0 })

  // 云端目录（无 id，按 url 操作）
  const catalog = ref<Record<string, ResourceHubSite[]>>({})
  const catalogLoading = ref(false)
  const cloudUnavailable = ref(false)
  /** 正在检测的 url：让那一行的按钮转圈，不影响别的行 */
  const checkingUrl = ref('')

  /** 渲染的分类键：固定六类 → 未知分类 → custom（跳过 custom，见模板注释） */
  const cloudKeys = computed(() => orderedCatalogKeys(catalog.value).filter((key) => key !== 'custom'))

  const CATEGORY_LABEL_KEYS: Record<string, string> = {
    main: 'views.resource_hub.category.main',
    vod: 'views.resource_hub.category.vod',
    short: 'views.resource_hub.category.short',
    anime: 'views.resource_hub.category.anime',
    art: 'views.resource_hub.category.art',
    midnight: 'views.resource_hub.category.midnight',
    custom: 'views.resource_hub.category.custom',
  }

  const EXT_ENABLED_OPTIONS = computed(() => [
    { label: t('views.common.enable'), value: 1 },
    { label: t('views.resource_hub.stop'), value: 0 },
  ])

  /**
   * 内容类型选项：常量在 api 层（value 是后端契约，不能动），展示文案在本组件按当前语言取词。
   * 未登记的 value 回落 api 常量原文，避免出现空标签。
   */
  const EXT_MID_LABEL_KEYS: Record<number, string> = {
    1: 'views.resource_hub.midVideo',
    2: 'views.resource_hub.midArticle',
    12: 'views.resource_hub.midManga',
  }

  const midOptions = computed(() =>
    EXT_MID_OPTIONS.map((item) => ({
      value: item.value,
      label: t(EXT_MID_LABEL_KEYS[Number(item.value)] ?? item.label),
    })),
  )

  const form = reactive({
    code: '',
    name: '',
    url: '',
    mid: 1,
    collect_type: 1,
    enabled: 1,
    appid: '',
    appkey: '',
    param: '',
  })

  const pageTitle = computed(() => transformI18n(route.meta?.title as string) || t('views.resource_hub.resourceSiteHub'))

  /** 回显的是服务端掩码（非用户输入），提交时原样带回表示「不修改」。 */
  const appkeyIsMask = computed(() => form.appkey === EXT_APPKEY_MASK)

  /** 未识别的分类键原样展示（服务端可能带出六类之外的分类） */
  function categoryLabel(key: string) {
    return t(CATEGORY_LABEL_KEYS[key] ?? key)
  }

  function healthText(site: ResourceHubSite): string {
    const status = Number(site.health?.check_status ?? 0)
    if (status === 1) {
      const ms = site.health?.check_latency_ms
      return ms ? t('views.resource_hub.healthOkMs', { ms }) : t('views.resource_hub.healthOk')
    }
    if (status === 2) {
      const kind = String(site.health?.check_error || '')
      return kind ? t(`views.resource_hub.checkError.${kind}`) : t('views.resource_hub.healthFailed')
    }
    return t('views.resource_hub.healthUnknown')
  }

  function healthDotClass(site: ResourceHubSite) {
    const status = Number(site.health?.check_status ?? 0)
    if (status === 1) return 'is-on'
    if (status === 2) return 'is-bad'
    return 'is-off'
  }

  async function loadCatalog() {
    catalogLoading.value = true
    try {
      const data = await fetchResourceHubCatalog()
      catalog.value = data.categories
      cloudUnavailable.value = data.cloudUnavailable
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      catalogLoading.value = false
    }
  }

  function reloadAll() {
    load()
    loadCatalog()
  }

  /**
   * ：卡片按 URL 的一键操作（v10 卡片按钮只凭 URL 工作）。四个动作服务端都会在需要时
   * 自动为该 URL 建采集行，所以新建了采集行就刷新目录让「已加入采集」标记出来。`busyKey` = `动作:url`，
   * 只让被点的那个按钮转圈。
   */
  const busyKey = ref('')

  function errorText(e: unknown) {
    return e instanceof ApiError || e instanceof Error ? e.message : t('views.common.operateFailed')
  }

  async function runSiteAction(key: string, action: () => Promise<void>) {
    busyKey.value = key
    try {
      await action()
    } catch (e) {
      message.error(errorText(e))
    } finally {
      busyKey.value = ''
    }
  }

  /**
   * 自定义数据源行：列表端点不返回接口地址（`conf` 含密钥，只在详情里给），所以同「检测」先取详情拿 `conf.url`
   * 与 `conf.collect_type` 再执行动作。
   */
  async function withRowUrl(
    record: ResourceHubProviderRow,
    key: string,
    action: (url: string, type?: number) => Promise<void> | void,
  ) {
    busyKey.value = key
    let url = ''
    let type: number | undefined
    try {
      const detail = await fetchResourceHubProvider(record.id)
      url = String(detail.conf?.url || '')
      type = Number(detail.conf?.collect_type) || undefined
    } catch (e) {
      message.error(errorText(e))
    } finally {
      busyKey.value = ''
    }
    if (!url) return
    await action(url, type)
  }

  /** 同步分类：服务端返回的 `message` 是 v10 文案的本地化结果 */
  function syncTypes(url: string) {
    if (!url) return
    return runSiteAction(`sync:${url}`, async () => {
      const res = await syncResourceSiteTypes(url)
      message.success(res.message || t('views.resource_hub.syncTypesDone', { added: res.added, skipped: res.skipped }))
      if (res.collect_created) await loadCatalog()
    })
  }

  /** 自动配置 = 自动绑定（已绑定不覆盖）+ 自动补建播放器（v10「自动配置」按钮） */
  function autoConfig(url: string, type?: number) {
    if (!url) return
    return runSiteAction(`config:${url}`, async () => {
      const res = await autoConfigResourceSite(url, type)
      message.success(t('views.resource_hub.autoConfigDone', { bound: res.bound, total: res.total, n: res.players_added }))
      if (res.collect_created) await loadCatalog()
    })
  }

  /** 进入资源库：服务端静默自动配置，随后进入该资源站的远端浏览页 */
  function quickCollect(url: string, type?: number) {
    if (!url) return
    return runSiteAction(`quick:${url}`, async () => {
      const res = await quickCollectResourceSite(url, type)
      router.push({
        path: `/mac/${String(route.meta?.moduleKey || '9')}/collect/browse`,
        query: { id: String(res.collect_id) },
      })
    })
  }

  // 加入定时采集（v10 `addTimming` 弹框：2/12/24/48/168 小时或全部，默认 24）
  const timingOpen = ref(false)
  const timingSaving = ref(false)
  const timingUrl = ref('')
  const timingHours = ref<ResourceHubTimingHours>(24)
  const timingOptions = computed(() =>
    RESOURCE_HUB_TIMING_HOURS.map((h) => ({ value: h, label: t(`views.resource_hub.timingHours.h${h}`) })),
  )

  function openTiming(url: string) {
    if (!url) return
    timingUrl.value = url
    timingHours.value = 24
    timingOpen.value = true
  }

  async function submitTiming() {
    timingSaving.value = true
    try {
      const res = await addResourceSiteTiming(timingUrl.value, timingHours.value)
      timingOpen.value = false
      message.success(t('views.resource_hub.timingDone'))
      if (res.collect_created) await loadCatalog()
    } catch (e) {
      message.error(errorText(e))
    } finally {
      timingSaving.value = false
    }
  }

  /**
   * 检测：失败同样是结果（服务端 502 + 把归类词落库），所以除了提示，
   * 还要把目录刷一遍让红点显出来——只弹个错误就完事会让这页看着没反应。
   */
  async function checkSite(site: ResourceHubSite) {
    checkingUrl.value = site.url
    try {
      const res = await checkResourceSite(site.url, Number(site.type) || undefined)
      message.success(t('views.resource_hub.detectOkTotal', { total: res?.total ?? 0, ms: res?.latency_ms ?? '—' }))
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.resource_hub.detectFailed'))
    } finally {
      checkingUrl.value = ''
      await loadCatalog()
    }
  }

  async function collectSite(site: ResourceHubSite) {
    try {
      const res = await addCatalogSiteToCollect(site.url)
      message.success(res.created ? t('views.resource_hub.k03168b') : t('views.resource_hub.k9fff9a'))
      await loadCatalog()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
    }
  }

  function syncStatusLabel(status: number | string) {
    return Number(status) === 1 ? t('views.resource_hub.success') : t('views.resource_hub.failed')
  }

  async function load() {
    loading.value = true
    try {
      const data = await fetchResourceHubProviders({ page: pager.page, limit: pager.limit })
      rows.value = data.list
      pager.total = data.total
      pager.page = data.page
      pager.limit = data.limit
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  function onPageChange(page: number, pageSize: number) {
    pager.page = page
    pager.limit = pageSize || pager.limit
    load()
  }

  async function openEdit(record: Record<string, unknown>) {
    const row = record as unknown as ResourceHubProviderRow
    try {
      const detail = await fetchResourceHubProvider(row.id)
      editId.value = row.id
      form.code = detail.code || row.code
      form.name = detail.name || row.name
      form.url = detail.conf?.url || ''
      form.mid = Number(detail.conf?.mid ?? 1)
      form.collect_type = Number(detail.conf?.collect_type ?? 1)
      form.enabled = Number(detail.enabled ?? 1) ? 1 : 0
      form.appid = detail.conf?.appid || ''
      form.appkey = detail.conf?.appkey || ''
      form.param = detail.conf?.param || ''
      formOpen.value = true
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    }
  }

  async function submitForm() {
    if (!form.name.trim() || !form.url.trim()) {
      message.warning(t('views.resource_hub.pleaseFillNameApiAddress'))
      return
    }
    formSaving.value = true
    try {
      if (editId.value) {
        await updateResourceHubProvider(editId.value, {
          name: form.name,
          enabled: form.enabled,
          url: form.url,
          mid: form.mid,
          collect_type: form.collect_type,
          appid: form.appid,
          appkey: form.appkey,
          param: form.param,
        })
        message.success(t('views.resource_hub.k8dfdd2'))
      } else {
        await createResourceHubProvider({
          code: form.code,
          name: form.name,
          url: form.url,
          mid: form.mid,
          collect_type: form.collect_type,
          appid: form.appid,
          appkey: form.appkey,
          param: form.param,
        })
        message.success(t('views.resource_hub.ka6def0'))
      }
      formOpen.value = false
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
    } finally {
      formSaving.value = false
    }
  }

  /** 自定义数据源也按 URL 检测（同一端点，不要求先加入采集） */
  async function checkRow(record: ResourceHubProviderRow) {
    try {
      const detail = await fetchResourceHubProvider(record.id)
      const url = String(detail.conf?.url || '')
      if (!url) {
        message.warning(t('views.resource_hub.pleaseFillNameApiAddress'))
        return
      }
      checkingUrl.value = url
      const res = await checkResourceSite(url, Number(detail.conf?.collect_type) || undefined)
      message.success(t('views.resource_hub.detectOkTotal', { total: res?.total ?? 0, ms: res?.latency_ms ?? '—' }))
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.resource_hub.detectFailed'))
    } finally {
      checkingUrl.value = ''
    }
  }

  async function addCollect(record: ResourceHubProviderRow) {
    try {
      const res = await addResourceHubToCollect(record.id)
      message.success(res.created ? t('views.resource_hub.k03168b') : t('views.resource_hub.k9fff9a'))
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
    }
  }

  async function openDetail(record: ResourceHubProviderRow) {
    try {
      const data = await fetchResourceHubProvider(record.id)
      detailJson.value = JSON.stringify(data, null, 2)
      detailOpen.value = true
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    }
  }

  function removeRow(record: ResourceHubProviderRow) {
    Modal.confirm({
      title: t('views.resource_hub.confirmDeleteDataSource', { name: record.name }),
      okType: 'danger',
      onOk: async () => {
        await deleteResourceHubProvider(record.id)
        message.success(t('views.resource_hub.alreadyDelete'))
        await load()
      },
    })
  }

  onMounted(() => {
    load()
    loadCatalog()
  })
</script>

<style scoped>
  .mac-rh__toolbar {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-bottom: 12px;
  }

  .mac-rh__alert {
    margin-bottom: 12px;
  }

  /* 分类分区标题（云端目录用） */
  .mac-rh__zone {
    margin-bottom: 4px;
  }

  .mac-rh__zone-title {
    display: flex;
    align-items: center;
    gap: 6px;
    margin: 12px 0 8px;
    color: var(--mac-admin-ink);
    font-weight: 600;
    font-size: 14px;
  }

  .mac-rh__zone-count {
    color: var(--mac-admin-muted);
    font-weight: 400;
    font-size: 12px;
  }

  .mac-rh__tag {
    margin-left: 4px;
  }

  /* 卡片网格：与旧版资源站中心同一种排布（自适应多列卡片，不是表格） */
  .mac-rh__grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(320px, 1fr));
    gap: 12px;
  }

  .mac-rh__card {
    padding: 12px;
    border: 1px solid var(--mac-admin-line);
    border-radius: 6px;
    transition: border-color 0.2s, box-shadow 0.2s;
  }

  .mac-rh__card:hover {
    border-color: #40cc92;
    box-shadow: 0 2px 8px rgb(64 204 146 / 15%);
  }

  .mac-rh__card-name {
    display: flex;
    align-items: center;
    margin-bottom: 4px;
    color: var(--mac-admin-ink);
    font-weight: 600;
    font-size: 14px;
  }

  .mac-rh__dot {
    flex: none;
    width: 8px;
    height: 8px;
    margin-right: 6px;
    border-radius: 50%;
  }

  .mac-rh__dot.is-on {
    background: #40cc92;
  }

  .mac-rh__dot.is-off {
    background: #d0d7de;
  }

  /* 检测失败（云端目录的状态点） */
  .mac-rh__dot.is-bad {
    background: #ff4d4f;
  }

  .mac-rh__card-url {
    margin-bottom: 6px;
    color: var(--mac-admin-muted);
    font-size: 12px;
    word-break: break-all;
  }

  .mac-rh__card-meta {
    margin-bottom: 8px;
    color: var(--mac-admin-muted);
    font-size: 12px;
  }

  .mac-rh__card-actions {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
  }

  /* 没有数据源时给一个虚线添加位（旧版同款） */
  .mac-rh__add-box {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    min-height: 132px;
    border: 2px dashed var(--mac-admin-line);
    border-radius: 6px;
    color: var(--mac-admin-muted);
    cursor: pointer;
    transition: border-color 0.2s, background 0.2s;
  }

  .mac-rh__add-box:hover {
    border-color: #40cc92;
    background: #f8fcff;
  }

  .mac-rh__add-icon {
    margin-bottom: 6px;
    font-size: 22px;
  }

  .mac-rh__pager {
    margin-top: 12px;
    text-align: right;
  }

  .mac-rh__detail {
    margin: 0;
    font-size: 12px;
    white-space: pre-wrap;
    word-break: break-all;
  }

  .mac-rh__hint {
    margin-top: 4px;
    color: rgb(0 0 0 / 45%);
    font-size: 12px;
    line-height: 1.5;
  }
</style>
