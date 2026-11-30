<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false" data-testid="safety-page">
    <a-tabs v-model:activeKey="activeTab" data-testid="safety-tabs" @change="onTabChange">
      <a-tab-pane key="checkup" :tab="$t('views.safety.tabCheckup')" />
      <a-tab-pane key="file" :tab="$t('views.safety.tabFile')" />
      <a-tab-pane key="data" :tab="$t('views.safety.tabData')" />
    </a-tabs>

    <!-- 安全体检 -->
    <template v-if="activeTab === 'checkup'">
      <div class="mac-safety__toolbar">
        <a-button data-testid="safety-checkup-refresh" :loading="checkupLoading" @click="loadCheckup">
          <template #icon><ReloadOutlined /></template>
          {{ $t('views.safety.refresh') }}
        </a-button>
        <a-button data-testid="safety-fix-all-recommended" :loading="fixingAction === 'fix_all_recommended'" @click="confirmBatch('fix_all_recommended')">
          {{ $t('views.safety.fixAllRecommended') }}
        </a-button>
        <a-button data-testid="safety-enable-all-security" :loading="fixingAction === 'enable_all_security'" @click="confirmBatch('enable_all_security')">
          {{ $t('views.safety.enableAllSecurity') }}
        </a-button>
        <span class="mac-safety__summary" data-testid="safety-checkup-summary">
          {{ $t('views.safety.summary', { total: items.length, risk: levelCount('risk'), warn: levelCount('warn'), ok: levelCount('ok') }) }}
        </span>
      </div>

      <a-alert
        v-if="checkupError"
        type="error"
        show-icon
        :message="checkupError"
        class="mac-safety__alert"
        data-testid="safety-checkup-error"
      />

      <a-table
        :columns="columns"
        :data-source="items"
        :loading="checkupLoading"
        :pagination="false"
        :scroll="{ x: 900 }"
        row-key="id"
        size="small"
        data-testid="safety-checkup-table"
      >
        <template #bodyCell="{ column, record }">
          <template v-if="column.key === 'level'">
            <a-tag :color="levelColor(record.level)">{{ levelLabel(record.level) }}</a-tag>
          </template>
          <template v-else-if="column.key === 'suggestion'">
            {{ checkupText(record as SafetyCheckupItem) }}
          </template>
          <template v-else-if="column.key === 'value'">
            <span class="mac-safety__value">{{ valueText(record as SafetyCheckupItem) }}</span>
          </template>
          <template v-else-if="column.key === 'action'">
            <a-button
              v-if="canFix(record as SafetyCheckupItem)"
              size="small"
              type="link"
              :loading="fixingAction === record.fix_action"
              data-testid="safety-fix"
              @click="doFix(record as SafetyCheckupItem)"
            >
              {{ $t('views.safety.fix') }}
            </a-button>
            <span v-else-if="(record as SafetyCheckupItem).fixable" class="mac-safety__muted">
              {{ $t('views.safety.alreadyOn') }}
            </span>
          </template>
        </template>
      </a-table>
    </template>

    <!-- 文件安全检测 -->
    <template v-else-if="activeTab === 'file'">
      <div class="mac-safety__toolbar">
        <a-button
          type="primary"
          data-testid="safety-file-scan"
          :loading="scanLoading"
          :disabled="integrityBusy"
          @click="doScan"
        >
          <template #icon><ScanOutlined /></template>
          {{ integrityBusy ? $t('views.safety.scanning') : $t('views.safety.scan') }}
        </a-button>
        <a-button data-testid="safety-file-refresh" :loading="integrityLoading" @click="loadIntegrity">
          <template #icon><ReloadOutlined /></template>
          {{ $t('views.safety.refresh') }}
        </a-button>
        <span class="mac-safety__summary">{{ integrityStatusLabel }}</span>
      </div>

      <a-alert
        v-if="integrityError"
        type="error"
        show-icon
        :message="integrityError"
        class="mac-safety__alert"
        data-testid="safety-file-error"
      />

      <a-card size="small" class="mac-safety__card" data-testid="safety-file-status">
        <a-descriptions :column="{ xs: 1, sm: 2, lg: 3 }" size="small">
          <a-descriptions-item :label="$t('views.safety.baseline')">
            <span :class="manifestOk ? 'mac-safety__ok' : 'mac-safety__warn'">
              {{ manifestOk ? $t('views.safety.baselineReady') : $t('views.safety.baselineMissing') }}
            </span>
            <span v-if="manifestOk && result.manifest_generated_at" class="mac-safety__muted">
              {{ result.manifest_generated_at }}
            </span>
          </a-descriptions-item>
          <a-descriptions-item :label="$t('views.safety.manifestFiles')">
            {{ dash(result.manifest_file_count) }}
          </a-descriptions-item>
          <a-descriptions-item :label="$t('views.safety.scannedFiles')">
            {{ dash(result.scanned_file_count) }}
          </a-descriptions-item>
          <a-descriptions-item :label="$t('views.safety.modifiedCount')">
            {{ dash(result.modified_count) }}
          </a-descriptions-item>
          <a-descriptions-item :label="$t('views.safety.missingCount')">
            {{ dash(result.missing_count) }}
          </a-descriptions-item>
          <a-descriptions-item :label="$t('views.safety.extraCount')">
            {{ dash(result.extra_count) }}
          </a-descriptions-item>
          <a-descriptions-item v-if="result.manifest_generated_at" :label="$t('views.safety.finishedAt')">
            {{ dash(result.finished_at) }}
          </a-descriptions-item>
        </a-descriptions>
        <p v-if="integrityHint" class="mac-safety__hint">{{ integrityHint }}</p>
      </a-card>

      <a-table
        v-if="diffRows.length"
        :columns="diffColumns"
        :data-source="diffRows"
        :pagination="false"
        :scroll="{ x: 720 }"
        row-key="path"
        size="small"
        data-testid="safety-file-diff"
      >
        <template #bodyCell="{ column, record }">
          <template v-if="column.key === 'kind'">
            <a-tag :color="diffColor(record.kind)">{{ diffLabel(record.kind) }}</a-tag>
          </template>
        </template>
      </a-table>
      <a-empty v-else :description="$t('views.safety.noDiff')" class="mac-safety__empty" />
    </template>

    <!-- 数据挂马检测 -->
    <template v-else>
      <div class="mac-safety__toolbar">
        <a-button
          type="primary"
          data-testid="safety-malware-scan"
          :loading="scanSubmitting"
          :disabled="malwareBusy"
          @click="doMalwareScan"
        >
          <template #icon><ScanOutlined /></template>
          {{ malwareBusy ? $t('views.safety.malware.scanning') : $t('views.safety.malware.scan') }}
        </a-button>
        <a-button data-testid="safety-malware-refresh" :loading="malwareLoading" @click="loadMalware">
          <template #icon><ReloadOutlined /></template>
          {{ $t('views.safety.refresh') }}
        </a-button>
      </div>

      <a-alert
        v-if="malwareError"
        type="error"
        show-icon
        :message="malwareError"
        class="mac-safety__alert"
        data-testid="safety-malware-error"
      />

      <a-card size="small" class="mac-safety__card" data-testid="safety-malware-status">
        <template #title>{{ $t('views.safety.malware.scanResultTitle') }}</template>
        <a-descriptions v-if="scan" :column="{ xs: 1, sm: 2, lg: 3 }" size="small">
          <a-descriptions-item :label="$t('views.safety.malware.historyStatus')">
            <a-tag :color="malwareStatusColor(scan.status)">{{ malwareStatusLabel(scan.status) }}</a-tag>
          </a-descriptions-item>
          <a-descriptions-item :label="$t('views.safety.malware.hitCount')">
            {{ hasHitCount(scan) ? scan.hit_count : $t('views.safety.malware.computing') }}
          </a-descriptions-item>
          <a-descriptions-item :label="$t('views.safety.malware.historyTime')">
            {{ dash(scan.created_at) }}
          </a-descriptions-item>
          <a-descriptions-item :label="$t('views.safety.malware.finishedAt')">
            {{ dash(scan.finished_at) }}
          </a-descriptions-item>
        </a-descriptions>
        <a-empty v-else :description="$t('views.safety.malware.noScan')" class="mac-safety__empty" />

        <p v-if="scan?.truncated" class="mac-safety__hint" data-testid="safety-malware-truncated">
          {{ $t('views.safety.malware.truncated') }}
        </p>
        <p v-if="scan?.status === 'failed' && scan.error_message" class="mac-safety__hint">
          {{ $t('views.safety.malware.errorDetail') }}：{{ scan.error_message }}
        </p>
      </a-card>

      <div class="mac-safety__toolbar">
        <a-button
          danger
          data-testid="safety-malware-clean"
          :loading="cleanSubmitting"
          :disabled="!canClean(scan)"
          @click="doMalwareClean"
        >
          <template #icon><ClearOutlined /></template>
          {{ cleanSubmitting ? $t('views.safety.malware.cleaning') : $t('views.safety.malware.clean') }}
        </a-button>
        <span class="mac-safety__summary">{{ $t('views.safety.malware.hitTable') }}</span>
      </div>

      <a-table
        v-if="scan?.hits?.length"
        :columns="hitColumns"
        :data-source="scan.hits"
        :pagination="false"
        :scroll="{ x: 900 }"
        row-key="id"
        size="small"
        data-testid="safety-malware-hits"
      >
        <template #bodyCell="{ column, record }">
          <template v-if="column.key === 'pattern'">
            <a-tag>{{ malwarePatternLabel(record.pattern) }}</a-tag>
          </template>
          <template v-else-if="column.key === 'preview'">
            <span class="mac-safety__value">{{ record.hit_preview }}</span>
          </template>
          <template v-else-if="column.key === 'row'">
            {{ dash(record.row_id) }}
          </template>
        </template>
      </a-table>
      <a-empty
        v-else
        :description="scan?.status === 'done' ? $t('views.safety.malware.noHit') : $t('views.safety.malware.noScan')"
        class="mac-safety__empty"
        data-testid="safety-malware-hits-empty"
      />

      <a-card v-if="clean" size="small" class="mac-safety__card" data-testid="safety-malware-clean-result">
        <template #title>{{ $t('views.safety.malware.cleanResultTitle') }}</template>
        <a-descriptions :column="{ xs: 1, sm: 2, lg: 3 }" size="small">
          <a-descriptions-item :label="$t('views.safety.malware.historyStatus')">
            <a-tag :color="malwareStatusColor(clean.status)">{{ malwareStatusLabel(clean.status) }}</a-tag>
          </a-descriptions-item>
          <a-descriptions-item :label="$t('views.safety.malware.cleanedCount')">
            {{ dash(clean.cleaned_count) }}
          </a-descriptions-item>
          <a-descriptions-item :label="$t('views.safety.malware.skippedCount')">
            {{ dash(clean.skipped_count) }}
          </a-descriptions-item>
          <a-descriptions-item :label="$t('views.safety.malware.unresolvedCount')">
            <span :class="(clean.unresolved_count ?? 0) > 0 ? 'mac-safety__warn' : ''">
              {{ dash(clean.unresolved_count) }}
            </span>
          </a-descriptions-item>
        </a-descriptions>
        <p v-if="(clean.skipped_count ?? 0) > 0" class="mac-safety__hint">
          {{ $t('views.safety.malware.skippedHint') }}
        </p>
        <p v-if="(clean.unresolved_count ?? 0) > 0" class="mac-safety__hint">
          {{ $t('views.safety.malware.unresolvedHint') }}
        </p>
        <p v-if="clean.status === 'failed' && clean.error_message" class="mac-safety__hint">
          {{ $t('views.safety.malware.errorDetail') }}：{{ clean.error_message }}
        </p>

        <a-table
          v-if="clean.rows?.length"
          :columns="cleanRowColumns"
          :data-source="clean.rows"
          :pagination="false"
          :scroll="{ x: 900 }"
          row-key="id"
          size="small"
          data-testid="safety-malware-clean-rows"
        >
          <template #bodyCell="{ column, record }">
            <template v-if="column.key === 'outcome'">
              <a-tag :color="record.outcome === 'cleaned' ? 'green' : 'red'">
                {{ $t(`views.safety.malware.outcome.${record.outcome}`) }}
              </a-tag>
            </template>
            <template v-else-if="column.key === 'before'">
              <span class="mac-safety__value">{{ record.old_value_preview }}</span>
            </template>
            <template v-else-if="column.key === 'row'">
              {{ dash(record.row_id) }}
            </template>
          </template>
        </a-table>
      </a-card>

      <template v-if="scanList.length">
        <div class="mac-safety__toolbar">
          <span class="mac-safety__summary">{{ $t('views.safety.malware.historyTitle') }}</span>
        </div>
        <a-table
          :columns="historyColumns"
          :data-source="scanList"
          :pagination="false"
          :scroll="{ x: 720 }"
          row-key="id"
          size="small"
          data-testid="safety-malware-history"
        >
          <template #bodyCell="{ column, record }">
            <template v-if="column.key === 'status'">
              <a-tag :color="malwareStatusColor(record.status)">{{ malwareStatusLabel(record.status) }}</a-tag>
            </template>
            <template v-else-if="column.key === 'hits'">
              {{ hasHitCount(record as MalwareScanResult) ? record.hit_count : '—' }}
            </template>
            <template v-else-if="column.key === 'action'">
              <a-button size="small" type="link" data-testid="safety-malware-history-view" @click="viewScan(record as MalwareScanResult)">
                {{ $t('views.common.detail') }}
              </a-button>
            </template>
          </template>
        </a-table>
      </template>
    </template>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
  import { useRoute } from 'vue-router'
  import { Modal, message } from 'ant-design-vue'
  import { ReloadOutlined, ScanOutlined, ClearOutlined } from '@ant-design/icons-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import { useI18n, transformI18n } from '@/hooks/useI18n'
  import { ApiError } from '@/adapters/http'
  import {
    fetchIntegrityResult,
    fetchSafetyCheckup,
    fixSafetyIssue,
    integrityDiffRows,
    isIntegrityBusy,
    isSecretItem,
    startIntegrityScan,
  } from '@/api/safety'
  import type { IntegrityScanResult, SafetyCheckupItem } from '@/api/safety'
  import {
    canClean,
    fetchMalwareClean,
    fetchMalwareScan,
    fetchMalwareScans,
    hasHitCount,
    isMalwareBusy,
    startMalwareClean,
    startMalwareScan,
  } from '@/api/malware'
  import type { MalwareCleanResult, MalwareScanResult } from '@/api/malware'
  import { formatCheckupSuggestion } from './checkupI18n'
  import { i18n } from '@/locales'

  const { t } = useI18n()

  defineOptions({ name: 'SafetyPage' })

  const route = useRoute()
  const pageTitle = computed(() => transformI18n(route.meta?.title as string) || t('views.safety.title'))

  /** 老路径（safety/file、safety/data）直接落到对应 tab，深链不失效 */
  function tabFromPath(path: string): 'checkup' | 'file' | 'data' {
    if (path.includes('safety/file')) return 'file'
    if (path.includes('safety/data')) return 'data'
    return 'checkup'
  }

  const activeTab = ref<'checkup' | 'file' | 'data'>(tabFromPath(route.path))

  const loading = ref(false)
  const items = ref<SafetyCheckupItem[]>([])
  const checkupLoading = ref(false)
  const checkupError = ref('')
  const fixingAction = ref('')

  const result = ref<IntegrityScanResult>({} as IntegrityScanResult)
  const integrityLoading = ref(false)
  const integrityError = ref('')
  const scanLoading = ref(false)
  let pollTimer: ReturnType<typeof setInterval> | null = null

  // 数据挂马检测：一次「最近扫描 + 命中表」，加一张历史扫描记录表
  const scan = ref<MalwareScanResult | null>(null)
  const scanList = ref<MalwareScanResult[]>([])
  const clean = ref<MalwareCleanResult | null>(null)
  const malwareLoading = ref(false)
  const malwareError = ref('')
  const scanSubmitting = ref(false)
  const cleanSubmitting = ref(false)
  let malwareTimer: ReturnType<typeof setInterval> | null = null

  const columns = computed(() => [
    { title: t('views.safety.columnLevel'), key: 'level', width: 90 },
    { title: t('views.safety.columnItem'), dataIndex: 'suggestion', key: 'suggestion' },
    { title: t('views.safety.columnValue'), key: 'value', width: 220 },
    { title: t('views.safety.columnAction'), key: 'action', width: 120 },
  ])

  const diffColumns = computed(() => [
    { title: t('views.safety.diffKind'), key: 'kind', width: 110 },
    { title: t('views.safety.diffPath'), dataIndex: 'path', key: 'path' },
  ])

  const manifestOk = computed(() => result.value?.manifest_available === true)
  const integrityBusy = computed(() => isIntegrityBusy(result.value?.status))
  const diffRows = computed(() => integrityDiffRows(result.value || null))

  const hitColumns = computed(() => [
    { title: t('views.safety.malware.hitTableName'), dataIndex: 'table', key: 'table', width: 140 },
    { title: t('views.safety.malware.hitColumn'), dataIndex: 'column', key: 'column', width: 140 },
    { title: t('views.safety.malware.hitRow'), key: 'row', width: 160 },
    { title: t('views.safety.malware.hitPattern'), key: 'pattern', width: 130 },
    { title: t('views.safety.malware.hitPreview'), key: 'preview' },
  ])

  const cleanRowColumns = computed(() => [
    { title: t('views.safety.malware.hitTableName'), dataIndex: 'table', key: 'table', width: 140 },
    { title: t('views.safety.malware.hitColumn'), dataIndex: 'column', key: 'column', width: 140 },
    { title: t('views.safety.malware.hitRow'), key: 'row', width: 160 },
    { title: t('views.safety.malware.cleanRowOutcome'), key: 'outcome', width: 130 },
    { title: t('views.safety.malware.cleanRowBefore'), key: 'before' },
  ])

  const historyColumns = computed(() => [
    { title: 'ID', dataIndex: 'id', key: 'id', width: 80 },
    { title: t('views.safety.malware.historyTime'), dataIndex: 'created_at', key: 'created_at', width: 180 },
    { title: t('views.safety.malware.historyStatus'), key: 'status', width: 120 },
    { title: t('views.safety.malware.historyHits'), key: 'hits', width: 120 },
    { title: t('views.safety.malware.finishedAt'), dataIndex: 'finished_at', key: 'finished_at' },
    { title: t('views.safety.columnAction'), key: 'action', width: 90 },
  ])

  const malwareBusy = computed(() => isMalwareBusy(scan.value?.status))

  function malwareStatusLabel(status: string | undefined) {
    return t(`views.safety.status.${status || 'never_scanned'}`)
  }

  function malwareStatusColor(status: string | undefined) {
    if (status === 'done') return 'green'
    if (status === 'failed') return 'red'
    return 'blue'
  }

  function malwarePatternLabel(pattern: string) {
    return t(`views.safety.malware.pattern.${pattern}`)
  }

  /** 「查看」把某一次历史扫描的命中结果载入上方卡片与命中表 */
  function viewScan(record: MalwareScanResult) {
    scan.value = record
  }

  const integrityStatusLabel = computed(() => t(`views.safety.status.${result.value?.status || 'never_scanned'}`))

  const integrityHint = computed(() => {
    const status = result.value?.status
    if (!manifestOk.value) return t('views.safety.baselineMissingHint')
    if (status === 'never_scanned') return t('views.safety.neverScannedHint')
    if (status === 'failed') return t('views.safety.failedHint')
    return ''
  })

  /**
   * 是否真的还有可修的东西：可修复项的修复动作都是「把开关置 true」，
   * 值已经是 true 时再点等于空操作——那种情况下不给按钮（避免"点了没反应"）。
   */
  /**
   * 是否还有可修的东西：不看 `value` 的类型（布尔项的"已修好"是 `true`，但枚举项
   * 如 `security_csp_mode` 是 `off`/`enforce`/`report_only`），统一用检查项自己的
   * `level` 判断——`level=ok` 表示已在目标态，再点就是空操作，不给按钮
   * （阶段 19A 把 CSP 开关从布尔换成三态枚举后就踩过这个口径）。
   */
  function canFix(row: SafetyCheckupItem): boolean {
    return !!row.fixable && !!row.fix_action && row.level !== 'ok'
  }

  function levelCount(level: string) {
    return items.value.filter((i) => i.level === level).length
  }

  function levelLabel(level: string) {
    return t(`views.safety.level.${level}`)
  }

  function levelColor(level: string) {
    return level === 'risk' ? 'red' : level === 'warn' ? 'orange' : 'green'
  }

  /** ：检查项文案按 id 走 i18n，缺键回退接口 suggestion */
  function checkupText(row: SafetyCheckupItem): string {
    // useI18n() 的返回类型只声明了 t；判键是否存在直接用全局实例的 te（同 hooks/useI18n.ts 的 translateI18nKey）
    const te = (key: string): boolean => !!i18n?.global.te(key)
    return formatCheckupSuggestion(row, t as (k: string, p?: Record<string, unknown>) => string, te)
  }

  /** 值的安全渲染：secret 只出三态；布尔转「是/否」；空数组/空串出「未配置」 */
  function valueText(row: SafetyCheckupItem): string {
    const v = row.value
    if (isSecretItem(row.id) && typeof v === 'string') {
      return t(`views.safety.secret.${v}`)
    }
    if (typeof v === 'boolean') return v ? t('views.safety.yes') : t('views.safety.no')
    if (v === null || v === undefined || v === '') return t('views.safety.unset')
    if (Array.isArray(v)) return v.length ? v.join('、') : t('views.safety.unset')
    return String(v)
  }

  function dash(v: unknown) {
    return v === null || v === undefined ? '—' : String(v)
  }

  function diffLabel(kind: string) {
    return t(`views.safety.diff.${kind}`)
  }

  function diffColor(kind: string) {
    return kind === 'modified' ? 'orange' : kind === 'missing' ? 'red' : 'blue'
  }

  async function loadCheckup() {
    checkupLoading.value = true
    checkupError.value = ''
    try {
      items.value = await fetchSafetyCheckup()
    } catch (e) {
      checkupError.value = e instanceof ApiError ? e.message : t('views.common.loadFailed')
    } finally {
      checkupLoading.value = false
    }
  }

  async function doFix(row: SafetyCheckupItem) {
    if (!row.fix_action) return
    fixingAction.value = row.fix_action
    try {
      await fixSafetyIssue(row.fix_action)
      message.success(t('views.safety.fixed'))
      await loadCheckup()
    } catch (e) {
      message.error(e instanceof ApiError ? e.message : t('views.safety.fixFailed'))
    } finally {
      fixingAction.value = ''
    }
  }

  // ：v10 的两个批量修复（全部推荐项 / 一键开启全部安全项），二次确认后执行。
  function confirmBatch(action: 'fix_all_recommended' | 'enable_all_security') {
    Modal.confirm({
      title: t(action === 'fix_all_recommended' ? 'views.safety.fixAllRecommended' : 'views.safety.enableAllSecurity'),
      content: t(action === 'fix_all_recommended' ? 'views.safety.fixAllRecommendedConfirm' : 'views.safety.enableAllSecurityConfirm'),
      onOk: async () => {
        fixingAction.value = action
        try {
          const result = await fixSafetyIssue(action)
          message.success(result.changed?.length ? t('views.safety.batchFixed', { n: result.changed.length }) : t('views.safety.batchNothing'))
          await loadCheckup()
        } catch (e) {
          message.error(e instanceof ApiError ? e.message : t('views.safety.fixFailed'))
        } finally {
          fixingAction.value = ''
        }
      },
    })
  }

  async function loadIntegrity() {
    integrityLoading.value = true
    integrityError.value = ''
    try {
      result.value = await fetchIntegrityResult()
      syncPolling()
    } catch (e) {
      integrityError.value = e instanceof ApiError ? e.message : t('views.common.loadFailed')
    } finally {
      integrityLoading.value = false
    }
  }

  async function doScan() {
    scanLoading.value = true
    integrityError.value = ''
    try {
      result.value = await startIntegrityScan()
      message.success(t('views.safety.scanStarted'))
      await loadIntegrity()
    } catch (e) {
      // 清单未生成 / 已有任务在跑都是 422，按可读文案提示
      integrityError.value = e instanceof ApiError ? e.message : t('views.safety.scanFailed')
      message.error(integrityError.value)
    } finally {
      scanLoading.value = false
    }
  }

  /** 扫描是异步的：只在 queued/running 时轮询，切走或卸载即停 */
  function syncPolling() {
    const busy = isIntegrityBusy(result.value?.status)
    if (busy && !pollTimer) {
      pollTimer = setInterval(async () => {
        try {
          result.value = await fetchIntegrityResult()
        } catch {
          /* 轮询失败不打扰页面，等下一次或手动刷新 */
        }
        if (!isIntegrityBusy(result.value?.status)) stopPolling()
      }, 3000)
    } else if (!busy) {
      stopPolling()
    }
  }

  function stopPolling() {
    if (pollTimer) {
      clearInterval(pollTimer)
      pollTimer = null
    }
  }

  /**
   * 拉扫描记录并载入最近一次。历史表只是「换看哪一次」的入口，
   * 最近一次（列表第一行）始终同步给上方卡片。
   */
  async function loadMalware() {
    malwareLoading.value = true
    malwareError.value = ''
    try {
      const { items } = await fetchMalwareScans({ page: 1, per_page: 20 })
      scanList.value = items
      scan.value = items[0] ?? null
      syncMalwarePolling()
    } catch (e) {
      malwareError.value = e instanceof ApiError ? e.message : t('views.common.loadFailed')
    } finally {
      malwareLoading.value = false
    }
  }

  async function doMalwareScan() {
    scanSubmitting.value = true
    malwareError.value = ''
    try {
      const started = await startMalwareScan()
      scan.value = started
      message.success(t('views.safety.malware.scanStarted'))
      await loadMalware()
    } catch (e) {
      // 「已有扫描在跑」也是 422：不当失败弹错，按可读文案提示再刷新
      const text = e instanceof ApiError ? e.message : t('views.safety.malware.scanFailed')
      malwareError.value = text
      message.warning(text)
      await loadMalware()
    } finally {
      scanSubmitting.value = false
    }
  }

  /**
   * 清洗：必须带**本次扫描的确认指纹**。指纹过期（其它扫描跑过、结果集变了）
   * 时服务端判 422，此时按提示重新拉一次扫描详情再让站长重试。
   */
  function doMalwareClean() {
    const current = scan.value
    const scanId = current?.id
    const fingerprint = current?.confirm_fingerprint
    if (!canClean(current) || scanId === undefined || typeof fingerprint !== 'string') return

    Modal.confirm({
      title: t('views.safety.malware.clean'),
      content: t('views.safety.malware.cleanConfirm'),
      okType: 'danger',
      onOk: async () => {
        cleanSubmitting.value = true
        try {
          const task = await startMalwareClean(scanId, fingerprint)
          clean.value = task
          message.success(t('views.safety.malware.cleanStarted'))
          syncMalwarePolling()
        } catch (e) {
          const stale = e instanceof ApiError && e.error === 'malware_clean_fingerprint_stale'
          const text = e instanceof ApiError ? e.message : t('views.safety.malware.cleanFailed')
          message.error(stale ? t('views.safety.malware.cleanStale') : text)
          if (stale) {
            try {
              scan.value = await fetchMalwareScan(scanId)
            } catch {
              /* 拉不到就保持原样，站长可手动刷新 */
            }
          }
        } finally {
          cleanSubmitting.value = false
        }
      },
    })
  }

  /** 扫描/清洗都在跑时才轮询：扫描轮详情，清洗轮清洗任务 */
  function syncMalwarePolling() {
    const busy = isMalwareBusy(scan.value?.status) || isMalwareBusy(clean.value?.status)
    if (busy && !malwareTimer) {
      malwareTimer = setInterval(async () => {
        try {
          const scanId = scan.value?.id
          if (isMalwareBusy(scan.value?.status) && scanId !== undefined) {
            scan.value = await fetchMalwareScan(scanId)
          }
          const cleanId = clean.value?.id
          if (isMalwareBusy(clean.value?.status) && cleanId !== undefined) {
            clean.value = await fetchMalwareClean(cleanId)
          }
        } catch {
          /* 轮询失败不打扰页面 */
        }
        if (!isMalwareBusy(scan.value?.status) && !isMalwareBusy(clean.value?.status)) {
          stopMalwarePolling()
          // 扫描刚出结果：刷新列表，让历史表里那一行的状态/命中数跟上
          loadMalware().catch(() => undefined)
        }
      }, 3000)
    } else if (!busy) {
      stopMalwarePolling()
    }
  }

  function stopMalwarePolling() {
    if (malwareTimer) {
      clearInterval(malwareTimer)
      malwareTimer = null
    }
  }

  function onTabChange(key: string) {
    if (key === 'checkup' && !items.value.length) loadCheckup()
    if (key === 'file') loadIntegrity()
    if (key !== 'file') stopPolling()
    if (key === 'data') loadMalware()
    if (key !== 'data') stopMalwarePolling()
  }

  watch(() => route.path, (p) => {
    activeTab.value = tabFromPath(p)
  })

  onMounted(() => {
    if (activeTab.value === 'checkup') loadCheckup()
    if (activeTab.value === 'file') loadIntegrity()
    if (activeTab.value === 'data') loadMalware()
  })

  onBeforeUnmount(() => {
    stopPolling()
    stopMalwarePolling()
  })
</script>

<style lang="less" scoped>
  .mac-safety__toolbar {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 12px;
    margin: 4px 0 16px;
  }

  .mac-safety__summary,
  .mac-safety__muted {
    color: rgba(0, 0, 0, 0.45);
    font-size: 12px;
  }

  .mac-safety__alert {
    margin-bottom: 12px;
  }

  .mac-safety__card {
    margin-bottom: 16px;
  }

  .mac-safety__ok {
    color: #389e0d;
  }

  .mac-safety__warn {
    color: #d4380d;
  }

  .mac-safety__value {
    word-break: break-all;
  }

  .mac-safety__hint {
    margin: 8px 0 0;
    color: rgba(0, 0, 0, 0.45);
    font-size: 12px;
  }

  .mac-safety__empty {
    margin-top: 8px;
  }
</style>
