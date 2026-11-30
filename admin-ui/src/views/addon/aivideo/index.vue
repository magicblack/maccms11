<template>
  <MacPageShell :title="$t('views.aivideo.pageTitle')" :loading="false" :show-footer="false" data-testid="aivideo-page">
    <a-tabs v-model:activeKey="activeTab" data-testid="aivideo-tabs">
      <a-tab-pane key="tasks" :tab="$t('views.aivideo.tabTasks')" />
      <a-tab-pane key="new" :tab="$t('views.aivideo.tabNew')" />
      <a-tab-pane key="settings" :tab="$t('views.aivideo.tabSettings')" />
    </a-tabs>

    <div v-if="activeTab === 'tasks'" data-testid="aivideo-tasks">
      <div class="mac-aivideo__toolbar">
        <a-space>
          <a-button type="primary" :loading="advancing" data-testid="aivideo-refresh" @click="refreshProgress">
            {{ $t('views.aivideo.btnRefresh') }}
          </a-button>
          <a-button danger data-testid="aivideo-cleanup" @click="confirmCleanup">{{ $t('views.aivideo.btnCleanup') }}</a-button>
          <a-button :loading="pinging" data-testid="aivideo-ping" @click="doPing">{{ $t('views.aivideo.btnPing') }}</a-button>
        </a-space>
        <span class="mac-aivideo__hint">{{ $t('views.aivideo.tipPolling') }}</span>
      </div>
      <a-table
        :columns="taskColumns"
        :data-source="tasks"
        :loading="tasksLoading"
        :pagination="false"
        :locale="{ emptyText: $t('views.aivideo.noTask') }"
        row-key="task_id"
        size="small"
        data-testid="aivideo-task-table"
      >
        <template #bodyCell="{ column, record }">
          <template v-if="column.key === 'vod'">{{ record.vod_name }}<span class="mac-aivideo__muted"> #{{ record.vod_id }}</span></template>
          <template v-else-if="column.key === 'status'">
            <a-tag :color="statusColor(record.status)" data-testid="aivideo-task-status">{{ statusLabel(record.status) }}</a-tag>
            <div v-if="record.error" class="mac-aivideo__error" data-testid="aivideo-task-error">{{ record.error }}</div>
          </template>
          <template v-else-if="column.key === 'progress'">
            <a-progress :percent="record.progress" size="small" :status="Number(record.status) === 4 ? 'exception' : undefined" />
          </template>
          <template v-else-if="column.key === 'op'">
            <a-space>
              <a v-if="record.url" :href="record.url" target="_blank" rel="noopener noreferrer" data-testid="aivideo-task-view">
                {{ $t('views.aivideo.btnView') }}
              </a>
              <a-button
                v-if="Number(record.status) === 4"
                size="small"
                type="link"
                data-testid="aivideo-task-retry"
                @click="doRetry(record.task_id)"
              >
                {{ $t('views.aivideo.btnRetry') }}
              </a-button>
              <a-button size="small" type="link" danger data-testid="aivideo-task-delete" @click="confirmDelete(record.task_id)">
                {{ $t('views.aivideo.btnDelete') }}
              </a-button>
            </a-space>
          </template>
        </template>
      </a-table>
      <div v-if="taskTotal > 0" class="mac-aivideo__pager">
        <span class="mac-aivideo__muted">{{ $t('views.aivideo.labelPage', { page: taskPage, pages: taskPageCount, total: taskTotal }) }}</span>
        <a-pagination
          v-model:current="taskPage"
          :total="taskTotal"
          :page-size="20"
          :show-size-changer="false"
          size="small"
          @change="loadTasks"
        />
      </div>
    </div>

    <div v-else-if="activeTab === 'new'" class="mac-aivideo__new" data-testid="aivideo-new">
      <a-input-search
        v-model:value="keyword"
        :placeholder="$t('views.aivideo.phSearch')"
        :enter-button="$t('views.aivideo.btnSearch')"
        :loading="searching"
        style="max-width: 420px"
        data-testid="aivideo-search"
        @search="doSearch"
      />
      <a-list v-if="vodOptions.length" size="small" :data-source="vodOptions" class="mac-aivideo__vods" data-testid="aivideo-vods">
        <template #renderItem="{ item }">
          <a-list-item>
            <span>#{{ item.id }} {{ item.name }}<span class="mac-aivideo__muted"> {{ item.year || '' }} {{ item.class }}</span></span>
            <template #actions>
              <a-button size="small" type="link" :data-testid="`aivideo-pick-${item.id}`" @click="pickVod(item)">
                {{ $t('views.aivideo.btnPick') }}
              </a-button>
            </template>
          </a-list-item>
        </template>
      </a-list>

      <a-spin :spinning="previewing">
        <a-form v-if="picked" layout="vertical" class="mac-aivideo__form" data-testid="aivideo-preview-form">
          <p>{{ $t('views.aivideo.labelPicked') }}#{{ picked.id }} {{ picked.name }}</p>
          <a-alert v-if="previewMessage" type="warning" show-icon :message="previewMessage" class="mac-aivideo__alert" />
          <a-form-item :label="$t('views.aivideo.labelSubject')">
            <a-input v-model:value="draft.subject" :maxlength="1000" data-testid="aivideo-subject" />
          </a-form-item>
          <a-form-item :label="$t('views.aivideo.labelScript')">
            <a-textarea v-model:value="draft.script" :rows="6" :maxlength="5000" data-testid="aivideo-script" />
          </a-form-item>
          <a-form-item :label="$t('views.aivideo.labelTerms')">
            <a-input v-model:value="draft.terms" data-testid="aivideo-terms" />
          </a-form-item>
          <p class="mac-aivideo__hint">{{ $t('views.aivideo.tipEditable') }}</p>
          <a-button type="primary" :loading="submitting" data-testid="aivideo-submit" @click="doSubmit">
            {{ $t('views.aivideo.btnSubmit') }}
          </a-button>
        </a-form>
      </a-spin>
    </div>

    <div v-else class="mac-aivideo__settings" data-testid="aivideo-settings">
      <a-spin :spinning="settingsLoading">
        <a-form layout="vertical" class="mac-aivideo__form">
          <a-form-item
            v-for="field in schema"
            :key="field.key"
            :label="field.label"
            :extra="fieldExtra(field)"
            :required="field.required"
          >
            <a-radio-group v-if="field.type === 'bool'" v-model:value="form[field.key]" :data-testid="`aivideo-cfg-${field.key}`">
              <a-radio value="1">{{ $t('views.common.open') }}</a-radio>
              <a-radio value="0">{{ $t('views.common.disable') }}</a-radio>
            </a-radio-group>
            <a-select
              v-else-if="field.type === 'enum'"
              v-model:value="form[field.key]"
              :options="field.options"
              :data-testid="`aivideo-cfg-${field.key}`"
            />
            <a-select
              v-else-if="field.type === 'string_list'"
              v-model:value="form[field.key]"
              mode="tags"
              :token-separators="[',']"
              :open="false"
              :data-testid="`aivideo-cfg-${field.key}`"
            />
            <a-input-password
              v-else-if="field.secret"
              :value="textField(form[field.key])"
              @update:value="(v) => (form[field.key] = v)"
              :maxlength="field.max_length ?? undefined"
              autocomplete="new-password"
              :data-testid="`aivideo-cfg-${field.key}`"
            />
            <a-input
              v-else
              :value="textField(form[field.key])"
              @update:value="(v) => (form[field.key] = v)"
              :maxlength="field.max_length ?? undefined"
              :data-testid="`aivideo-cfg-${field.key}`"
            />
          </a-form-item>
          <a-space>
            <a-button type="primary" :loading="settingsSaving" data-testid="aivideo-settings-save" @click="saveSettings">
              {{ $t('views.common.save') }}
            </a-button>
            <a-button :loading="pinging" data-testid="aivideo-settings-ping" @click="doPing">{{ $t('views.aivideo.btnPing') }}</a-button>
          </a-space>
        </a-form>
        <a-divider />
        <h4>{{ $t('views.aivideo.sectionCron') }}</h4>
        <p class="mac-aivideo__hint">{{ $t('views.aivideo.tipCron') }}</p>
        <a-typography-paragraph v-if="cronUrl" copyable code data-testid="aivideo-cron-url">{{ cronUrl }}</a-typography-paragraph>
      </a-spin>
    </div>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
  import { useRoute } from 'vue-router'
  import { Modal, message } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import { useI18n } from '@/hooks/useI18n'
  import { ApiError } from '@/adapters/http/types'
  import {
    AIVIDEO_SLUG,
    AIVIDEO_STATUS_KEYS,
    advanceAivideoTasks,
    cleanupAivideoTasks,
    deleteAivideoTask,
    fetchAivideoCronPath,
    fetchAivideoTasks,
    isAivideoPending,
    pingAivideo,
    previewAivideoScript,
    retryAivideoTask,
    searchAivideoVods,
    splitAivideoTerms,
    submitAivideoTask,
  } from '@/api/aivideo'
  import type { AivideoTask, AivideoVodOption } from '@/api/aivideo'
  import {
    buildSchemaConfigPayload,
    fetchPluginConfigWithSchema,
    schemaConfigForm,
    updatePluginConfig,
    validateSchemaConfig,
  } from '@/api/plugin'
  import type { PluginConfigFieldSchema, SchemaFormValue } from '@/api/plugin'

  defineOptions({ name: 'AddonAivideoPage' })

  const { t } = useI18n()
  const route = useRoute()

  /** 任务台开着且有未完成任务时每 5 秒推进一次（v10 任务台同） */
  const POLL_MS = 5000

  const activeTab = ref<'tasks' | 'new' | 'settings'>('tasks')
  const pinging = ref(false)

  const tasks = ref<AivideoTask[]>([])
  const tasksLoading = ref(false)
  const taskPage = ref(1)
  const taskTotal = ref(0)
  const taskPageCount = ref(1)
  const advancing = ref(false)
  let pollTimer: ReturnType<typeof setInterval> | undefined

  const taskColumns = computed(() => [
    { title: 'ID', dataIndex: 'task_id', key: 'task_id', width: 70 },
    { title: t('views.aivideo.thVod'), key: 'vod', width: 180 },
    { title: t('views.aivideo.thSubject'), dataIndex: 'subject', key: 'subject' },
    { title: t('views.aivideo.thStatus'), key: 'status', width: 200 },
    { title: t('views.aivideo.thProgress'), key: 'progress', width: 150 },
    { title: t('views.aivideo.thTime'), dataIndex: 'created_at', key: 'created_at', width: 170 },
    { title: t('views.aivideo.thOp'), key: 'op', width: 170 },
  ])

  const keyword = ref('')
  const searching = ref(false)
  const vodOptions = ref<AivideoVodOption[]>([])
  const picked = ref<AivideoVodOption | null>(null)
  const previewing = ref(false)
  const previewMessage = ref('')
  const submitting = ref(false)
  const draft = reactive({ subject: '', script: '', terms: '' })

  const schema = ref<PluginConfigFieldSchema[]>([])
  const form = ref<Record<string, SchemaFormValue>>({})
  // ：文本类字段的值恒为字符串（`schemaConfigForm()` 只有 string_list 才是数组），绑定输入框时取出字符串。
  const textField = (v: SchemaFormValue | undefined) => (typeof v === 'string' ? v : (v ?? []).join(','))
  const settingsLoading = ref(false)
  const settingsSaving = ref(false)
  const cronPath = ref('')
  const cronUrl = computed(() => (cronPath.value ? `${window.location.origin}${cronPath.value}` : ''))

  function errorText(e: unknown) {
    return e instanceof ApiError ? e.message : String(e)
  }

  function statusLabel(status: number) {
    const key = AIVIDEO_STATUS_KEYS[Number(status)]
    return key ? t(`views.aivideo.${key}`) : String(status)
  }

  function statusColor(status: number) {
    return ({ 1: 'blue', 2: 'processing', 3: 'green', 4: 'red' } as Record<number, string>)[Number(status)] || 'default'
  }

  async function loadTasks() {
    tasksLoading.value = true
    try {
      const res = await fetchAivideoTasks({ page: taskPage.value })
      tasks.value = res.items
      taskTotal.value = res.total
      taskPage.value = res.page
      taskPageCount.value = res.pageCount
    } catch (e) {
      message.error(errorText(e))
    } finally {
      tasksLoading.value = false
    }
  }

  async function refreshProgress() {
    advancing.value = true
    try {
      await advanceAivideoTasks()
      await loadTasks()
    } catch (e) {
      message.error(errorText(e))
    } finally {
      advancing.value = false
    }
  }

  /** 自动推进：失败静默（手动「刷新进度」会给出原因），不打断站长操作 */
  async function pollOnce() {
    if (activeTab.value !== 'tasks' || advancing.value) return
    if (!tasks.value.some((row) => isAivideoPending(Number(row.status)))) return
    try {
      await advanceAivideoTasks()
      const res = await fetchAivideoTasks({ page: taskPage.value })
      tasks.value = res.items
      taskTotal.value = res.total
    } catch {
      // 静默
    }
  }

  async function doRetry(id: number) {
    try {
      await retryAivideoTask(id)
      message.success(t('views.aivideo.tipWorking'))
      await loadTasks()
    } catch (e) {
      message.error(errorText(e))
    }
  }

  function confirmDelete(id: number) {
    Modal.confirm({
      content: t('views.aivideo.confirmDelete'),
      okType: 'danger',
      onOk: async () => {
        try {
          await deleteAivideoTask(id)
          await loadTasks()
        } catch (e) {
          message.error(errorText(e))
        }
      },
    })
  }

  function confirmCleanup() {
    Modal.confirm({
      title: t('views.aivideo.tipCleanup'),
      content: t('views.aivideo.confirmCleanup'),
      okType: 'danger',
      onOk: async () => {
        try {
          const n = await cleanupAivideoTasks(30)
          message.success(t('views.aivideo.cleanupDone', { n }))
          taskPage.value = 1
          await loadTasks()
        } catch (e) {
          message.error(errorText(e))
        }
      },
    })
  }

  async function doSearch() {
    const wd = keyword.value.trim()
    if (!wd) {
      message.warning(t('views.aivideo.keywordRequired'))
      return
    }
    searching.value = true
    try {
      vodOptions.value = await searchAivideoVods(wd)
    } catch (e) {
      message.error(errorText(e))
    } finally {
      searching.value = false
    }
  }

  async function pickVod(item: AivideoVodOption) {
    picked.value = item
    previewing.value = true
    previewMessage.value = ''
    try {
      const res = await previewAivideoScript(item.id)
      draft.subject = res.subject
      draft.script = res.script
      draft.terms = res.terms.join(', ')
      previewMessage.value = res.message
    } catch (e) {
      message.error(errorText(e))
    } finally {
      previewing.value = false
    }
  }

  async function doSubmit() {
    if (!picked.value) return
    submitting.value = true
    try {
      await submitAivideoTask({
        vodId: picked.value.id,
        subject: draft.subject,
        script: draft.script,
        terms: splitAivideoTerms(draft.terms),
      })
      message.success(t('views.aivideo.tipWorking'))
      picked.value = null
      activeTab.value = 'tasks'
      taskPage.value = 1
    } catch (e) {
      message.error(errorText(e))
    } finally {
      submitting.value = false
    }
  }

  async function doPing() {
    pinging.value = true
    try {
      message.success((await pingAivideo()) || t('views.aivideo.pingOk'))
    } catch (e) {
      message.error(errorText(e))
    } finally {
      pinging.value = false
    }
  }

  function fieldExtra(field: PluginConfigFieldSchema) {
    if (field.help) return field.help
    if (field.type === 'int' && field.min !== null && field.max !== null) return `${field.min}–${field.max}`
    return undefined
  }

  async function loadSettings() {
    settingsLoading.value = true
    try {
      const res = await fetchPluginConfigWithSchema(AIVIDEO_SLUG)
      schema.value = res.schema
      form.value = schemaConfigForm(res.schema, res.values)
      cronPath.value = await fetchAivideoCronPath()
    } catch (e) {
      message.error(errorText(e))
    } finally {
      settingsLoading.value = false
    }
  }

  async function saveSettings() {
    const invalid = validateSchemaConfig(schema.value, form.value)
    if (invalid) {
      const field = schema.value.find((f) => f.key === invalid.field)
      const label = field?.label || invalid.field
      if (invalid.reason === 'invalidNumber') message.warning(t('views.addon.index.errInvalidNumber'))
      else if (invalid.reason === 'outOfRange') message.warning(t('views.addon.index.errOutOfRange', { min: field?.min ?? '', max: field?.max ?? '' }))
      else if (invalid.reason === 'required') message.warning(t('views.addon.index.errRequired', { label }))
      else message.warning(t('views.addon.index.errTooLong', { label, max: field?.max_length ?? '' }))
      return
    }
    settingsSaving.value = true
    try {
      await updatePluginConfig(AIVIDEO_SLUG, buildSchemaConfigPayload(schema.value, form.value))
      message.success(t('views.addon.index.configAlreadySave'))
      cronPath.value = await fetchAivideoCronPath()
    } catch (e) {
      message.error(errorText(e))
    } finally {
      settingsSaving.value = false
    }
  }

  watch(activeTab, (tab) => {
    if (tab === 'tasks') loadTasks()
    else if (tab === 'settings' && !schema.value.length) loadSettings()
  })

  /** 影片编辑页「生成宣传片」带来的 `vod_id`：直接切到新建任务并预览该片 */
  async function openFromVod(vodId: number) {
    activeTab.value = 'new'
    keyword.value = String(vodId)
    try {
      const found = await searchAivideoVods(String(vodId))
      vodOptions.value = found
      if (found.length) await pickVod(found[0])
    } catch (e) {
      message.error(errorText(e))
    }
  }

  onMounted(() => {
    const vodId = Number(route.query.vod_id || 0)
    if (vodId > 0) openFromVod(vodId)
    else loadTasks()
    pollTimer = setInterval(pollOnce, POLL_MS)
  })

  onBeforeUnmount(() => {
    if (pollTimer) clearInterval(pollTimer)
  })
</script>

<style lang="less" scoped>
  .mac-aivideo__toolbar {
    display: flex;
    flex-wrap: wrap;
    gap: 12px;
    align-items: center;
    margin-bottom: 12px;
    text-align: left;
  }

  .mac-aivideo__hint,
  .mac-aivideo__muted {
    color: rgba(0, 0, 0, 0.45);
    font-size: 12px;
  }

  .mac-aivideo__error {
    color: #cf1322;
    font-size: 12px;
    word-break: break-all;
  }

  .mac-aivideo__pager {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-top: 12px;
  }

  .mac-aivideo__vods {
    max-width: 720px;
    margin-top: 12px;
  }

  .mac-aivideo__form {
    max-width: 720px;
    margin-top: 16px;
  }

  .mac-aivideo__alert {
    margin-bottom: 12px;
  }
</style>
