<template>
  <MacPageShell :title="$t('views.system.searchconfig.k10f4cb')" :loading="loading" :saving="saving" wide @save="save" @reset="load">
    <template #headerExtra>
      <a-button data-testid="search-log-open-btn" @click="logOpen = true">{{ $t('views.system.searchconfig.keywordLog') }}</a-button>
    </template>
    <a-form layout="vertical" class="mac-sys-form" data-testid="search-config-form">
      <a-form-item :label="$t('views.system.searchconfig.k89def4')">
        <a-switch v-model:checked="form.enabled" data-testid="search-config-enabled" />
      </a-form-item>
      <a-form-item :label="$t('views.system.searchconfig.recordKeywordLog')">
        <a-switch v-model:checked="form.query_log" data-testid="search-config-query-log" />
      </a-form-item>
      <a-form-item :label="$t('views.system.searchconfig.resultCacheMinute')">
        <a-input-number v-model:value="form.cache_minutes" :min="1" style="width: 160px" />
      </a-form-item>
      <a-form-item :label="$t('views.system.searchconfig.k3ceb1e')">
        <a-input-number v-model:value="form.suggest_limit" :min="1" :max="50" style="width: 160px" />
      </a-form-item>
      <a-form-item :label="$t('views.system.searchconfig.suggestMinChars')">
        <a-input-number v-model:value="form.suggest_min_chars" :min="1" :max="50" :precision="0" style="width: 160px" data-testid="search-config-suggest-min-chars" />
      </a-form-item>
      <a-form-item :label="$t('views.system.searchconfig.suggestCacheSec')">
        <a-input-number v-model:value="form.suggest_cache_sec" :min="0" :max="86400" :precision="0" style="width: 160px" data-testid="search-config-suggest-cache-sec" />
      </a-form-item>
      <a-form-item :label="$t('views.system.searchconfig.suggestRateIp')">
        <a-input-number v-model:value="form.suggest_rate_ip" :min="0" :max="100000" :precision="0" style="width: 160px" data-testid="search-config-suggest-rate-ip" />
      </a-form-item>
      <a-form-item :label="$t('views.system.searchconfig.suggestRateWindowSec')">
        <a-input-number v-model:value="form.suggest_rate_window_sec" :min="1" :max="86400" :precision="0" style="width: 160px" data-testid="search-config-suggest-rate-window" />
      </a-form-item>
      <a-form-item :label="$t('views.system.searchconfig.apiRateMax')">
        <a-input-number v-model:value="form.api_rate_max" :min="0" :max="100000" :precision="0" style="width: 160px" data-testid="search-config-api-rate-max" />
      </a-form-item>
      <a-form-item :label="$t('views.system.searchconfig.apiRateWindowSec')">
        <a-input-number v-model:value="form.api_rate_window_sec" :min="1" :max="86400" :precision="0" style="width: 160px" data-testid="search-config-api-rate-window" />
      </a-form-item>
      <a-form-item :label="$t('views.system.searchconfig.apiDedupeSec')">
        <a-input-number v-model:value="form.api_dedupe_sec" :min="0" :max="60" :precision="0" style="width: 160px" data-testid="search-config-api-dedupe" />
      </a-form-item>
      <a-form-item :label="$t('views.system.searchconfig.suggestOrder')">
        <a-radio-group v-model:value="form.suggest_order" data-testid="search-config-suggest-order">
          <a-radio value="popular">{{ $t('views.system.searchconfig.suggestOrderPopular') }}</a-radio>
          <a-radio value="id">{{ $t('views.system.searchconfig.suggestOrderId') }}</a-radio>
        </a-radio-group>
      </a-form-item>
      <a-form-item :label="$t('views.system.searchconfig.queryLogDedupeSec')">
        <a-input-number v-model:value="form.query_log_dedupe_sec" :min="0" :max="86400" :precision="0" style="width: 160px" data-testid="search-config-query-log-dedupe" />
      </a-form-item>
      <a-form-item :label="$t('views.system.searchconfig.hotCacheSec')">
        <a-input-number v-model:value="form.hot_cache_sec" :min="0" :max="86400" :precision="0" style="width: 160px" data-testid="search-config-hot-cache" />
      </a-form-item>
      <a-form-item :label="$t('views.system.searchconfig.vodSearchOptimise')">
        <a-checkbox-group v-model:value="form.vod_search_optimise" data-testid="search-config-vod-search-optimise">
          <a-checkbox value="frontend">{{ $t('views.system.searchconfig.vodSearchOptimiseFrontend') }}</a-checkbox>
          <a-checkbox value="collect">{{ $t('views.system.searchconfig.vodSearchOptimiseCollect') }}</a-checkbox>
        </a-checkbox-group>
      </a-form-item>
      <a-form-item :label="$t('views.system.searchconfig.apiGlobalRateMax')">
        <a-input-number v-model:value="form.api_global_rate_max" :min="0" :max="1000000" :precision="0" style="width: 160px" data-testid="search-config-api-global-rate-max" />
      </a-form-item>
      <a-form-item :label="$t('views.system.searchconfig.apiGlobalRateWindowSec')">
        <a-input-number v-model:value="form.api_global_rate_window_sec" :min="1" :max="86400" :precision="0" style="width: 160px" data-testid="search-config-api-global-rate-window" />
      </a-form-item>
      <a-form-item :label="$t('views.system.searchconfig.kbadf0d')">
        <a-input-number v-model:value="form.rate_max" :min="1" style="width: 160px" disabled />
      </a-form-item>
      <a-form-item :label="$t('views.system.searchconfig.k2db30e')">
        <a-input-number v-model:value="form.rate_window" :min="1" style="width: 160px" disabled />
      </a-form-item>
    </a-form>

    <!-- 关键词日志：只读，属搜索服务的下钻视图，用抽屉而不是新占菜单项 -->
    <a-drawer
      v-model:open="logOpen"
      :title="$t('views.system.searchconfig.searchKeywordLog')"
      width="1040"
      destroy-on-close
    >
      <SearchLogPanel />
    </a-drawer>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { reactive, ref } from 'vue'
  import { message } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import SearchLogPanel from '@/components/search/SearchLogPanel.vue'
  import { fetchSearchConfig, saveSearchConfig, type SearchConfigUi } from '@/api/searchConfig'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'SystemSearchConfigPage' })

  const loading = ref(false)
  const saving = ref(false)
  const logOpen = ref(false)
  const form = reactive<SearchConfigUi>({
    enabled: true,
    query_log: false,
    cache_minutes: 20160,
    suggest_limit: 10,
    rate_max: 30,
    rate_window: 60,
    verify: false,
    suggest_min_chars: 2,
    suggest_cache_sec: 180,
    suggest_rate_ip: 90,
    suggest_rate_window_sec: 60,
    api_rate_max: 120,
    api_rate_window_sec: 60,
    api_dedupe_sec: 1,
    suggest_order: 'popular',
    query_log_dedupe_sec: 120,
    hot_cache_sec: 600,
    vod_search_optimise: ['frontend', 'collect'],
    api_global_rate_max: 3000,
    api_global_rate_window_sec: 60,
  })

  async function load() {
    loading.value = true
    try {
      Object.assign(form, await fetchSearchConfig())
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  async function save() {
    saving.value = true
    try {
      Object.assign(form, await saveSearchConfig({ ...form }))
      message.success(t('views.common.saveSuccess'))
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
    } finally {
      saving.value = false
    }
  }

  load()
</script>

<style lang="less" scoped>
  @import '@/styles/system-config-form.less';

  .mac-sys-form__banner {
    margin-bottom: 16px;
  }
</style>
