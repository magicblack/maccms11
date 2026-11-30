<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <a-alert type="info" show-icon class="mac-theme-gen__tip" :message="$t('views.theme_gen.index.k31c0ea')" />
    <a-alert type="warning" show-icon class="mac-theme-gen__tip" :message="$t('views.theme_gen.index.baseHint')" />

    <a-form layout="vertical" data-testid="theme-gen-form" :model="form">
      <a-row :gutter="16">
        <a-col :span="12">
          <a-form-item :label="$t('views.theme_gen.index.themeDirectory')" required>
            <a-input v-model:value="form.dir" placeholder="myskin" data-testid="theme-gen-dir" />
          </a-form-item>
        </a-col>
        <a-col :span="12">
          <a-form-item :label="$t('views.theme_gen.index.themeName')">
            <a-input v-model:value="form.name" :placeholder="$t('views.theme_gen.index.ke58dba')" />
          </a-form-item>
        </a-col>
        <a-col :span="12">
          <a-form-item :label="$t('views.theme_gen.index.k5ea1c6')">
            <a-input v-model:value="form.style" :placeholder="$t('views.theme_gen.index.k6e13eb')" data-testid="theme-gen-style" />
          </a-form-item>
        </a-col>
        <a-col :span="12">
          <a-form-item :label="$t('views.theme_gen.index.k9ad79a')">
            <a-input v-model:value="form.colors" placeholder="#0e0e0e / #ff9000" />
          </a-form-item>
        </a-col>
        <a-col :span="12">
          <a-form-item :label="$t('views.theme_gen.index.ka099e9')">
            <a-input v-model:value="form.layout" :placeholder="$t('views.theme_gen.index.ke92e52')" />
          </a-form-item>
        </a-col>
        <a-col :span="24">
          <a-form-item :label="$t('views.theme_gen.index.k865de9')">
            <a-textarea v-model:value="form.notes" :rows="4" />
          </a-form-item>
        </a-col>
      </a-row>

      <a-space>
        <a-button type="primary" :loading="running" data-testid="theme-gen-run" @click="submit">{{ $t('views.theme_gen.index.k5c4ddf') }}</a-button>
        <router-link to="/mac/7/template/index"><a-button>{{ $t('views.theme_gen.index.ka7d7f1') }}</a-button></router-link>
      </a-space>
      <p v-if="taskStateText" class="mac-theme-gen__state" data-testid="theme-gen-task-state">{{ taskStateText }}</p>
    </a-form>

    <a-card
      v-if="resultVisible"
      size="small"
      class="mac-theme-gen__result"
      :title="$t('views.theme_gen.index.generateResult')"
      :data-testid="taskFailed ? 'theme-gen-result-failed' : 'theme-gen-result-ok'"
    >
      <p>{{ resultMessage }}</p>
      <ul v-if="resultItems.length" class="mac-theme-gen__list">
        <li v-for="(line, index) in resultItems" :key="index">{{ line }}</li>
      </ul>
      <p v-if="resultApplied.length" class="mac-theme-gen__applied" data-testid="theme-gen-result-applied">
        <b>{{ $t('views.theme_gen.index.appliedTitle') }}</b>
        <a-tag v-for="(chip, index) in resultApplied" :key="index">{{ chip }}</a-tag>
      </p>
      <ul v-if="resultCoverage.length" class="mac-theme-gen__list">
        <li v-for="(c, index) in resultCoverage" :key="index">
          <a-tag :color="c.status === 'implemented' ? 'green' : c.status === 'skipped' ? 'default' : 'orange'">{{ coverageLabel(c.status) }}</a-tag>
          {{ c.requirement }}<template v-if="c.note"> — {{ c.note }}</template>
        </li>
      </ul>
      <ThemeGenResultLinks :links="resultLinks" testid-prefix="theme-gen-result" @open-designer="openDesigner" />
    </a-card>

    <a-divider />

    <a-card size="small" class="mac-theme-gen__detect" data-testid="theme-gen-detect">
      <template #title>{{ $t('views.theme_gen.index.detectTitle') }}</template>
      <p class="mac-theme-gen__hint">{{ $t('views.theme_gen.index.detectHint') }}</p>

      <a-radio-group v-model:value="detect.mode" button-style="solid" :disabled="detecting" data-testid="theme-gen-detect-mode">
        <a-radio-button value="text">{{ $t('views.theme_gen.index.detectModeText') }}</a-radio-button>
        <a-radio-button value="image">{{ $t('views.theme_gen.index.detectModeImage') }}</a-radio-button>
        <a-radio-button value="url">{{ $t('views.theme_gen.index.detectModeUrl') }}</a-radio-button>
      </a-radio-group>

      <div class="mac-theme-gen__detect-input">
        <a-textarea
          v-if="detect.mode === 'text'"
          v-model:value="detect.spec"
          :rows="4"
          :placeholder="$t('views.theme_gen.index.detectSpecPlaceholder')"
          data-testid="theme-gen-detect-spec"
        />
        <a-input
          v-else-if="detect.mode === 'url'"
          v-model:value="detect.url"
          :placeholder="$t('views.theme_gen.index.detectUrlPlaceholder')"
          data-testid="theme-gen-detect-url"
        />
        <div v-else class="mac-theme-gen__detect-image">
          <input
            ref="detectImageInput"
            type="file"
            accept="image/png,image/jpeg,image/webp,image/gif"
            style="display: none"
            data-testid="theme-gen-detect-image-file"
            @change="onDetectImageChange"
          />
          <a-button :disabled="detecting" data-testid="theme-gen-detect-image-btn" @click="detectImageInput?.click()">
            {{ $t('views.theme_gen.index.detectChooseImage') }}
          </a-button>
          <img v-if="detect.imagePreview" :src="detect.imagePreview" class="mac-theme-gen__detect-preview" alt="" />
        </div>
      </div>

      <a-space class="mac-theme-gen__detect-actions">
        <a-button type="primary" :loading="detecting" data-testid="theme-gen-detect-run" @click="runDetect">
          {{ $t('views.theme_gen.index.detectRun') }}
        </a-button>
        <span v-if="detectStateText" class="mac-theme-gen__state">{{ detectStateText }}</span>
      </a-space>

      <template v-if="detected">
        <a-divider>{{ $t('views.theme_gen.index.detectResultTitle') }}</a-divider>
        <a-row :gutter="12">
          <a-col :span="8">
            <a-form-item :label="$t('views.theme_gen.index.detectThemeName')">
              <a-input v-model:value="applyForm.themeName" data-testid="theme-gen-apply-name" />
            </a-form-item>
          </a-col>
          <a-col :span="8">
            <a-form-item :label="$t('views.theme_gen.index.detectFont')">
              <a-input v-model:value="applyForm.fontFamily" data-testid="theme-gen-apply-font" />
            </a-form-item>
          </a-col>
          <a-col :span="4">
            <a-form-item :label="$t('views.theme_gen.index.detectFontSize')">
              <a-input v-model:value="applyForm.fontSize" data-testid="theme-gen-apply-font-size" />
            </a-form-item>
          </a-col>
          <a-col :span="4">
            <a-form-item :label="$t('views.theme_gen.index.detectIsDark')">
              <a-tag :color="detected.is_dark ? 'default' : 'blue'">
                {{ detected.is_dark ? $t('views.theme_gen.index.detectDarkYes') : $t('views.theme_gen.index.detectDarkNo') }}
              </a-tag>
            </a-form-item>
          </a-col>
        </a-row>

        <a-row :gutter="12">
          <a-col v-for="ck in DETECT_COLORS" :key="ck.key" :span="6">
            <a-form-item :label="t(`views.theme_gen.index.color_${ck.key}`)">
              <a-input-group compact>
                <input
                  type="color"
                  class="mac-theme-gen__color-input"
                  :value="applyForm.colors[ck.key] || '#000000'"
                  :data-testid="`theme-gen-apply-color-${ck.key}`"
                  @input="(e: Event) => (applyForm.colors[ck.key] = (e.target as HTMLInputElement).value)"
                />
                <a-input
                  style="width: calc(100% - 40px)"
                  :value="applyForm.colors[ck.key]"
                  @update:value="(v: string) => (applyForm.colors[ck.key] = v)"
                />
              </a-input-group>
            </a-form-item>
          </a-col>
        </a-row>

        <ul v-if="detected.notes?.length" class="mac-theme-gen__list">
          <li v-for="(n, i) in detected.notes" :key="i">{{ n }}</li>
        </ul>

        <a-space class="mac-theme-gen__detect-actions">
          <a-button :disabled="!form.dir.trim()" :loading="applying" data-testid="theme-gen-apply-run" @click="runApply">
            {{ $t('views.theme_gen.index.applyRun') }}
          </a-button>
          <span class="mac-theme-gen__hint">{{ $t('views.theme_gen.index.applyDirHint') }}</span>
        </a-space>
        <a-alert v-if="applyMessage" type="success" show-icon class="mac-theme-gen__apply-result" :message="applyMessage" />
        <ThemeGenResultLinks v-if="applyMessage" :links="applyLinks" testid-prefix="theme-gen-apply" @open-designer="openDesigner" />
      </template>
    </a-card>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onBeforeUnmount, reactive, ref } from 'vue'
  import { useRouter } from 'vue-router'
  import { message } from 'ant-design-vue'
  import ThemeGenResultLinks from './ThemeGenResultLinks.vue'
  import type { ThemeGenLinks } from './types'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import { ApiError } from '@/adapters/http'
  import {
    adminThemeAiDetect,
    adminThemeAiGenerateApply,
    adminThemeAiGenerateDesign,
    adminThemeAiTask,
  } from '@/api/generated/endpoints/admin-theme-ai'
  import { processAiImageFile } from '@/views/theme_design/design/utils/tdAiImage'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()
  const router = useRouter()

  defineOptions({ name: 'ThemeGenPage' })

  /** 生成 / 应用结果（契约 `ThemeAiApplyResult`；生成任务的 result 另有 coverage）。 */
  type ThemeAiResult = {
    applied?: { colors?: number; font?: number; font_size?: number; sections?: number; nav?: number }
    coverage?: { requirement: string; status: string; note?: string }[]
    new_theme?: string
    new_created?: boolean
    version?: string
    preview?: string
    design_url?: string
  }

  const resultApplied = ref<string[]>([])
  const resultCoverage = ref<NonNullable<ThemeAiResult['coverage']>>([])
  const resultLinks = ref<ThemeGenLinks>({})
  const applyLinks = ref<ThemeGenLinks>({})

  /** 各类生效计数 → 标签（与设计器概览的 AI 卡片同一口径，含首页区块数，）。 */
  function appliedChips(ap: ThemeAiResult['applied']): string[] {
    if (!ap) return []
    const chips: string[] = []
    if (ap.colors) chips.push(t('views.theme_gen.index.appliedColors', { n: ap.colors }))
    if (ap.font) chips.push(t('views.theme_gen.index.appliedFont'))
    if (ap.font_size) chips.push(t('views.theme_gen.index.appliedFontSize', { n: ap.font_size }))
    if (ap.sections) chips.push(t('views.theme_gen.index.appliedSections', { n: ap.sections }))
    if (ap.nav) chips.push(t('views.theme_gen.index.appliedNav', { n: ap.nav }))
    return chips
  }

  function coverageLabel(status: string): string {
    if (status === 'implemented') return t('views.theme_gen.index.covImplemented')
    if (status === 'skipped') return t('views.theme_gen.index.covSkipped')
    return t('views.theme_gen.index.covPartial')
  }

  function linksOf(r: ThemeAiResult): ThemeGenLinks {
    return { preview: r.preview || '', designUrl: r.design_url || '' }
  }

  /** `design_url` 是后台 SPA 的完整地址（`/admin/#/mac/…`），站内跳转取 `#` 之后的路由部分。 */
  function openDesigner(designUrl: string) {
    const hash = designUrl.includes('#') ? designUrl.slice(designUrl.indexOf('#') + 1) : designUrl
    if (hash) router.push(hash)
  }

  const pageTitle = computed(() => t('views.theme_gen.index.themeGenerate'))
  const loading = ref(false)
  const running = ref(false)
  const form = reactive({
    dir: '',
    name: '',
    style: '',
    colors: '',
    layout: '',
    notes: '',
  })
  const resultVisible = ref(false)
  const resultMessage = ref('')
  const resultItems = ref<string[]>([])

  /**
   * 表单 → 设计描述（spec，纯文本，服务端截 12000 字）。
   * 底座固定为「当前启用的主题」（服务端克隆，契约没有 parent 参数），
   * 目录/名称单独走 new_dir/new_name（目录名解析优先级：UI 输入 > 模型 > 派生）。
   */
  function buildSpec(): string {
    const lines: string[] = []
    if (form.name.trim()) lines.push(`${t('views.theme_gen.index.themeName')}：${form.name.trim()}`)
    if (form.style.trim()) lines.push(`${t('views.theme_gen.index.k5ea1c6')}：${form.style.trim()}`)
    if (form.colors.trim()) lines.push(`${t('views.theme_gen.index.k9ad79a')}：${form.colors.trim()}`)
    if (form.layout.trim()) lines.push(`${t('views.theme_gen.index.ka099e9')}：${form.layout.trim()}`)
    if (form.notes.trim()) lines.push(`${t('views.theme_gen.index.k865de9')}：${form.notes.trim()}`)
    return lines.join('\n')
  }

  const taskStateText = ref('')
  const taskFailed = ref(false)
  // 「生成」与「探测」是两条互不相干的轮询：各用一个定时器与一个代次号，
  // 互不 stop 对方（共用一个定时器时，后点的那个会把先点的轮询链清掉，按钮永远 loading）。
  // 代次号用于挡住「回调正在 await 时被 stop，await 返回后又续约新定时器」的情形。
  let genTimer: ReturnType<typeof setTimeout> | null = null
  let genEpoch = 0
  let detectTimer: ReturnType<typeof setTimeout> | null = null
  let detectEpoch = 0

  onBeforeUnmount(() => {
    stopGenPoll()
    stopDetectPoll()
  })

  function stopGenPoll() {
    genEpoch++
    if (genTimer) {
      clearTimeout(genTimer)
      genTimer = null
    }
  }

  function stopDetectPoll() {
    detectEpoch++
    if (detectTimer) {
      clearTimeout(detectTimer)
      detectTimer = null
    }
  }

  /** 轮询主题 AI 任务（3 秒一次，上限 100 次 ≈ 5 分钟；状态机 queued→processing→done/failed） */
  function pollTask(taskId: number, attempt = 0, epoch = genEpoch) {
    if (attempt >= 100) {
      running.value = false
      taskStateText.value = t('views.theme_gen.index.taskTimeout')
      return
    }
    genTimer = setTimeout(async () => {
      try {
        const task = (await adminThemeAiTask(taskId)) as unknown as {
          state: string
          result?: ThemeAiResult | null
          error?: string | null
        }
        if (task.state === 'done') {
          running.value = false
          taskStateText.value = ''
          taskFailed.value = false
          resultVisible.value = true
          resultMessage.value = t('views.theme_gen.index.taskDone')
          const r = task.result || {}
          const items: string[] = []
          if (r.new_theme) items.push(`${t('views.theme_gen.index.resultNewTheme')}：${r.new_theme}${r.new_created ? `（${t('views.theme_gen.index.resultNewCreated')}）` : ''}`)
          if (r.version) items.push(`${t('views.theme_gen.index.resultVersion')}：${r.version}`)
          resultItems.value = items
          resultApplied.value = appliedChips(r.applied)
          resultCoverage.value = Array.isArray(r.coverage) ? r.coverage : []
          resultLinks.value = linksOf(r)
          message.success(t('views.theme_gen.index.taskDone'))
          return
        }
        if (task.state === 'failed') {
          running.value = false
          taskStateText.value = ''
          taskFailed.value = true
          resultVisible.value = true
          resultMessage.value = `${t('views.theme_gen.index.taskFailed')}${task.error ? `：${task.error}` : ''}`
          return
        }
        if (epoch !== genEpoch) return
        taskStateText.value = t('views.theme_gen.index.taskRunning')
        pollTask(taskId, attempt + 1, epoch)
      } catch (e) {
        if (epoch !== genEpoch) return
        running.value = false
        taskStateText.value = ''
        resultVisible.value = true
        taskFailed.value = true
        resultMessage.value = e instanceof ApiError ? e.message : t('views.common.loadFailed')
      }
    }, 3000)
  }

  async function submit() {
    const dir = form.dir.trim()
    if (!dir) {
      message.warning(t('views.theme_gen.index.pleaseFillThemeDirectory'))
      return
    }
    const spec = buildSpec()
    if (!spec) {
      message.warning(t('views.theme_gen.index.specEmpty'))
      return
    }
    stopGenPoll()
    const epoch = genEpoch
    running.value = true
    taskFailed.value = false
    resultVisible.value = false
    resultMessage.value = ''
    resultItems.value = []
    resultApplied.value = []
    resultCoverage.value = []
    resultLinks.value = {}
    taskStateText.value = t('views.theme_gen.index.taskQueued', { id: '' })
    try {
      const data = (await adminThemeAiGenerateDesign({
        spec,
        new_dir: dir,
        new_name: form.name.trim() || undefined,
      })) as unknown as { task_id?: number }
      if (!data.task_id) {
        throw new Error(t('views.common.loadFailed'))
      }
      taskStateText.value = t('views.theme_gen.index.taskQueued', { id: data.task_id })
      if (epoch !== genEpoch) return
      pollTask(data.task_id, 0, epoch)
    } catch (e) {
      running.value = false
      taskStateText.value = ''
      message.error(e instanceof ApiError ? e.message : t('views.common.loadFailed'))
    }
  }
  /**
   * 「探测 → 审阅 → 应用」链：
   * detect（mode=text|image|url，入队）→ 轮询 tasks/{id} 取 result.detected（8 色 + 字体 + 字号 +
   * is_dark + theme_name + notes，**不创建主题**）→ 人工改完 generate-apply 同步落成新主题。
   */
  const DETECT_COLORS = [
    { key: 'accent' },
    { key: 'accent_ink' },
    { key: 'bg' },
    { key: 'surface' },
    { key: 'surface_2' },
    { key: 'text' },
    { key: 'text_muted' },
    { key: 'border' },
  ] as const

  type DetectedDesign = {
    colors?: Record<string, string>
    font_family?: string
    font_size?: number
    is_dark?: boolean
    theme_name?: string
    notes?: string[]
  }

  const detect = reactive({
    mode: 'text' as 'text' | 'image' | 'url',
    spec: '',
    url: '',
    base64: '',
    mime: 'image/jpeg',
    imagePreview: '',
  })
  const detectImageInput = ref<HTMLInputElement | null>(null)
  const detecting = ref(false)
  const detectStateText = ref('')
  const detected = ref<DetectedDesign | null>(null)
  const applying = ref(false)
  const applyMessage = ref('')
  const applyForm = reactive({
    themeName: '',
    fontFamily: '',
    fontSize: '',
    colors: {} as Record<string, string>,
  })

  async function onDetectImageChange(event: Event) {
    const input = event.target as HTMLInputElement
    const file = input.files?.[0]
    input.value = ''
    if (!file) return
    const processed = await processAiImageFile(file)
    if (!processed) {
      message.warning(t('views.theme_gen.index.detectImageInvalid'))
      return
    }
    detect.base64 = processed.base64
    detect.mime = processed.mime
    detect.imagePreview = processed.previewUrl
  }

  function pollDetectTask(taskId: number, attempt = 0, epoch = detectEpoch) {
    if (attempt >= 100) {
      detecting.value = false
      detectStateText.value = t('views.theme_gen.index.taskTimeout')
      return
    }
    detectTimer = setTimeout(async () => {
      try {
        const task = (await adminThemeAiTask(taskId)) as unknown as {
          state: string
          result?: { detected?: DetectedDesign } | null
          error?: string | null
        }
        if (task.state === 'done') {
          detecting.value = false
          detectStateText.value = ''
          const d = task.result?.detected || null
          detected.value = d
          if (d) {
            applyForm.themeName = String(d.theme_name || '')
            applyForm.fontFamily = String(d.font_family || '')
            applyForm.fontSize = d.font_size != null ? String(d.font_size) : ''
            const colors: Record<string, string> = {}
            DETECT_COLORS.forEach(({ key }) => {
              colors[key] = String(d.colors?.[key] || '')
            })
            applyForm.colors = colors
          }
          message.success(t('views.theme_gen.index.detectDone'))
          return
        }
        if (task.state === 'failed') {
          detecting.value = false
          detectStateText.value = ''
          message.error(`${t('views.theme_gen.index.detectFailed')}${task.error ? `：${task.error}` : ''}`)
          return
        }
        if (epoch !== detectEpoch) return
        detectStateText.value = t('views.theme_gen.index.taskRunning')
        pollDetectTask(taskId, attempt + 1, epoch)
      } catch (e) {
        if (epoch !== detectEpoch) return
        detecting.value = false
        detectStateText.value = ''
        message.error(e instanceof ApiError ? e.message : t('views.common.loadFailed'))
      }
    }, 3000)
  }

  async function runDetect() {
    if (detect.mode === 'text' && !detect.spec.trim()) {
      message.warning(t('views.theme_gen.index.detectSpecPlaceholder'))
      return
    }
    if (detect.mode === 'url' && !detect.url.trim()) {
      message.warning(t('views.theme_gen.index.detectUrlPlaceholder'))
      return
    }
    if (detect.mode === 'image' && !detect.base64) {
      message.warning(t('views.theme_gen.index.detectChooseImage'))
      return
    }
    stopDetectPoll()
    const epoch = detectEpoch
    detecting.value = true
    detectStateText.value = t('views.theme_gen.index.taskQueued', { id: '' })
    detected.value = null
    applyMessage.value = ''
    try {
      const body: Record<string, unknown> = { mode: detect.mode }
      if (detect.mode === 'text') body.spec = detect.spec
      if (detect.mode === 'url') body.url = detect.url.trim()
      if (detect.mode === 'image') {
        body.image_type = detect.mime
        body.image_data = detect.base64
      }
      const data = (await adminThemeAiDetect(body as never)) as unknown as { task_id?: number }
      if (!data.task_id) throw new Error(t('views.common.loadFailed'))
      detectStateText.value = t('views.theme_gen.index.taskQueued', { id: data.task_id })
      if (epoch !== detectEpoch) return
      pollDetectTask(data.task_id, 0, epoch)
    } catch (e) {
      detecting.value = false
      detectStateText.value = ''
      message.error(e instanceof ApiError ? e.message : t('views.common.loadFailed'))
    }
  }

  async function runApply() {
    const dir = form.dir.trim()
    if (!dir) {
      message.warning(t('views.theme_gen.index.pleaseFillThemeDirectory'))
      return
    }
    applying.value = true
    applyMessage.value = ''
    try {
      const colors: Record<string, string> = {}
      DETECT_COLORS.forEach(({ key }) => {
        const v = String(applyForm.colors[key] || '').trim()
        if (v) colors[key] = v
      })
      const res = (await adminThemeAiGenerateApply({
        colors: colors as never,
        font_family: applyForm.fontFamily.trim() || undefined,
        font_size: Number(applyForm.fontSize) || undefined,
        new_name: applyForm.themeName.trim() || form.name.trim() || undefined,
        new_dir: dir,
      })) as unknown as ThemeAiResult
      applyLinks.value = linksOf(res || {})
      const line = t('views.theme_gen.index.applyDone', {
        theme: String(res?.new_theme || dir),
        version: String(res?.version || '—'),
      })
      applyMessage.value = line
      message.success(line)
    } catch (e) {
      message.error(e instanceof ApiError ? e.message : t('views.common.loadFailed'))
    } finally {
      applying.value = false
    }
  }
</script>

<style lang="less" scoped>
  .mac-theme-gen__tip {
    margin-bottom: 16px;
  }

  .mac-theme-gen__result {
    margin-top: 16px;
  }

  .mac-theme-gen__state {
    margin-top: 12px;
    color: var(--mac-admin-muted, #64748b);
    font-size: 13px;
  }

  .mac-theme-gen__list {
    margin: 8px 0 0;
    padding-left: 20px;
  }

  .mac-theme-gen__applied {
    margin: 8px 0 0;
  }
</style>
