<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <a-alert
      type="warning"
      show-icon
      class="mac-db-sql__tip"
      :message="$t('views.database.sql.k623fc1')"
    />

    <a-form layout="vertical" data-testid="database-sql-form">
      <a-form-item :label="$t('views.database.sql.kbdf402')">
        <a-textarea
          v-model:value="sqlText"
          :rows="16"
          placeholder="SELECT * FROM mac_vod LIMIT 10;"
          data-testid="database-sql-textarea"
        />
      </a-form-item>
      <a-form-item :label="$t('views.database.sql.sqlPassword')">
        <a-input-password
          v-model:value="adminPassword"
          :placeholder="$t('views.database.sql.sqlPasswordTip')"
          data-testid="database-sql-password"
          autocomplete="new-password"
        />
      </a-form-item>
      <a-form-item>
        <a-space>
          <a-button type="primary" data-testid="database-sql-exec-btn" :loading="executing" @click="submit">
            {{ $t('views.database.sql.startExecute') }}
          </a-button>
          <a-button data-testid="database-sql-reset-btn" @click="reset">{{ $t('views.common.reset') }}</a-button>
        </a-space>
      </a-form-item>
    </a-form>

    <a-alert
      v-if="resultMsg"
      :type="resultType"
      show-icon
      :message="resultMsg"
      class="mac-db-sql__result"
    />

    <h3 class="mac-db-sql__log-title">{{ $t('views.database.sql.logTitle') }}</h3>
    <a-table
      data-testid="database-sql-log-table"
      :columns="logColumns"
      :data-source="logs"
      :loading="logsLoading"
      :pagination="logPagination"
      row-key="id"
      size="small"
      :scroll="{ x: 900 }"
      @change="onLogTableChange"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'created_at'">
          {{ formatTime((record as SqlLogRow).created_at) }}
        </template>
        <template v-else-if="column.key === 'statement'">
          <span class="mac-db-sql__stmt">{{ (record as SqlLogRow).statement }}</span>
        </template>
        <template v-else-if="column.key === 'status'">
          <a-tag :color="logStatusColor((record as SqlLogRow).status)">
            {{ logStatusLabel((record as SqlLogRow).status) }}
          </a-tag>
        </template>
        <template v-else-if="column.key === 'affected_rows'">
          {{ (record as SqlLogRow).affected_rows ?? '—' }}
        </template>
        <template v-else-if="column.key === 'error_message'">
          {{ (record as SqlLogRow).error_message || '—' }}
        </template>
      </template>
    </a-table>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import { message } from 'ant-design-vue'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import { ApiError } from '@/adapters/http'
  import { adminDatabaseSql, adminDatabaseSqlLogs } from '@/api/generated/endpoints/admin-database'
  import type { DbSqlLog } from '@/api/generated/models/dbSqlLog'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'DatabaseSqlPage' })

  type SqlLogRow = DbSqlLog

  const pageTitle = computed(() => t('views.database.sql.kcecc98'))
  const loading = ref(false)
  const executing = ref(false)
  const sqlText = ref('')
  const initialSql = ref('')
  const adminPassword = ref('')
  const resultMsg = ref('')
  const resultType = ref<'success' | 'info' | 'error'>('success')

  const logs = ref<SqlLogRow[]>([])
  const logsLoading = ref(false)
  const logPager = reactive({ page: 1, limit: 20, total: 0 })

  const logColumns = computed(() => [
    { title: t('views.database.sql.logTime'), key: 'created_at', width: 160 },
    { title: t('views.database.sql.logAdmin'), dataIndex: 'admin_username', key: 'admin_username', width: 110 },
    { title: t('views.database.sql.logStatement'), key: 'statement', ellipsis: true },
    { title: t('views.database.sql.logStatus'), key: 'status', width: 90 },
    { title: t('views.database.sql.logAffected'), key: 'affected_rows', width: 100 },
    { title: t('views.database.sql.logError'), key: 'error_message', ellipsis: true, width: 200 },
  ])

  const logPagination = computed<TablePaginationConfig>(() => ({
    current: logPager.page,
    pageSize: logPager.limit,
    total: logPager.total,
    showSizeChanger: true,
    showTotal: (n) => t('views.database.sql.totalCount', { n }),
  }))

  function reset() {
    sqlText.value = initialSql.value
    resultMsg.value = ''
  }

  function formatTime(raw: string | null | undefined) {
    return raw ? String(raw).replace('T', ' ').slice(0, 19) : '—'
  }

  function logStatusLabel(value: string) {
    if (value === 'ok') return t('views.database.sql.statusOk')
    if (value === 'failed') return t('views.database.sql.statusFailed')
    if (value === 'rejected') return t('views.database.sql.statusRejected')
    return t('views.database.sql.statusPending')
  }

  function logStatusColor(value: string) {
    if (value === 'ok') return 'green'
    if (value === 'failed') return 'red'
    if (value === 'rejected') return 'orange'
    return 'default'
  }

  async function loadLogs() {
    logsLoading.value = true
    try {
      const data = (await adminDatabaseSqlLogs({ page: logPager.page, per_page: logPager.limit })) as unknown as {
        items?: SqlLogRow[]
        pagination?: { total?: number; page?: number; per_page?: number }
      }
      logs.value = data.items || []
      logPager.total = Number(data.pagination?.total) || 0
    } catch (e) {
      message.error(e instanceof ApiError ? e.message : t('views.common.loadFailed'))
    } finally {
      logsLoading.value = false
    }
  }

  function onLogTableChange(pag: TablePaginationConfig) {
    logPager.page = pag.current || 1
    logPager.limit = pag.pageSize || logPager.limit
    loadLogs()
  }

  /** `POST /admin/database/sql`：{password（当前管理员密码二次确认）, sql}；只读语句 executed=false */
  async function submit() {
    const sql = sqlText.value.trim()
    if (!sql) {
      message.warning(t('views.database.sql.sqlEmpty'))
      return
    }
    if (!adminPassword.value) {
      message.warning(t('views.database.sql.sqlPasswordTip'))
      return
    }
    executing.value = true
    resultMsg.value = ''
    try {
      const data = (await adminDatabaseSql({ password: adminPassword.value, sql })) as unknown as {
        executed?: boolean
        affected_rows?: number | null
      }
      // 以 select 开头的语句后端不执行，只记审计（executed=false），不能用「成功」样式误导
      resultType.value = data.executed === false ? 'info' : 'success'
      resultMsg.value =
        data.executed === false
          ? t('views.database.sql.readonlyNote')
          : `${t('views.database.sql.executeSuccess')} · ${t('views.database.sql.affectedRows', { n: Number(data.affected_rows) || 0 })}`
      adminPassword.value = ''
      await loadLogs()
    } catch (e) {
      resultType.value = 'error'
      resultMsg.value = e instanceof ApiError ? e.message : t('views.database.sql.executeFailed')
    } finally {
      executing.value = false
    }
  }

  onMounted(() => {
    loadLogs()
  })
</script>

<style lang="less" scoped>
  .mac-db-sql__log-title {
    margin: 20px 0 10px;
    font-size: 16px;
    border-left: 3px solid #4f46e5;
    padding-left: 8px;
  }

  .mac-db-sql__stmt {
    word-break: break-all;
    white-space: pre-wrap;
  }

  .mac-db-sql__tip {
    margin-bottom: 16px;
  }

  .mac-db-sql__result {
    margin-top: 16px;
  }
</style>
