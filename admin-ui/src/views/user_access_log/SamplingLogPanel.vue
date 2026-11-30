<template>
  <div>
    <a-alert
      type="info"
      show-icon
      class="mac-access__alert"
      :message="$t('views.user_access_log.sampleTip')"
      :description="$t('views.user_access_log.rangeTip', { n: maxRangeDays })"
      data-testid="access-log-tip"
    />

    <a-card size="small" class="mac-access__config" :title="$t('views.user_access_log.configTitle')">
      <div class="mac-flex-wrap">
        <a-form-item :label="$t('views.user_access_log.sampleRate')" class="mac-access__config-item">
          <a-input
            v-model:value="sampleRate"
            style="width: 120px"
            data-testid="access-log-sample-rate"
            @press-enter="saveConfig"
          />
        </a-form-item>
        <a-button type="primary" :loading="configSaving" data-testid="access-log-config-save" @click="saveConfig">
          {{ $t('views.user_access_log.configSave') }}
        </a-button>
      </div>
      <div class="mac-access__config-tip">{{ $t('views.user_access_log.sampleRateTip') }}</div>
    </a-card>

    <div class="mac-access__toolbar">
      <div class="mac-flex-wrap">
        <span data-testid="access-log-range">
          <a-range-picker
            v-model:value="range"
            value-format="YYYY-MM-DD"
            :placeholder="[$t('views.user_access_log.from'), $t('views.user_access_log.to')]"
            @change="onRangeChange"
          />
        </span>
        <a-select
          v-model:value="filters.method"
          allow-clear
          :placeholder="$t('views.user_access_log.method')"
          style="width: 120px"
          :options="methodOptions"
          data-testid="access-log-method"
        />
        <a-input
          v-model:value="filters.statusCode"
          allow-clear
          :placeholder="$t('views.user_access_log.statusCode')"
          style="width: 120px"
          data-testid="access-log-status"
          @press-enter="search"
        />
        <a-radio-group v-model:value="filters.isAdmin" button-style="solid" data-testid="access-log-source" @change="search">
          <a-radio-button value="">{{ $t('views.common.all') }}</a-radio-button>
          <a-radio-button :value="1">{{ $t('views.user_access_log.sourceAdmin') }}</a-radio-button>
          <a-radio-button :value="0">{{ $t('views.user_access_log.sourceFront') }}</a-radio-button>
        </a-radio-group>
        <a-button type="primary" data-testid="access-log-search-btn" @click="search">{{ $t('views.common.search') }}</a-button>
        <a-button data-testid="access-log-reset-btn" @click="reset">{{ $t('views.common.reset') }}</a-button>
      </div>
    </div>

    <a-table
      data-testid="access-log-table"
      :columns="columns"
      :data-source="rows"
      :loading="loading"
      :pagination="pagination"
      row-key="id"
      size="small"
      :scroll="{ x: 1000 }"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'created_at'">{{ formatTime(record.created_at) }}</template>
        <template v-else-if="column.key === 'method'">
          <a-tag>{{ record.method }}</a-tag>
        </template>
        <template v-else-if="column.key === 'status_code'">
          <a-tag :color="statusColor(record.status_code)">{{ record.status_code }}</a-tag>
        </template>
        <template v-else-if="column.key === 'ip'">
          <code>{{ record.ip }}</code>
        </template>
        <template v-else-if="column.key === 'is_admin'">
          {{ record.is_admin ? $t('views.user_access_log.sourceAdmin') : $t('views.user_access_log.sourceFront') }}
        </template>
      </template>
    </a-table>
  </div>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import { message } from 'ant-design-vue'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import {
    ACCESS_LOG_MAX_RANGE_DAYS,
    defaultAccessLogRange,
    fetchAccessLogList,
    isAccessLogRangeTooWide,
    type AccessLogItem,
    type AccessLogRange,
  } from '@/api/accessLog'
  import { fetchAdminConfigScope, saveAdminConfigScope, type V11AccessLogConfig } from '@/api/adminScopedConfig'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'UserAccessLogIndexPage' })

  const loading = ref(false)
  const configSaving = ref(false)
  const sampleRate = ref('')
  const sampleRateLoaded = ref('')
  const rows = ref<AccessLogItem[]>([])
  const maxRangeDays = ACCESS_LOG_MAX_RANGE_DAYS
  const initial = defaultAccessLogRange()
  const range = ref<[string, string]>([initial.from, initial.to])
  const filters = reactive({
    method: undefined as string | undefined,
    statusCode: '' as string,
    isAdmin: '' as number | '',
  })
  const pager = reactive({ page: 1, total: 0, limit: 20 })


  const methodOptions = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD'].map((m) => ({ label: m, value: m }))

  const columns = computed(() => [
    { title: t('views.user_access_log.hitTime'), key: 'created_at', width: 170 },
    { title: t('views.user_access_log.method'), key: 'method', width: 100 },
    { title: t('views.user_access_log.path'), dataIndex: 'path', key: 'path', ellipsis: true },
    { title: t('views.user_access_log.statusCode'), key: 'status_code', width: 100 },
    { title: 'IP', key: 'ip', width: 150 },
    { title: t('views.user_access_log.source'), key: 'is_admin', width: 100 },
  ])

  const pagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.limit,
    total: pager.total,
    showSizeChanger: true,
    showTotal: (n) => t('views.user_access_log.totalCount', { n }),
  }))

  function statusColor(code: number) {
    if (code >= 500) return 'red'
    if (code >= 400) return 'orange'
    if (code >= 300) return 'blue'
    return 'green'
  }

  function formatTime(raw: string | null | undefined) {
    return raw ? String(raw).replace('T', ' ').slice(0, 19) : '—'
  }

  function currentRange(): AccessLogRange | undefined {
    if (!range.value?.[0] || !range.value?.[1]) return undefined
    return { from: range.value[0], to: range.value[1] }
  }

  async function loadConfig() {
    const data = await fetchAdminConfigScope<V11AccessLogConfig>('access_log')
    sampleRate.value = String(data.sample_rate)
    sampleRateLoaded.value = sampleRate.value
  }

  async function saveConfig() {
    if (sampleRate.value === sampleRateLoaded.value) {
      message.info(t('views.system.configanalytics.noChange'))
      return
    }
    configSaving.value = true
    try {
      await saveAdminConfigScope('access_log', { sample_rate: Number(sampleRate.value) })
      message.success(t('components.configFields.saveSuccess'))
      await loadConfig()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('components.configFields.saveFailed'))
    } finally {
      configSaving.value = false
    }
  }

  async function loadList() {
    const picked = currentRange()
    // 契约：`from`/`to` 必须成对且 ≤7 天，超了 422 —— 提交前自检夹住
    if (!picked) {
      message.warning(t('views.user_access_log.rangeRequired'))
      return
    }
    if (isAccessLogRangeTooWide(picked)) {
      message.warning(t('views.user_access_log.rangeTooWide', { n: maxRangeDays }))
      return
    }
    loading.value = true
    try {
      const data = await fetchAccessLogList({
        page: pager.page,
        limit: pager.limit,
        method: filters.method,
        statusCode: filters.statusCode,
        isAdmin: filters.isAdmin,
        range: picked,
      })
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

  function search() {
    pager.page = 1
    loadList()
  }

  function onRangeChange() {
    // 区间不合法（空/超上限）时也不留「新区间标签 + 旧数据」
    const picked = currentRange()
    if (!picked || isAccessLogRangeTooWide(picked)) {
      loadList()
      return
    }
    search()
  }

  function reset() {
    const def = defaultAccessLogRange()
    range.value = [def.from, def.to]
    filters.method = undefined
    filters.statusCode = ''
    filters.isAdmin = ''
    search()
  }

  function onTableChange(p: TablePaginationConfig) {
    pager.page = p.current || 1
    pager.limit = p.pageSize || 20
    loadList()
  }

  onMounted(async () => {
    try {
      await loadConfig()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    }
    await loadList()
  })
</script>

<style lang="less" scoped>
  .mac-access__alert {
    margin-bottom: 12px;
  }

  .mac-access__toolbar {
    margin-bottom: 12px;
  }

  .mac-access__config {
    margin-bottom: 12px;
  }

  .mac-access__config-item {
    margin-bottom: 0;
  }

  .mac-access__config-tip {
    margin-top: 8px;
    color: var(--mac-text-muted, #6b7280);
    font-size: 12px;
  }
</style>
