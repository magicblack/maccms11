<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <a-alert
      v-if="!cloudEnabled"
      type="warning"
      show-icon
      class="mac-tpl-market__banner"
      :message="$t('views.template_market.index.k2930c5')"
      data-testid="template-market-disabled"
    />
    <a-alert
      v-else-if="cloudError"
      type="error"
      show-icon
      class="mac-tpl-market__banner"
      :message="cloudErrorMessage"
      :description="items.length ? $t('views.template_market.index.cachedCatalogTip') : undefined"
      data-testid="template-market-error"
    />
    <a-alert type="info" show-icon class="mac-tpl-market__banner" :message="$t('views.template_market.index.k6eee37')" />

    <div class="mac-flex-wrap mac-tpl-market__toolbar">
      <a-button
        type="primary"
        :disabled="!cloudEnabled"
        :loading="refreshing"
        data-testid="template-market-refresh"
        @click="refresh"
      >
        {{ $t('views.template_market.index.refreshMarket') }}
      </a-button>
      <a-tag v-if="activeDir">{{ $t('views.template_market.index.currentEnable') }}<b>{{ activeDir }}</b></a-tag>
      <a-select
        v-if="cloudEnabled"
        v-model:value="tagFilter"
        allow-clear
        :placeholder="$t('views.template_market.index.tagFilter')"
        style="width: 160px"
        :options="tagOptions"
      />
    </div>

    <template v-if="cloudEnabled">
      <h3 class="mac-tpl-market__section">{{ $t('views.template_market.index.kd15c66') }}</h3>
      <div class="mac-tpl-market__grid" data-testid="template-market-grid">
        <a-card
          v-for="item in filteredItems"
          :key="item.id ?? item.dir"
          size="small"
          class="mac-tpl-market__card"
          :hoverable="true"
          data-testid="template-market-item"
          :data-dir="item.dir"
        >
          <div class="mac-tpl-market__thumb">
            <img v-if="item.preview" :src="item.preview" alt="" />
            <span v-else>{{ $t('views.template_market.index.ka3c713') }}</span>
          </div>
          <div class="mac-tpl-market__body">
            <div class="mac-tpl-market__title">
              {{ item.name }}
              <a-tag v-if="item.active" color="green" size="small">{{ $t('views.template_market.index.current') }}</a-tag>
              <a-tag v-else-if="item.installed" color="gold" size="small">{{ $t('views.template_market.index.k9d5bf2') }}</a-tag>
              <a-tag v-if="isUpgradable(item)" color="blue" size="small" data-testid="template-market-upgradable">
                {{ $t('views.template_market.index.upgradable') }}
              </a-tag>
              <a-tag v-if="item.in_catalog === false" size="small">{{ $t('views.template_market.index.notInCatalog') }}</a-tag>
            </div>
            <div class="mac-tpl-market__meta">
              {{ item.dir }} · {{ versionLabel(item.version || '1.0') }}
              <template v-if="item.installed && item.local_version">
                · {{ $t('views.template_market.index.localVersion') }} {{ versionLabel(item.local_version) }}
              </template>
            </div>
            <div class="mac-tpl-market__desc">{{ item.desc || item.intro || '—' }}</div>
            <div v-if="item.tags?.length" class="mac-tpl-market__tags">
              <a-tag v-for="tag in item.tags" :key="tag">{{ tag }}</a-tag>
            </div>
            <div class="mac-flex-wrap mac-tpl-market__actions">
              <a-button
                v-if="!item.installed && item.id"
                size="small"
                type="primary"
                data-testid="template-market-install"
                @click="install(item, false)"
              >
                {{ $t('views.template_market.index.ke655a4') }}
              </a-button>
              <a-button v-if="item.installed && !item.active" size="small" @click="activate(item.dir)">
                {{ $t('views.common.enable') }}
              </a-button>
              <a-button
                v-if="item.installed && item.id"
                size="small"
                data-testid="template-market-reinstall"
                @click="install(item, true)"
              >
                {{ $t('views.template_market.index.k4554c1') }}
              </a-button>
            </div>
          </div>
        </a-card>
        <a-empty v-if="!filteredItems.length" class="mac-tpl-market__empty" :description="$t('views.template_market.index.k86ab9b')" />
      </div>
    </template>

    <h3 class="mac-tpl-market__section">{{ $t('views.template_market.index.k64eafa') }}</h3>
    <div class="mac-tpl-market__grid" data-testid="template-market-local">
      <a-card v-for="loc in localTemplates" :key="loc.dir" size="small" class="mac-tpl-market__card" :data-dir="loc.dir">
        <div class="mac-tpl-market__title">
          {{ loc.name }}
          <a-tag v-if="loc.active" color="green" size="small">{{ $t('views.template_market.index.current') }}</a-tag>
        </div>
        <div class="mac-tpl-market__meta">{{ loc.dir }} <template v-if="loc.version">· {{ versionLabel(loc.version) }}</template></div>
        <a-button
          v-if="!loc.active"
          size="small"
          type="primary"
          class="mac-tpl-market__activate"
          data-testid="template-market-local-activate"
          @click="activate(loc.dir)"
        >
          {{ $t('views.common.enable') }}
        </a-button>
      </a-card>
    </div>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, ref } from 'vue'
  import { Modal, message } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import { useI18n } from '@/hooks/useI18n'
  import { ApiError } from '@/adapters/http'
  import {
    adminTemplateMarketActivate,
    adminTemplateMarketIndex,
    adminTemplateMarketInstall,
    adminTemplateMarketRefresh,
  } from '@/api/generated/endpoints/admin-template-market'
  import type { AdminTemplateMarketIndex200AllOfData } from '@/api/generated/models/adminTemplateMarketIndex200AllOfData'
  import type { AdminTemplateMarketRefresh200AllOfData } from '@/api/generated/models/adminTemplateMarketRefresh200AllOfData'
  import type { TemplateMarketItem } from '@/api/generated/models/templateMarketItem'
  import type { TemplateMarketLocalItem } from '@/api/generated/models/templateMarketLocalItem'

  const { t } = useI18n()

  defineOptions({ name: 'TemplateMarketPage' })

  /** 目录项透传的展示字段（契约 additionalProperties） */
  type MarketItem = TemplateMarketItem & { desc?: string; intro?: string; preview?: string; in_catalog?: boolean }

  const pageTitle = computed(() => t('views.template_market.index.templateMarket'))
  const loading = ref(false)
  const refreshing = ref(false)
  const cloudEnabled = ref(true)
  const cloudError = ref<string | null>(null)
  const tagFilter = ref<string>()
  const items = ref<MarketItem[]>([])
  const localTemplates = ref<TemplateMarketLocalItem[]>([])
  const activeDir = computed(() => localTemplates.value.find((loc) => loc.active)?.dir || '')

  const tagOptions = computed(() =>
    [...new Set(items.value.flatMap((item) => item.tags || []))].map((tag) => ({ label: tag, value: tag })),
  )
  const filteredItems = computed(() => {
    if (!tagFilter.value) return items.value
    return items.value.filter((item) => item.tags?.includes(tagFilter.value!))
  })

  /** 照 v10 的提示口径：签名无效单独提示，其它（拉取 / 格式）给对应文案 */
  function errorMessage(error: string | null | undefined): string {
    if (error === 'signature') return t('views.template_market.index.signatureInvalid')
    if (error === 'format') return t('views.template_market.index.cloudFormatFail')
    return t('views.template_market.index.cloudFetchFail')
  }

  const cloudErrorMessage = computed(() => errorMessage(cloudError.value))

  /** 照 v10 显示成 `v1.0`；info.ini 自己写了 `V1.0` 这类前缀时不再叠一个 */
  function versionLabel(version: string): string {
    return `v${version.replace(/^v/i, '')}`
  }

  /** 已安装且本地版本与目录版本不同 → 可升级 */
  function isUpgradable(item: MarketItem): boolean {
    return item.installed && !!item.local_version && !!item.version && item.in_catalog !== false && item.local_version !== item.version
  }

  /** `GET /admin/template-market`：目录（开关关闭时服务端不发出站请求）与本地已安装列表 */
  async function load() {
    loading.value = true
    try {
      const data = (await adminTemplateMarketIndex()) as unknown as AdminTemplateMarketIndex200AllOfData
      cloudEnabled.value = data.enabled
      cloudError.value = data.enabled ? data.error : null
      items.value = (data.items || []) as MarketItem[]
      localTemplates.value = data.local || []
    } catch (e) {
      message.error(e instanceof ApiError ? e.message : t('views.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  async function refresh() {
    if (!cloudEnabled.value) return
    refreshing.value = true
    try {
      const data = (await adminTemplateMarketRefresh()) as unknown as AdminTemplateMarketRefresh200AllOfData
      if (data.error) message.warning(errorMessage(data.error))
      else message.success(t('views.template_market.index.refreshOk', { count: data.count }))
      await load()
    } catch (e) {
      message.error(e instanceof ApiError ? e.message : t('views.common.loadFailed'))
    } finally {
      refreshing.value = false
    }
  }

  /** 安装 / 重装前照 v10 弹安装风险确认 */
  function install(item: MarketItem, reinstall: boolean) {
    if (!item.id) return
    const id = item.id
    Modal.confirm({
      title: t('views.template_market.index.riskInstallTitle'),
      content: `${t(reinstall ? 'views.template_market.index.confirmReinstall' : 'views.template_market.index.confirmInstall')}\n\n${t('views.template_market.index.riskInstallBody')}`,
      okText: t('views.template_market.index.btnInstallConfirm'),
      cancelText: t('views.template_market.index.btnInstallCancel'),
      okType: 'danger',
      class: 'mac-tpl-market__confirm',
      onOk: async () => {
        try {
          await adminTemplateMarketInstall({ id })
          message.success(t('views.template_market.index.installOk'))
          await load()
        } catch (e) {
          message.error(e instanceof ApiError ? e.message : t('views.template_market.index.k6f5b5e'))
        }
      },
    })
  }

  /** 启用：市场包与内建模板同一个入口（`POST /admin/template-market/activate`） */
  function activate(dir: string) {
    Modal.confirm({
      title: t('views.template_market.index.confirmActivate'),
      onOk: async () => {
        try {
          await adminTemplateMarketActivate({ dir })
          message.success(t('views.template_market.index.templateAlreadyEnable'))
          await load()
        } catch (e) {
          message.error(e instanceof ApiError ? e.message : t('views.template_market.index.enableFailed'))
        }
      },
    })
  }

  onMounted(load)
</script>

<style lang="less" scoped>
  .mac-tpl-market__banner {
    margin-bottom: 12px;
  }

  .mac-tpl-market__toolbar {
    margin-bottom: 16px;
    gap: 8px;
    align-items: center;
  }

  .mac-tpl-market__section {
    margin: 20px 0 12px;
    font-size: 16px;
    border-left: 3px solid #4f46e5;
    padding-left: 8px;
  }

  .mac-tpl-market__grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(280px, 1fr));
    gap: 14px;
  }

  .mac-tpl-market__card {
    overflow: hidden;
  }

  .mac-tpl-market__thumb {
    height: 120px;
    background: linear-gradient(135deg, #f5f7fa, #e8ecf4);
    display: flex;
    align-items: center;
    justify-content: center;
    overflow: hidden;
    margin: -12px -12px 12px;
  }

  .mac-tpl-market__thumb img {
    width: 100%;
    height: 100%;
    object-fit: cover;
  }

  .mac-tpl-market__title {
    font-weight: 600;
    margin-bottom: 4px;
    display: flex;
    align-items: center;
    gap: 6px;
    flex-wrap: wrap;
  }

  .mac-tpl-market__meta {
    font-size: 12px;
    color: #999;
    margin-bottom: 8px;
  }

  .mac-tpl-market__desc {
    font-size: 13px;
    color: #666;
    min-height: 40px;
    margin-bottom: 8px;
  }

  .mac-tpl-market__tags {
    margin-bottom: 8px;
  }

  .mac-tpl-market__actions {
    gap: 8px;
  }

  .mac-tpl-market__activate {
    margin-top: 8px;
  }

  .mac-tpl-market__empty {
    grid-column: 1 / -1;
  }

  :global(.mac-tpl-market__confirm .ant-modal-confirm-content) {
    white-space: pre-line;
  }
</style>
