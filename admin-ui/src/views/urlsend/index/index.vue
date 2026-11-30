<template>
  <MacPageShell
    :title="pageTitle"
    :loading="loading"
    :saving="saving"
    wide
    data-testid="urlsend-page"
    v-model:primary-tab="mainTab"
    :primary-tabs="primaryTabs"
    @save="saveConfig"
    @reset="load"
  >
    <template v-if="mainTab === 'config'">
      <a-alert
        type="info"
        show-icon
        class="mac-urlsend__banner"
        :message="$t('views.urlsend.index.siteUrlBanner', { url: siteUrl || '—' })"
      />
      <a-form layout="vertical" class="mac-sys-form" label-align="left" :colon="false" data-testid="urlsend-config-form">
        <a-form-item :label="$t('views.urlsend.index.autoPush')">
          <a-radio-group v-model:value="pushConfig.auto_push_enabled" data-testid="urlsend-auto-push">
            <a-radio :value="true">{{ $t('views.common.enable') }}</a-radio>
            <a-radio :value="false">{{ $t('views.common.disable') }}</a-radio>
          </a-radio-group>
          <p class="mac-urlsend__hint">{{ $t('views.urlsend.index.autoPushHint') }}</p>
        </a-form-item>
        <a-form-item :label="$t('views.urlsend.index.dailyQuota')">
          <a-input v-model:value="pushConfig.daily_quota" style="max-width: 200px" data-testid="urlsend-daily-quota" />
          <p class="mac-urlsend__hint">{{ $t('views.urlsend.index.dailyQuotaHint', { min: quotaLimit.min, max: quotaLimit.max }) }}</p>
        </a-form-item>
        <a-form-item :label="$t('views.urlsend.index.baiduSite')">
          <a-input v-model:value="pushConfig.baidu_site" style="max-width: 360px" :placeholder="siteOrigin" data-testid="urlsend-baidu-site" />
          <p class="mac-urlsend__hint">{{ $t('views.urlsend.index.baiduSiteHint') }}</p>
        </a-form-item>
        <a-form-item :label="$t('views.urlsend.index.baiduToken')">
          <a-input v-model:value="pushConfig.baidu_token" :maxlength="128" data-testid="urlsend-baidu-token" />
        </a-form-item>
        <a-form-item :label="$t('views.urlsend.index.baidufastToken')">
          <a-input v-model:value="pushConfig.baidufast_token" :maxlength="128" data-testid="urlsend-baidufast-token" />
          <p class="mac-urlsend__hint">{{ $t('views.urlsend.index.baidufastTokenHint') }}</p>
        </a-form-item>
        <a-form-item :label="$t('views.urlsend.index.bingKey')">
          <a-input v-model:value="pushConfig.bing_key" :maxlength="128" data-testid="urlsend-bing-key" />
        </a-form-item>
      </a-form>
    </template>

    <a-form v-else-if="mainTab === 'push'" layout="vertical" class="mac-sys-form" label-align="left" :colon="false" data-testid="urlsend-push-form">
      <a-form-item :label="$t('views.urlsend.index.k3acf55')">
        <a-select v-model:value="pushEngine" style="width: 160px" :options="endpointOptions" data-testid="urlsend-engine" />
      </a-form-item>
      <a-form-item :label="$t('views.urlsend.index.ke7b769')">
        <a-radio-group v-model:value="pushRange" data-testid="urlsend-range">
          <a-radio value="today">{{ $t('views.urlsend.index.rangeToday') }}</a-radio>
          <a-radio value="today_added">{{ $t('views.urlsend.index.rangeTodayAdded') }}</a-radio>
          <a-radio value="all">{{ $t('views.urlsend.index.rangeAll') }}</a-radio>
        </a-radio-group>
      </a-form-item>
      <a-form-item :label="$t('views.urlsend.index.k43a7af')">
        <a-select v-model:value="pushModule" style="width: 160px" :options="moduleOptions" data-testid="urlsend-module" />
      </a-form-item>
      <a-form-item :label="$t('views.urlsend.index.pushIds')">
        <a-input v-model:value="pushIds" style="max-width: 360px" :placeholder="$t('views.urlsend.index.pushIdsPlaceholder')" data-testid="urlsend-ids" />
      </a-form-item>
      <a-form-item :label="$t('views.urlsend.index.allPages')">
        <a-switch v-model:checked="pushAllPages" data-testid="urlsend-all-pages" />
        <p class="mac-urlsend__hint">{{ $t('views.urlsend.index.allPagesHint') }}</p>
      </a-form-item>
      <a-row :gutter="16">
        <a-col :xs="24" :md="12">
          <a-form-item :label="$t('views.urlsend.index.kf98f17')">
            <a-input v-model:value="pushLimit" style="max-width: 200px" data-testid="urlsend-limit" />
          </a-form-item>
        </a-col>
        <a-col :xs="24" :md="12">
          <a-form-item :label="$t('views.urlsend.index.kab7ccd')">
            <a-input v-model:value="pushPage" style="max-width: 200px" data-testid="urlsend-page" />
          </a-form-item>
        </a-col>
      </a-row>

      <div class="mac-urlsend__section-title">{{ $t('views.urlsend.index.k43a7af') }}</div>
      <div class="mac-flex-wrap mac-urlsend__modules">
        <a-button @click="pushScope('today', 1)">{{ $t('views.urlsend.index.k4a5e11') }}</a-button>
        <a-button @click="pushScope('all', 1)">{{ $t('views.urlsend.index.allVideo') }}</a-button>
        <a-button @click="pushScope('today', 2)">{{ $t('views.urlsend.index.k70ccfd') }}</a-button>
        <a-button @click="pushScope('all', 2)">{{ $t('views.urlsend.index.allArticle') }}</a-button>
        <a-button @click="pushScope('today', 3)">{{ $t('views.urlsend.index.k339015') }}</a-button>
        <a-button @click="pushScope('all', 3)">{{ $t('views.urlsend.index.allTopic') }}</a-button>
        <a-button @click="pushScope('today', 8)">{{ $t('views.urlsend.index.k86185e') }}</a-button>
        <a-button @click="pushScope('all', 8)">{{ $t('views.urlsend.index.allActor') }}</a-button>
        <a-button @click="pushScope('today', 9)">{{ $t('views.urlsend.index.kc0da20') }}</a-button>
        <a-button @click="pushScope('all', 9)">{{ $t('views.urlsend.index.allRole') }}</a-button>
        <a-button @click="pushScope('today', 11)">{{ $t('views.urlsend.index.kda0a2c') }}</a-button>
        <a-button @click="pushScope('all', 11)">{{ $t('views.urlsend.index.allUrl') }}</a-button>
        <a-button @click="pushScope('today', 12)">{{ $t('views.urlsend.index.k1171b8') }}</a-button>
        <a-button @click="pushScope('all', 12)">{{ $t('views.urlsend.index.allManga') }}</a-button>
      </div>

      <a-alert
        v-if="breakPointUrl"
        type="warning"
        show-icon
        class="mac-urlsend__break"
        :message="$t('views.urlsend.index.breakPointBanner', { url: breakPointUrl })"
      />

      <a-form-item>
        <a-button type="primary" :loading="pushing" data-testid="urlsend-submit" @click="submitPush">{{ $t('views.urlsend.index.k6ee39e') }}</a-button>
      </a-form-item>
    </a-form>

    <!-- 搜索引擎推送：登记单条内容地址 + 查看推送记录（不占用新菜单项） -->
    <template v-else>
      <a-form layout="vertical" class="mac-sys-form" label-align="left" :colon="false" data-testid="urlsend-seo-form">
        <a-form-item :label="$t('views.urlsend.index.kf83aa8')">
          <a-radio-group v-model:value="seoEndpoint" data-testid="urlsend-seo-endpoint">
            <a-radio v-for="opt in endpointOptions" :key="opt.value" :value="opt.value">
              {{ opt.label }}
            </a-radio>
          </a-radio-group>
        </a-form-item>
        <a-form-item :label="$t('views.urlsend.index.contentAddress')">
          <a-input
            v-model:value="seoUrl"
            style="max-width: 480px"
            placeholder="https://example.com/vod/1.html"
            data-testid="urlsend-seo-url"
            @press-enter="submitSeoPush"
          />
        </a-form-item>
        <a-form-item>
          <div class="mac-flex-wrap">
            <a-button type="primary" :loading="seoSubmitting" data-testid="urlsend-seo-submit" @click="submitSeoPush">
              {{ $t('views.urlsend.index.k7e104e') }}
            </a-button>
            <span v-if="seoQuota" class="mac-urlsend__quota" data-testid="urlsend-seo-quota">
              {{ $t('views.urlsend.index.k230684') }} {{ seoQuota.used_today }} / {{ seoQuota.daily_quota }} {{ $t('views.urlsend.index.kcc1bac') }}
            </span>
          </div>
        </a-form-item>
      </a-form>

      <a-alert
        v-if="seoMessage"
        :type="seoMessage.type"
        show-icon
        class="mac-urlsend__seo-result"
        :message="seoMessage.text"
        data-testid="urlsend-seo-result"
      />

      <a-table
        v-if="batchSites.length"
        :columns="batchSiteColumns"
        :data-source="batchSites"
        :pagination="false"
        row-key="domain"
        size="small"
        class="mac-urlsend__batch-sites"
        data-testid="urlsend-batch-sites"
      >
        <template #bodyCell="{ column, record }">
          <template v-if="column.key === 'site_id'">
            {{ record.site_id === null ? $t('views.urlsend.index.batchSiteDefault') : `#${record.site_id}` }}
          </template>
        </template>
      </a-table>

      <div class="mac-urlsend__section-title">{{ $t('views.urlsend.index.k43ad3b') }}</div>
      <div class="mac-flex-wrap mac-urlsend__toolbar">
        <a-radio-group
          v-model:value="seoStatusFilter"
          :options="SEO_STATUS_FILTER_OPTIONS"
          data-testid="urlsend-seo-status-filter"
        />
        <a-radio-group
          v-model:value="seoEndpointFilter"
          :options="endpointFilterOptions"
          data-testid="urlsend-seo-endpoint-filter"
        />
        <a-button size="small" :loading="seoListLoading" data-testid="urlsend-seo-refresh" @click="reloadSeoList">
          {{ $t('views.common.refresh') }}
        </a-button>
      </div>

      <a-spin :spinning="seoListLoading">
        <div v-if="seoItems.length" class="mac-urlsend__records" data-testid="urlsend-seo-list">
          <div v-for="row in seoItems" :key="row.id" class="mac-urlsend__record">
            <div class="mac-urlsend__record-main">
              <a-tag :color="seoStatusColor(row.status)">{{ seoStatusLabel(row.status) }}</a-tag>
              <span class="mac-urlsend__record-endpoint">{{ seoEndpointLabel(row.endpoint) }}</span>
              <span class="mac-urlsend__record-domain" :data-testid="`urlsend-seo-domain-${row.id}`">{{ row.domain || '—' }}</span>
              <span class="mac-urlsend__record-url" :title="row.url">{{ row.url }}</span>
            </div>
            <div class="mac-urlsend__record-side">
              <span class="mac-urlsend__record-time">{{ row.created_at }}</span>
              <a
                :data-testid="`urlsend-seo-detail-link-${row.id}`"
                @click="openSeoDetail(row.id)"
              >
                {{ $t('views.common.detail') }}
              </a>
            </div>
          </div>
        </div>
        <a-empty v-else :description="seoListLoading ? $t('views.urlsend.index.loading') : $t('views.urlsend.index.noPushRecords')" data-testid="urlsend-seo-empty" />
      </a-spin>

      <a-pagination
        v-if="seoTotal > seoPageSize"
        class="mac-urlsend__pager"
        size="small"
        :current="seoPage"
        :page-size="seoPageSize"
        :total="seoTotal"
        :show-size-changer="false"
        data-testid="urlsend-seo-pager"
        @change="onSeoPageChange"
      />
    </template>

    <a-drawer
      v-model:open="seoDetailOpen"
      :title="$t('views.urlsend.index.kceac5a')"
      width="520"
      destroy-on-close
      data-testid="urlsend-seo-detail-drawer"
    >
      <a-descriptions v-if="seoDetail" :column="1" bordered size="small" data-testid="urlsend-seo-detail">
        <a-descriptions-item :label="$t('views.urlsend.index.code')">{{ seoDetail.id }}</a-descriptions-item>
        <a-descriptions-item :label="$t('views.urlsend.index.kf83aa8')">{{ seoEndpointLabel(seoDetail.endpoint) }}</a-descriptions-item>
        <a-descriptions-item :label="$t('views.urlsend.index.contentAddress')">{{ seoDetail.url }}</a-descriptions-item>
        <a-descriptions-item :label="$t('views.common.status')">{{ seoStatusLabel(seoDetail.status) }}</a-descriptions-item>
        <a-descriptions-item v-if="seoDetail.response_status" :label="$t('views.urlsend.index.kc1907c')">
          {{ seoDetail.response_status }}
        </a-descriptions-item>
        <a-descriptions-item v-if="seoDetail.status === 'failed'" :label="$t('views.urlsend.index.k13d5f2')">
          <span data-testid="urlsend-seo-detail-reason">{{ seoFailReasonLabel(seoDetail.error_code, seoDetail.error_message) }}</span>
        </a-descriptions-item>
        <a-descriptions-item :label="$t('views.urlsend.index.k1ab854')">{{ seoDetail.created_at }}</a-descriptions-item>
        <a-descriptions-item :label="$t('views.urlsend.index.updateTime')">{{ seoDetail.updated_at }}</a-descriptions-item>
      </a-descriptions>
    </a-drawer>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, ref, watch } from 'vue'
  import { message } from 'ant-design-vue'
  import type { V11Data } from '@/api/generated/helpers'
  import type { SeoPushBatchRequestModule } from '@/api/generated/models/seoPushBatchRequestModule'
  import type { SeoPushBatchRequestEndpoint } from '@/api/generated/models/seoPushBatchRequestEndpoint'
  import type { SeoPushBatchResult } from '@/api/generated/models/seoPushBatchResult'
  import type { SeoPushBatchRequestScope } from '@/api/generated/models/seoPushBatchRequestScope'
  import { adminSeoPushBatch } from '@/api/generated/endpoints/admin-seo-push'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import {
    SEO_DAILY_QUOTA_LIMIT,
    fetchSeoPushConfig,
    fetchSiteUrl,
    saveSeoPushConfig,
    type SeoPushConfig,
  } from '@/api/seoConfig'
  import {
    SEO_ENDPOINTS,
    SEO_STATUS_FILTER_OPTIONS,
    createSeoPush,
    fetchSeoPushDetail,
    fetchSeoPushList,
    seoFailReasonLabel,
    seoPushErrorMessage,
    seoStatusLabel,
    type SeoPushQuota,
    type SeoPushTask,
  } from '@/api/seoPush'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'UrlsendIndexPage' })

  const primaryTabs = computed(() => [
    { id: 'config', label: t('views.urlsend.index.k28deb4') },
    { id: 'push', label: t('views.urlsend.index.kd9abd2') },
    { id: 'seo', label: t('views.urlsend.index.k9f4f76') },
  ])

  const loading = ref(false)
  const saving = ref(false)
  const pushing = ref(false)
  const pageTitle = computed(() => t('views.urlsend.index.k39a303'))
  const siteUrl = ref('')
  const breakPointUrl = ref('')
  /** 推送配置（`config.seo` 的推送切片，5 个字段；密钥按掩码约定回显） */
  const pushConfig = ref<SeoPushConfig>({
    auto_push_enabled: false,
    daily_quota: '' as unknown as number,
    baidu_site: '',
    baidu_token: '',
    baidufast_token: '',
    bing_key: '',
  })
  const quotaLimit = SEO_DAILY_QUOTA_LIMIT
  const mainTab = ref('config')

  const pushEngine = ref('baidu')
  type PushScope = SeoPushBatchRequestScope

  /** v10 推送页的「今日」+「按添加时间」（`range=1`）→ `today_added` */
  const pushRange = ref<PushScope>('today')
  /** v10 推送页的 `ids`：逗号分隔的内容 id，与范围同时成立 */
  const pushIds = ref('')
  /** 顶部「开始推送」用哪个模块；下面那排按钮是「按模块推送」的快捷方式 */
  const pushModule = ref('vod')
  const pushLimit = ref('50')
  const pushPage = ref('1')
  /** v10 推送页推完一页自动跳下一页：开着时后续页由队列逐页接力 */
  const pushAllPages = ref(true)

  /** 推送目标：值取自契约枚举，文案在 `views.urlsend.index.endpoints.*` */
  const endpointOptions = computed(() => SEO_ENDPOINTS.map((value) => ({ value, label: t(`views.urlsend.index.endpoints.${value}`) })))
  const endpointFilterOptions = computed(() => [{ label: t('views.common.all'), value: '' }, ...endpointOptions.value])
  function seoEndpointLabel(value: string | undefined | null): string {
    if (!value) return '—'
    return (SEO_ENDPOINTS as string[]).includes(value) ? t(`views.urlsend.index.endpoints.${value}`) : value
  }
  /** 百度站点留空时后端用的回退值（站点地址的协议+主机），作占位提示 */
  const siteOrigin = computed(() => {
    try {
      return siteUrl.value ? new URL(siteUrl.value).origin : ''
    } catch {
      return ''
    }
  })

  /* ── 搜索引擎推送 ── */

  const seoEndpoint = ref('baidu')
  const seoUrl = ref('')
  const seoSubmitting = ref(false)
  const seoMessage = ref<{ type: 'success' | 'warning' | 'error'; text: string } | null>(null)
  /** 最近一次批量推送的按站点结果（18W-5 多站扇出；单站/默认站点时不展示） */
  const batchSites = ref<SeoPushBatchResult['sites']>([])
  const batchSiteColumns = computed(() => [
    { title: t('views.urlsend.index.batchSiteCol'), key: 'site_id', width: 110 },
    { title: t('views.urlsend.index.batchDomainCol'), dataIndex: 'domain', key: 'domain' },
    { title: t('views.urlsend.index.batchAcceptedCol'), dataIndex: 'accepted', key: 'accepted', width: 90 },
    { title: t('views.urlsend.index.batchSkippedCol'), dataIndex: 'skipped', key: 'skipped', width: 90 },
    { title: t('views.urlsend.index.batchQuotaCol'), dataIndex: 'quota_left', key: 'quota_left', width: 100 },
  ])
  const seoQuota = ref<SeoPushQuota | null>(null)

  const seoItems = ref<SeoPushTask[]>([])
  const seoTotal = ref(0)
  const seoPage = ref(1)
  const seoPageSize = 10
  const seoStatusFilter = ref('')
  const seoEndpointFilter = ref('')
  const seoListLoading = ref(false)
  const seoLoaded = ref(false)

  const seoDetailOpen = ref(false)
  const seoDetail = ref<SeoPushTask | null>(null)

  function seoStatusColor(status: string): string {
    if (status === 'done') return 'green'
    if (status === 'failed') return 'red'
    return 'blue'
  }

  function quotaText(v: number) {
    return String(v)
  }

  async function load() {
    loading.value = true
    try {
      const [cfg, url] = await Promise.all([fetchSeoPushConfig(), fetchSiteUrl()])
      // #709：横幅与百度站点占位都要站点地址（百度站点留空时后端就用它的协议+主机）
      siteUrl.value = url
      pushConfig.value = { ...cfg, daily_quota: quotaText(cfg.daily_quota) as unknown as number }
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  /** 提交前自检：配额必须是整数且在范围内（短文本没有 min/max，只能自己拦） */
  async function saveConfig() {
    const raw = String(pushConfig.value.daily_quota ?? '').trim()
    if (!/^\d+$/.test(raw) || Number(raw) < quotaLimit.min || Number(raw) > quotaLimit.max) {
      message.warning(t('views.urlsend.index.quotaInvalid', { min: quotaLimit.min, max: quotaLimit.max }))
      return
    }
    saving.value = true
    try {
      await saveSeoPushConfig({ ...pushConfig.value, daily_quota: Number(raw) })
      message.success(t('views.urlsend.index.saved'))
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.urlsend.index.saveFailed'))
    } finally {
      saving.value = false
    }
  }

  /** 模块按钮的 mid（v10 用法）→ 端点 `module` 枚举 */
  const MID_TO_MODULE: Record<number, SeoPushBatchRequestModule> = {
    1: 'vod',
    2: 'art',
    3: 'topic',
    8: 'actor',
    9: 'role',
    11: 'website',
    12: 'manga',
  }

  const moduleOptions = computed(() =>
    Object.entries(MID_TO_MODULE).map(([mid, module]) => ({
      value: module,
      label: MODULE_LABELS.value[module] || module,
    })),
  )

  const MODULE_LABELS = computed<Record<string, string>>(() => ({
    vod: t('views.urlsend.index.k4a5e11'),
    art: t('views.urlsend.index.k70ccfd'),
    topic: t('views.urlsend.index.k339015'),
    actor: t('views.urlsend.index.k86185e'),
    role: t('views.urlsend.index.kc0da20'),
    website: t('views.urlsend.index.kda0a2c'),
    manga: t('views.urlsend.index.k1171b8'),
  }))

  async function pushScope(scope: PushScope, mid: number) {
    const module = MID_TO_MODULE[mid]
    if (!module) return
    await runPush({ module, scope })
  }

  async function submitPush() {
    await runPush({ module: pushModule.value as SeoPushBatchRequestModule, scope: pushRange.value })
  }

  /**
   * 批量推送：服务端按 `module` 枚举已发布未回收的内容、按当前生效路由拼绝对地址
   * 逐条入队，并按 `config.seo.daily_quota` 截断——**配额用完的计入 skipped、不报错**，
   * 所以要如实把「接收/跳过/剩余配额」三个数都摆出来，别只说成功。
   */
  async function runPush(opts: { module: SeoPushBatchRequestModule; scope: PushScope }) {
    const idText = pushIds.value.trim()
    const ids = idText === '' ? [] : idText.split(/[,，\s]+/).filter((v) => v !== '').map((v) => Number(v))
    if (ids.some((id) => !Number.isInteger(id) || id < 1) || ids.length > 1000) {
      message.warning(t('views.urlsend.index.pushIdsInvalid'))
      return
    }
    const limit = Number(pushLimit.value || 0)
    const page = Number(pushPage.value || 0)
    if (!Number.isInteger(limit) || limit < 1 || limit > 2000) {
      message.warning(t('views.urlsend.index.pushLimitInvalid'))
      return
    }
    if (!Number.isInteger(page) || page < 1) {
      message.warning(t('views.urlsend.index.pushPageInvalid'))
      return
    }
    pushing.value = true
    try {
      const res = (await adminSeoPushBatch({
        endpoint: pushEngine.value as SeoPushBatchRequestEndpoint,
        module: opts.module,
        scope: opts.scope,
        ...(ids.length ? { ids } : {}),
        limit,
        page,
        all_pages: pushAllPages.value,
      })) as unknown as V11Data<SeoPushBatchResult>
      const sites = Array.isArray(res?.sites) ? res.sites : []
      if (sites.length > 1) {
        // 多站扇出：逐站结果摆进结果条（message 装不下这么多信息）
        seoMessage.value = { type: 'success', text: t('views.urlsend.index.pushedBatchSites', { accepted: res?.accepted ?? 0, skipped: res?.skipped ?? 0 }) }
        batchSites.value = sites
      } else {
        batchSites.value = []
        message.success(
          t('views.urlsend.index.pushedBatch', {
            accepted: res?.accepted ?? 0,
            skipped: res?.skipped ?? 0,
            quota: res?.quota_left ?? 0,
          }),
        )
      }
      if (res?.next_page) message.info(t('views.urlsend.index.allPagesQueued', { page: res.next_page }))
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.urlsend.index.pushFailed'))
    } finally {
      pushing.value = false
    }
  }

  /** 打开页签时才拉记录（不与页面加载耦合） */
  watch(mainTab, (tab) => {
    if (tab === 'seo' && !seoLoaded.value) loadSeoList()
  })

  function reloadSeoList() {
    return loadSeoList()
  }

  async function loadSeoList() {
    seoListLoading.value = true
    try {
      const data = await fetchSeoPushList({
        page: seoPage.value,
        per_page: seoPageSize,
        status: seoStatusFilter.value,
        endpoint: seoEndpointFilter.value,
      })
      seoItems.value = data.items || []
      seoTotal.value = data.pagination?.total ?? 0
      seoQuota.value = data.quota || null
      seoLoaded.value = true
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.urlsend.index.kd068cd'))
    } finally {
      seoListLoading.value = false
    }
  }

  function onSeoPageChange(page: number) {
    seoPage.value = page
    loadSeoList()
  }

  /** 换筛选条件回到第一页再查 */
  watch([seoStatusFilter, seoEndpointFilter], () => {
    seoPage.value = 1
    if (seoLoaded.value) loadSeoList()
  })

  async function submitSeoPush() {
    const url = seoUrl.value.trim()
    if (!url) {
      seoMessage.value = { type: 'warning', text: t('views.urlsend.index.k9c156f') }
      return
    }

    seoSubmitting.value = true
    seoMessage.value = null
    try {
      const task = await createSeoPush(seoEndpoint.value, url)
      seoMessage.value = { type: 'success', text: t('views.urlsend.index.seoRegisteredHint', { id: task.id }) }
      seoUrl.value = ''
      await loadSeoList()
    } catch (e) {
      // 配额用尽等失败一律如实展示，不自动重试
      seoMessage.value = { type: 'error', text: seoPushErrorMessage(e) }
    } finally {
      seoSubmitting.value = false
    }
  }

  async function openSeoDetail(id: number) {
    try {
      seoDetail.value = await fetchSeoPushDetail(id)
      seoDetailOpen.value = true
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.urlsend.index.k696228'))
    }
  }

  onMounted(load)
</script>

<style lang="less" scoped>
  @import '@/styles/system-config-form.less';

  .mac-urlsend__hint {
    margin: 6px 0 0;
    color: rgba(0, 0, 0, 0.45);
    font-size: 12px;
  }

  .mac-urlsend__banner {
    margin-bottom: 16px;
  }

  .mac-urlsend__section-title {
    margin: 8px 0 12px;
    color: var(--mac-admin-ink, #1a2233);
    font-size: 14px;
    font-weight: 600;
  }

  .mac-urlsend__modules {
    margin-bottom: 16px;
    gap: 8px;
  }

  .mac-urlsend__break {
    margin-bottom: 16px;
  }

  .mac-urlsend__toolbar {
    margin-bottom: 12px;
  }

  .mac-urlsend__quota {
    color: var(--mac-admin-muted, #64748b);
    font-size: 13px;
  }

  .mac-urlsend__seo-result {
    margin-bottom: 16px;
  }

  .mac-urlsend__records {
    display: flex;
    flex-direction: column;
    gap: 8px;
  }

  .mac-urlsend__record {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding: 10px 12px;
    background: var(--mac-admin-header, #fff);
    border: 1px solid var(--mac-admin-line, #e8edf3);
    border-radius: var(--mac-admin-radius-sm, 8px);
  }

  .mac-urlsend__record-main {
    display: flex;
    align-items: center;
    gap: 10px;
    min-width: 0;
  }

  .mac-urlsend__record-endpoint {
    flex: 0 0 auto;
    color: var(--mac-admin-ink, #1a2233);
    font-size: 13px;
  }

  .mac-urlsend__record-domain {
    max-width: 220px;
    overflow: hidden;
    color: var(--mac-admin-muted, #64748b);
    font-size: 13px;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  .mac-urlsend__batch-sites {
    margin-bottom: 12px;
  }

  .mac-urlsend__record-url {
    overflow: hidden;
    color: var(--mac-admin-muted, #64748b);
    font-size: 13px;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  .mac-urlsend__record-side {
    display: flex;
    flex: 0 0 auto;
    align-items: center;
    gap: 12px;
  }

  .mac-urlsend__record-time {
    color: var(--mac-admin-muted, #64748b);
    font-size: 13px;
  }

  .mac-urlsend__pager {
    margin-top: 14px;
    text-align: right;
  }
</style>
