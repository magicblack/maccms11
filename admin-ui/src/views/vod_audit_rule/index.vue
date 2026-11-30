<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <div class="mac-vod-audit-rule__toolbar">
      <div class="mac-flex-wrap mac-vod-audit-rule__filters">
        <a-select
          v-model:value="filters.type"
          allow-clear
          :placeholder="$t('views.vod_audit_rule.k365825')"
          style="width: 140px"
          :options="ruleTypeOptions"
          data-testid="vod-audit-rule-filter-type"
        />
        <a-select
          v-model:value="filters.status"
          allow-clear
          :placeholder="$t('views.common.status')"
          style="width: 120px"
          :options="ruleStatusOptions"
          data-testid="vod-audit-rule-filter-status"
        />
        <a-input
          v-model:value="filters.wd"
          allow-clear
          :placeholder="$t('views.vod_audit_rule.kb4b74d')"
          style="width: 220px"
          data-testid="vod-audit-rule-search-input"
          @press-enter="search"
        />
        <a-button type="primary" data-testid="vod-audit-rule-search-btn" @click="search">{{ $t('views.common.search') }}</a-button>
      </div>

      <div class="mac-flex-wrap mac-vod-audit-rule__actions">
        <a-button type="primary" data-testid="vod-audit-rule-add-btn" @click="openCreate">
          <template #icon><PlusOutlined /></template>
          {{ $t('views.common.add') }}
        </a-button>
        <a-button data-testid="vod-audit-rule-hits-btn" @click="openHitList">
          {{ $t('views.vod_audit_rule.hitListEntry') }}
        </a-button>
        <a-button
          danger
          data-testid="vod-audit-rule-batch-del-btn"
          :disabled="!selectedKeys.length"
          @click="batchRemove"
        >
          {{ $t('views.vod_audit_rule.deleteCheck') }}
        </a-button>
      </div>
    </div>

    <a-table
      data-testid="vod-audit-rule-table"
      :columns="columns"
      :data-source="rows"
      :pagination="pagination"
      :row-selection="rowSelection"
      row-key="rule_id"
      size="small"
      :scroll="{ x: 960 }"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'rule_name'">
          <div>{{ record.rule_name }}</div>
          <div v-if="record.rule_remark" class="mac-vod-audit-rule__remark">{{ record.rule_remark }}</div>
          <div v-if="record.rule_type === 'title_keyword' && record.rule_pattern" class="mac-vod-audit-rule__pattern">
            {{ record.rule_pattern }}
          </div>
        </template>
        <template v-else-if="column.key === 'rule_type'">
          {{ ruleTypeLabel(record.rule_type) }}
        </template>
        <template v-else-if="column.key === 'rule_action'">
          {{ ruleActionLabel(record.rule_action) }}
        </template>
        <template v-else-if="column.key === 'rule_status'">
          <a-switch
            :checked="Number(record.rule_status) === 1"
            :checked-children="$t('views.vod_audit_rule.switchOn')"
            :un-checked-children="$t('views.vod_audit_rule.switchOff')"
            @change="(checked: boolean) => toggleStatus((record as VodAuditRuleRow), checked)"
          />
        </template>
        <template v-else-if="column.key === 'rule_time'">
          {{ formatTime(record.rule_time) }}
        </template>
        <template v-else-if="column.key === 'action'">
          <a data-testid="vod-audit-rule-hit-link" class="mac-vod-audit-rule__link" @click="openRuleHits(record as VodAuditRuleRow)">
            {{ $t('views.vod_audit_rule.hitsEntry') }}
          </a>
          <a @click="openEdit((record as VodAuditRuleRow))">{{ $t('views.common.edit') }}</a>
        </template>
      </template>
    </a-table>

    <a-drawer
      v-model:open="drawerOpen"
      :title="editModel.rule_id ? $t('views.vod_audit_rule.editRule') : $t('views.vod_audit_rule.addRule')"
      width="560"
      destroy-on-close
      @close="resetDrawer"
    >
      <a-form layout="vertical" :model="editModel" data-testid="vod-audit-rule-edit-form">
        <a-form-item :label="$t('views.vod_audit_rule.k870802')" required>
          <a-input v-model:value="editModel.rule_name" data-testid="vod-audit-rule-name" />
        </a-form-item>
        <a-form-item :label="$t('views.vod_audit_rule.k365825')">
          <div data-testid="vod-audit-rule-type" :data-option-labels="ruleTypeOptions.map((o) => o.label).join('|')">
            <a-select v-model:value="editModel.rule_type" :options="ruleTypeOptions" style="width: 100%" />
          </div>
        </a-form-item>
        <a-form-item v-if="editModel.rule_type === 'title_keyword'" :label="$t('views.vod_audit_rule.k6e805d')">
          <a-textarea
            v-model:value="editModel.rule_pattern"
            :rows="3"
            :placeholder="$t('views.vod_audit_rule.k2bedf2')"
            data-testid="vod-audit-rule-pattern"
          />
        </a-form-item>
        <a-form-item :label="$t('views.vod_audit_rule.kd1d904')">
          <div data-testid="vod-audit-rule-action" :data-option-labels="ruleActionOptions.map((o) => o.label).join('|')">
            <a-select v-model:value="editModel.rule_action" :options="ruleActionOptions" style="width: 100%" />
          </div>
        </a-form-item>
        <a-form-item :label="$t('views.common.remark')">
          <a-input v-model:value="editModel.rule_remark" data-testid="vod-audit-rule-remark" />
        </a-form-item>
        <a-row :gutter="16">
          <a-col :span="12">
            <a-form-item :label="$t('views.common.sort')">
              <a-input-number
                v-model:value="editModel.rule_sort"
                :min="0"
                style="width: 100%"
                data-testid="vod-audit-rule-sort"
              />
            </a-form-item>
          </a-col>
          <a-col :span="12">
            <a-form-item :label="$t('views.common.status')">
              <div data-testid="vod-audit-rule-status" :data-option-labels="statusSelectOptions.map((o) => o.label).join('|')">
                <a-select
                  v-model:value="editModel.rule_status"
                  :options="statusSelectOptions"
                  style="width: 100%"
                />
              </div>
            </a-form-item>
          </a-col>
        </a-row>
      </a-form>
      <template #footer>
        <a-space>
          <a-button @click="drawerOpen = false">{{ $t('views.common.cancel') }}</a-button>
          <a-button type="primary" data-testid="vod-audit-rule-save-btn" :loading="saving" @click="submitDrawer">
            {{ $t('views.common.save') }}
          </a-button>
        </a-space>
      </template>
    </a-drawer>

    <!-- 单规则命中：累计次数 + 最近样本（17F，只读；计数走异步缓冲，可能略有延迟） -->
    <a-drawer v-model:open="ruleHitsOpen" :title="$t('views.vod_audit_rule.hitsTitle')" width="640" destroy-on-close>
      <a-spin :spinning="ruleHitsLoading">
        <a-alert class="mac-vod-audit-rule__hint" type="info" show-icon :message="$t('views.vod_audit_rule.hitsAsyncTip')" />
        <div class="mac-vod-audit-rule__hits-count" data-testid="vod-audit-rule-hits-count">
          {{ $t('views.vod_audit_rule.hitsCount', { n: ruleHits.hits }) }}
        </div>
        <a-table
          data-testid="vod-audit-rule-hits-table"
          :columns="hitColumns"
          :data-source="ruleHits.samples"
          row-key="id"
          size="small"
          :pagination="false"
        >
          <template #bodyCell="{ column, record }">
            <template v-if="column.key === 'action'">{{ ruleActionLabel(record.action) }}</template>
            <template v-else-if="column.key === 'created_at'">{{ formatDateTime(record.created_at) }}</template>
          </template>
          <template #emptyText>{{ $t('views.vod_audit_rule.hitsEmpty') }}</template>
        </a-table>
      </a-spin>
    </a-drawer>

    <!-- 跨规则命中记录（只读分页） -->
    <a-drawer v-model:open="hitListOpen" :title="$t('views.vod_audit_rule.hitListEntry')" width="720" destroy-on-close>
      <a-table
        data-testid="vod-audit-rule-hit-list"
        :columns="hitListColumns"
        :data-source="hitList"
        :pagination="hitListPagination"
        row-key="id"
        size="small"
        @change="onHitListChange"
      >
        <template #bodyCell="{ column, record }">
          <template v-if="column.key === 'rule_name'">{{ record.rule_name || `#${record.rule_id}` }}</template>
          <template v-else-if="column.key === 'action'">{{ ruleActionLabel(record.action) }}</template>
          <template v-else-if="column.key === 'created_at'">{{ formatDateTime(record.created_at) }}</template>
        </template>
        <template #emptyText>{{ $t('views.vod_audit_rule.hitsEmpty') }}</template>
      </a-table>
    </a-drawer>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import { Modal, message } from 'ant-design-vue'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import { PlusOutlined } from '@ant-design/icons-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import {
    RULE_ACTION_OPTIONS,
    RULE_STATUS_OPTIONS,
    RULE_TYPE_OPTIONS,
    deleteVodAuditRules,
    fetchVodAuditRuleInfo,
    fetchVodAuditRuleList,
    patchVodAuditRuleStatus,
    saveVodAuditRule,
    type VodAuditRuleRow,
  } from '@/api/vodAuditRule'
  import {
    fetchAuditHitList,
    fetchVodAuditRuleHits,
    type VodAuditRuleHit,
  } from '@/api/auditHit'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  const RULE_TYPE_LABEL_KEYS: Record<string, string> = {
    title_keyword: 'views.vod_audit_rule.typeTitleKeyword',
    pic_empty: 'views.vod_audit_rule.typePicEmpty',
    pic_invalid: 'views.vod_audit_rule.typePicInvalid',
  }
  const RULE_ACTION_LABEL_KEYS: Record<string, string> = {
    '0': 'views.vod_audit_rule.actionToReview',
    '1': 'views.vod_audit_rule.actionAutoPass',
    '2': 'views.vod_audit_rule.actionAutoReject',
  }
  const ruleTypeLabel = (v: string) => (RULE_TYPE_LABEL_KEYS[v] ? t(RULE_TYPE_LABEL_KEYS[v]) : v)
  const ruleActionLabel = (v: number) => (RULE_ACTION_LABEL_KEYS[String(v)] ? t(RULE_ACTION_LABEL_KEYS[String(v)]) : String(v))

  defineOptions({ name: 'VodAuditRuleIndexPage' })

  const pageTitle = computed(() => t('views.vod_audit_rule.k34dfec'))
  const loading = ref(false)
  const saving = ref(false)
  const rows = ref<VodAuditRuleRow[]>([])
  const selectedKeys = ref<number[]>([])
  const drawerOpen = ref(false)

  const editModel = reactive({
    rule_id: 0,
    rule_name: '',
    rule_type: 'title_keyword',
    rule_pattern: '',
    rule_action: 2,
    rule_remark: '',
    rule_status: 1,
    rule_sort: 0,
  })

  const statusSelectOptions = computed(() => [
    { label: t('views.vod_audit_rule.open'), value: 1 },
    { label: t('views.common.close'), value: 0 },
  ])

  const ruleTypeOptions = computed(() =>
    RULE_TYPE_OPTIONS.map((o) => ({ ...o, label: t(RULE_TYPE_LABEL_KEYS[String(o.value)] ?? '') || o.label })),
  )
  const ruleActionOptions = computed(() =>
    RULE_ACTION_OPTIONS.map((o) => ({ ...o, label: t(RULE_ACTION_LABEL_KEYS[String(o.value)] ?? '') || o.label })),
  )
  const ruleStatusOptions = computed(() =>
    RULE_STATUS_OPTIONS.map((o) => ({
      ...o,
      label: String(o.value) === '1' ? t('views.vod_audit_rule.open') : t('views.common.close'),
    })),
  )

  const filters = reactive({
    type: undefined as string | undefined,
    status: undefined as string | undefined,
    wd: '',
  })

  const pager = reactive({ page: 1, limit: 20, total: 0 })

  const columns = computed(() => [
    { title: 'ID', dataIndex: 'rule_id', key: 'rule_id', width: 72 },
    { title: t('views.vod_audit_rule.k870802'), key: 'rule_name', width: 240 },
    { title: t('views.vod_audit_rule.type'), key: 'rule_type', width: 120 },
    { title: t('views.vod_audit_rule.kc500cf'), key: 'rule_action', width: 100 },
    { title: t('views.common.sort'), dataIndex: 'rule_sort', key: 'rule_sort', width: 72 },
    { title: t('views.common.status'), key: 'rule_status', width: 88 },
    { title: t('views.vod_audit_rule.time'), key: 'rule_time', width: 160 },
    { title: t('views.common.action'), key: 'action', width: 80, fixed: 'right' as const },
  ])

  const pagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.limit,
    total: pager.total,
    showSizeChanger: true,
    showTotal: (n) => t('views.vod_audit_rule.totalCount', { n }),
  }))

  const rowSelection = computed(() => ({
    selectedRowKeys: selectedKeys.value,
    onChange: (keys: (string | number)[]) => {
      selectedKeys.value = keys.map((k) => Number(k))
    },
  }))

  /** 规则的 `rule_time` 是 unix 秒 */
  function formatTime(ts?: number) {
    if (!ts) return '-'
    const d = new Date(ts * 1000)
    const pad = (n: number) => String(n).padStart(2, '0')
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}`
  }

  /** 命中记录的 `created_at` 是日期字符串（v11），不能走上面的 unix 分支 */
  function formatDateTime(raw?: string | null) {
    return raw ? String(raw).replace('T', ' ').slice(0, 19) : '—'
  }

  async function load() {
    loading.value = true
    try {
      const data = await fetchVodAuditRuleList({
        page: pager.page,
        limit: pager.limit,
        wd: filters.wd.trim(),
        type: filters.type,
        status: filters.status,
      })
      rows.value = data.list || []
      pager.total = data.total || 0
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
    pager.limit = pag.pageSize || 20
    load()
  }

  function resetDrawer() {
    Object.assign(editModel, {
      rule_id: 0,
      rule_name: '',
      rule_type: 'title_keyword',
      rule_pattern: '',
      rule_action: 2,
      rule_remark: '',
      rule_status: 1,
      rule_sort: 0,
    })
  }

  function openCreate() {
    resetDrawer()
    drawerOpen.value = true
  }

  async function openEdit(record: VodAuditRuleRow) {
    resetDrawer()
    try {
      const data = await fetchVodAuditRuleInfo(record.rule_id, record)
      Object.assign(editModel, data.info || record)
    } catch {
      Object.assign(editModel, record)
    }
    drawerOpen.value = true
  }

  async function submitDrawer() {
    if (!String(editModel.rule_name || '').trim()) {
      message.warning(t('views.vod_audit_rule.k411cac'))
      return
    }
    saving.value = true
    try {
      await saveVodAuditRule({ ...editModel })
      message.success(t('views.common.saveSuccess'))
      drawerOpen.value = false
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
    } finally {
      saving.value = false
    }
  }

  async function toggleStatus(record: VodAuditRuleRow, checked: boolean) {
    try {
      await patchVodAuditRuleStatus([record.rule_id], checked ? 1 : 0)
      record.rule_status = checked ? 1 : 0
      message.success(t('views.vod_audit_rule.statusAlreadyUpdate'))
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
    }
  }

  function batchRemove() {
    const ids = [...selectedKeys.value]
    if (!ids.length) return
    Modal.confirm({
      title: t('views.vod_audit_rule.k783ba6'),
      okType: 'danger',
      onOk: async () => {
        await deleteVodAuditRules(ids)
        message.success(t('views.common.deleteSuccess'))
        await load()
      },
    })
  }

  /* 命中记录（17F，只读） */
  const hitColumns = computed(() => [
    { title: t('views.vod_audit_rule.hitTime'), key: 'created_at', width: 160 },
    { title: t('views.vod_audit_rule.hitVideo'), dataIndex: 'vod_name', key: 'vod_name', ellipsis: true },
    { title: t('views.vod_audit_rule.hitAction'), key: 'action', width: 110 },
    { title: t('views.common.remark'), dataIndex: 'remark', key: 'remark', ellipsis: true },
  ])

  const hitListColumns = computed(() => [
    { title: t('views.vod_audit_rule.hitTime'), key: 'created_at', width: 160 },
    { title: t('views.vod_audit_rule.hitRule'), key: 'rule_name', width: 160, ellipsis: true },
    { title: t('views.vod_audit_rule.hitVideo'), dataIndex: 'vod_name', key: 'vod_name', ellipsis: true },
    { title: t('views.vod_audit_rule.hitAction'), key: 'action', width: 110 },
  ])

  const ruleHitsOpen = ref(false)
  const ruleHitsLoading = ref(false)
  const ruleHits = ref<{ ruleId: number; hits: number; samples: VodAuditRuleHit[] }>({ ruleId: 0, hits: 0, samples: [] })

  const hitListOpen = ref(false)
  const hitListLoading = ref(false)
  const hitList = ref<VodAuditRuleHit[]>([])
  const hitPager = reactive({ page: 1, limit: 20, total: 0 })

  const hitListPagination = computed<TablePaginationConfig>(() => ({
    current: hitPager.page,
    pageSize: hitPager.limit,
    total: hitPager.total,
    showSizeChanger: true,
    showTotal: (n: number) => t('views.vod_audit_rule.hitTotal', { n }),
  }))

  async function openRuleHits(record: VodAuditRuleRow) {
    ruleHitsOpen.value = true
    ruleHitsLoading.value = true
    ruleHits.value = { ruleId: record.rule_id, hits: 0, samples: [] }
    try {
      ruleHits.value = await fetchVodAuditRuleHits(record.rule_id)
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
      ruleHitsOpen.value = false
    } finally {
      ruleHitsLoading.value = false
    }
  }

  async function loadHitList() {
    hitListLoading.value = true
    try {
      const data = await fetchAuditHitList({ page: hitPager.page, limit: hitPager.limit })
      hitList.value = data.list
      hitPager.total = data.total
      hitPager.page = data.page
      hitPager.limit = data.limit
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      hitListLoading.value = false
    }
  }

  function openHitList() {
    hitListOpen.value = true
    hitPager.page = 1
    loadHitList()
  }

  function onHitListChange(p: TablePaginationConfig) {
    hitPager.page = p.current || 1
    hitPager.limit = p.pageSize || 20
    loadHitList()
  }

  onMounted(() => load())
</script>

<style lang="less" scoped>
  .mac-vod-audit-rule__toolbar {
    display: flex;
    flex-direction: column;
    gap: 12px;
    margin-bottom: 12px;
  }

  .mac-vod-audit-rule__link {
    margin-right: 12px;
  }

  .mac-vod-audit-rule__hint {
    margin-bottom: 12px;
  }

  .mac-vod-audit-rule__hits-count {
    margin-bottom: 12px;
    font-size: 15px;
    font-weight: 600;
  }

  .mac-vod-audit-rule__remark,
  .mac-vod-audit-rule__pattern {
    color: #999;
    font-size: 12px;
    margin-top: 4px;
  }
</style>
