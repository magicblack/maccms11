<template>
  <div class="td-card td-ai-card">
    <h3>{{ $t('views.theme_design.design.components.overviewAiCard.k1e3c95') }}</h3>
    <div class="td-tip">
      {{ $t('views.theme_design.design.components.overviewAiCard.kc35b8b') }}
    </div>
    <div v-if="!themeAiEnabled" class="td-tip is-off" data-testid="td-ai-disabled-tip">
      {{ $t('views.theme_design.design.components.overviewAiCard.aiDisabledTip') }}
    </div>

    <div class="td-ai-modes">
      <button
        v-for="m in modes"
        :key="m.id"
        type="button"
        class="td-ai-mode"
        :class="{ 'is-active': aiMode === m.id }"
        @click="setMode(m.id)"
      >
        {{ m.label }}
      </button>
    </div>

    <a-textarea v-model:value="spec" :rows="5" :placeholder="$t('views.theme_design.design.components.overviewAiCard.k04100e')" />

    <div v-show="aiMode === 'image'" class="td-ai-pane">
      <div
        class="td-ai-pastezone"
        tabindex="0"
        :class="{ 'is-hover': pasteHover }"
        @dragenter.prevent="pasteHover = true"
        @dragover.prevent="pasteHover = true"
        @dragleave="pasteHover = false"
        @drop.prevent="onDropImage"
      >
        <label class="td-ai-filebtn">
          <a-button size="small">{{ $t('views.theme_design.design.components.overviewAiCard.k38e639') }}</a-button>
          <input type="file" accept="image/png,image/jpeg,image/webp,image/gif" hidden @change="onPickImage" />
        </label>
        <span class="td-ai-paste-hint">{{ $t('views.theme_design.design.components.overviewAiCard.k9d3fdb') }}</span>
        <span v-if="imageName" class="td-ai-filename">{{ imageName }}</span>
        <div v-if="imagePreview" class="td-ai-imgprev">
          <img :src="imagePreview" alt="" />
        </div>
      </div>
    </div>

    <div v-show="aiMode === 'url'" class="td-ai-pane">
      <a-input v-model:value="referenceUrl" placeholder="https://example.com" />
    </div>

    <div class="td-ai-names">
      <div class="td-ai-field">
        <label>{{ $t('views.theme_design.design.components.overviewAiCard.themeName') }}</label>
        <a-input v-model:value="newName" :placeholder="$t('views.theme_design.design.components.overviewAiCard.kd7b63f')" />
      </div>
      <div class="td-ai-field">
        <label>{{ $t('views.theme_design.design.components.overviewAiCard.directoryName') }}</label>
        <a-input v-model:value="newDir" :placeholder="$t('views.theme_design.design.components.overviewAiCard.ka5982b')" />
      </div>
    </div>
    <div class="td-tip" style="margin-top: 6px">{{ $t('views.theme_design.design.components.overviewAiCard.k5290f2') }}</div>

    <div class="td-ai-toolbar">
      <label v-show="aiMode === 'text'" class="td-ai-filebtn">
        <a-button size="small">{{ $t('views.theme_design.design.components.overviewAiCard.k92e071') }}</a-button>
        <input
          type="file"
          accept=".md,.markdown,.txt,text/plain,text/markdown"
          hidden
          @change="onPickMd"
        />
      </label>
      <span v-if="mdFileName" class="td-ai-filename">{{ mdFileName }}</span>
      <a-button
        v-if="aiMode !== 'text'"
        size="small"
        class="td-ai-gen"
        :loading="detecting"
        :disabled="!themeAiEnabled || busy"
        @click="runDetect"
      >
        {{ $t('views.theme_design.design.components.overviewAiCard.ke80dd7') }}
      </a-button>
      <a-button
        v-else
        size="small"
        class="td-ai-gen"
        :loading="generating"
        :disabled="!themeAiEnabled || busy"
        @click="runGenerate"
      >
        {{ $t('views.theme_design.design.components.overviewAiCard.generate') }}
      </a-button>
    </div>

    <div v-if="statusText" class="td-ai-status" :class="{ 'is-error': statusError }">
      <span v-if="!statusError" class="td-ai-spin" />
      {{ statusText }}
    </div>

    <div v-if="detectedVisible" class="td-ai-detected">
      <div class="td-order-label">
        {{ $t('views.theme_design.design.components.overviewAiCard.k391cdf') }}
        <template v-if="detectedMode === 'image'"> {{ $t('views.theme_design.design.components.overviewAiCard.k755cac') }}</template>
        <template v-else-if="detectedMode === 'url'"> {{ $t('views.theme_design.design.components.overviewAiCard.k8c6d6e') }}</template>
      </div>
      <div class="td-ai-swatches">
        <div v-for="key in colorKeys" :key="key" class="td-ai-sw">
          <span class="td-ai-sw-key">{{ key }}</span>
          <input v-model="detectedColors[key]" type="color" class="td-ai-sw-color" />
          <input v-model="detectedColors[key]" type="text" class="td-ai-sw-hex" />
        </div>
      </div>
      <div class="td-ai-detected-row">
        <label>{{ $t('views.theme_design.design.components.overviewAiCard.k8456bc') }}</label>
        <a-select v-model:value="detectedFont" style="width: 260px" :options="fontOptions" />
        <label>{{ $t('views.theme_design.design.components.overviewAiCard.kfc55af') }}</label>
        <a-input-number v-model:value="detectedSize" :min="12" :max="22" />
      </div>
      <div v-if="detectedNotes.length" class="td-ai-notes">
        <b>{{ $t('views.theme_design.design.components.overviewAiCard.k0b28fa') }}</b>
        <span v-for="(n, i) in detectedNotes" :key="i" class="td-ai-chip2">{{ n }}</span>
      </div>
      <div class="td-ai-actions">
        <a-button
          size="small"
          class="td-ai-gen"
          :loading="applying"
          :disabled="!themeAiEnabled || busy"
          @click="runApplyDetected"
        >{{ $t('views.theme_design.design.components.overviewAiCard.ke2cae4') }}</a-button>
      </div>
    </div>

    <div v-if="resultVisible" class="td-ai-result">
      <div v-if="result?.new_theme" class="td-ai-applied">
        <b>{{ $t('views.theme_design.design.components.overviewAiCard.alreadyCreateNewTheme') }}</b>
        <span class="td-ai-chip2">template/{{ result.new_theme }}/</span>
      </div>
      <div v-if="appliedChips.length" class="td-ai-applied">
        <b>{{ $t('views.theme_design.design.components.overviewAiCard.kddf8d6') }}</b>
        <span v-for="(c, i) in appliedChips" :key="i" class="td-ai-chip2">{{ c }}</span>
      </div>
      <ul v-if="result?.coverage?.length" class="td-cov-list">
        <li v-for="(c, i) in result.coverage" :key="i">
          <span class="td-cov-badge" :class="covClass(c.status)">{{ covLabel(c.status) }}</span>
          <span class="td-cov-req">
            <b>{{ c.requirement }}</b>
            <span v-if="c.note">{{ c.note }}</span>
          </span>
        </li>
      </ul>
      <div class="td-ai-actions">
        <a-button v-if="previewOpenUrl" size="small" :href="previewOpenUrl" target="_blank" rel="noopener">
          {{ $t('views.theme_design.design.components.overviewAiCard.k645dbc') }}
        </a-button>
        <a-button v-if="result?.new_theme" size="small" type="primary" @click="openInDesigner">{{ $t('views.theme_design.design.components.overviewAiCard.ke0e070') }}</a-button>
        <a-button size="small" :disabled="!themeAiEnabled || busy" @click="runGenerate">{{ $t('views.theme_design.design.components.overviewAiCard.ka7c232') }}</a-button>
      </div>
    </div>
  </div>
</template>

<script lang="ts" setup>
  import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue'
  import { useRoute, useRouter } from 'vue-router'
  import { message } from 'ant-design-vue'
  import { imageFromDataTransfer, processAiImageFile } from '../utils/tdAiImage'
  import { ApiError } from '@/adapters/http'
  import {
    adminThemeAiDetect,
    adminThemeAiGenerateApply,
    adminThemeAiGenerateDesign,
    adminThemeAiTask,
  } from '@/api/generated/endpoints/admin-theme-ai'
  import type {
    ThemeAiApplyRequestColors,
    ThemeAiDetectRequest,
    ThemeAiDetectRequestImageType,
    ThemeAiGenerateDesignRequest,
  } from '@/api/generated/models'
  import { fetchThemeAiConfigForUi } from '@/api/themeAiConfig'
  import { useI18n } from '@/hooks/useI18n'
  import { absolutePreviewUrl } from '../v11SiteOrigin'

  /** v10 兼容层已下线：常量与类型就地保留（v11 端点就绪后替换为 generated 类型） */
  const TD_AI_FONTS = [
    { value: '', labelKey: 'system' },
    { value: 'Inter, system-ui, sans-serif', labelKey: 'inter' },
    { value: '"Noto Sans SC", sans-serif', labelKey: 'notoSansSc' },
    { value: '"Microsoft YaHei", sans-serif', labelKey: 'yahei' },
    { value: 'Georgia, serif', labelKey: 'serif' },
    { value: 'KaiTi, serif', labelKey: 'kaiti' },
  ]

  const TD_COLOR_KEYS = [
    'accent',
    'accent_ink',
    'bg',
    'surface',
    'surface_2',
    'text',
    'text_muted',
    'border',
  ] as const

  /**
   * 截图 mime 收窄到契约枚举：`tdAiImage` 只放行 png/jpeg/webp/gif（本函数与之同一份取值），
   * 其余一律按 jpeg 提交，不把未知字符串透给服务端。
   */
  function detectImageType(raw: string): ThemeAiDetectRequestImageType {
    return raw === 'image/png' || raw === 'image/webp' || raw === 'image/gif' ? raw : 'image/jpeg'
  }

  type TdAiGenerateResponse = {
    code: number
    msg: string
    applied?: {
      colors?: number
      font?: number
      font_size?: number
      sections?: number
      blocks?: number
      nav?: number
    }
    coverage?: { requirement: string; status: string; note?: string }[]
    new_theme?: string
    new_created?: boolean
    preview?: string
    design_url?: string
  }

  const { t } = useI18n()

  const AI_I18N_BASE = 'views.theme_design.design.components.overviewAiCard.'

  /**
   * 任务失败原因的机器码 → 文案键（契约 `ThemeAiTaskView.error`：前端据此映射多语言）。
   * 取值清单与该契约字段一一对应；`timeout`/`server_error`/`connection_failed` 等网络分类
   * 共用一条文案（契约里形式是 `<分类>: <说明>`）。
   */
  const AI_ERROR_KEYS: Record<string, string> = {
    gen_bad_response: 'aiErrGenBadResponse',
    theme_dir_invalid: 'aiErrThemeDirInvalid',
    theme_apply_failed: 'aiErrThemeApplyFailed',
    theme_detect_empty: 'aiErrDetectEmpty',
    theme_detect_fetch_failed: 'aiErrDetectFetchFailed',
    theme_detect_no_evidence: 'aiErrDetectNoEvidence',
    result_encode_failed: 'aiErrResultEncodeFailed',
    daily_spend_limit_reached: 'aiErrDailySpendLimit',
    theme_ai_disabled: 'aiDisabled',
    timeout: 'aiErrNetwork',
    server_error: 'aiErrNetwork',
    connection_failed: 'aiErrNetwork',
    internal_error: 'aiErrInternal',
  }

  /** 只承载"后面跟着逐条原因"的前缀段（`theme_post_process: a; b`），本身不单独成句。 */
  const AI_ERROR_PREFIXES = ['theme_post_process', 'theme_image_failed']

  /**
   * 失败原因文案：`theme_post_process: gen_bad_response; theme_dir_invalid: ai7` 这种逐条原因
   * 逐段映射，未识别的段落原样保留（联调时可读），识别不出任何一段时回落到通用「任务失败」。
   */
  function aiErrorText(raw: string): string {
    const text = String(raw || '').trim()
    if (text === '') return t(`${AI_I18N_BASE}taskFailed`)

    const parts: string[] = []
    for (const segment of text.split(';')) {
      const seg = segment.trim()
      if (seg === '') continue
      const colon = seg.indexOf(':')
      const code = (colon === -1 ? seg : seg.slice(0, colon)).trim()
      const detail = colon === -1 ? '' : seg.slice(colon + 1).trim()

      if (AI_ERROR_PREFIXES.includes(code)) continue
      const key = AI_ERROR_KEYS[code]
      if (!key) {
        parts.push(seg)
        continue
      }
      const mapped = t(`${AI_I18N_BASE}${key}`)
      parts.push(detail === '' ? mapped : `${mapped}(${detail})`)
    }

    return parts.length ? parts.join('; ') : t(`${AI_I18N_BASE}taskFailed`)
  }

  defineOptions({ name: 'ThemeDesignOverviewAiCard' })

  defineProps<{
    theme: string
    presetId?: string
  }>()

  const emit = defineEmits<{ created: [dir: string] }>()

  const router = useRouter()
  const route = useRoute()

  type AiMode = 'text' | 'image' | 'url'

  const modes = computed<{ id: AiMode; label: string }[]>(() => [
    { id: 'text', label: t('views.theme_design.design.components.overviewAiCard.desc') },
    { id: 'image', label: t('views.theme_design.design.components.overviewAiCard.kbf7b3e') },
    { id: 'url', label: t('views.theme_design.design.components.overviewAiCard.url') },
  ])

  const aiMode = ref<AiMode>('text')
  const spec = ref('')
  const mdFileText = ref('')
  const mdFileName = ref('')
  const newName = ref('')
  const newDir = ref('')
  const referenceUrl = ref('')

  const imageBase64 = ref('')
  const imageMime = ref('')
  const imagePreview = ref('')
  const imageName = ref('')
  const pasteHover = ref(false)
  const generating = ref(false)
  const detecting = ref(false)
  const applying = ref(false)
  const statusText = ref('')
  const statusError = ref(false)

  const result = ref<TdAiGenerateResponse | null>(null)
  const resultVisible = computed(() => !!result.value)
  const previewOpenUrl = computed(() => {
    const rel = result.value?.preview
    return rel ? absolutePreviewUrl(rel) : ''
  })

  const detectedVisible = ref(false)
  const detectedMode = ref<AiMode>('image')
  const detectedColors = reactive<Record<string, string>>({})
  const detectedFont = ref('')
  const detectedSize = ref(16)
  const detectedNotes = ref<string[]>([])

  const colorKeys = TD_COLOR_KEYS
  const fontOptions = computed(() =>
    TD_AI_FONTS.map((f) => ({ value: f.value, label: t(`views.theme_design.design.aiFonts.${f.labelKey}`) })),
  )

  const appliedChips = computed(() => {
    const ap = result.value?.applied
    if (!ap) return []
    const chips: string[] = []
    if (ap.colors) chips.push(t('views.theme_design.design.components.overviewAiCard.appliedColors', { n: ap.colors }))
    if (ap.font) chips.push(t('views.theme_design.design.components.overviewAiCard.k0e3896'))
    if (ap.font_size) chips.push(t('views.theme_design.design.components.overviewAiCard.appliedFontSize', { n: ap.font_size }))
    if (ap.sections) chips.push(t('views.theme_design.design.components.overviewAiCard.appliedSections', { n: ap.sections }))
    if (ap.blocks) chips.push(t('views.theme_design.design.components.overviewAiCard.appliedBlocks', { n: ap.blocks }))
    if (ap.nav) chips.push(t('views.theme_design.design.components.overviewAiCard.appliedNav', { n: ap.nav }))
    return chips
  })

  function setMode(mode: AiMode) {
    aiMode.value = mode
    detectedVisible.value = false
    result.value = null
    setStatus('')
  }

  function setStatus(msg: string, err = false) {
    statusText.value = msg
    statusError.value = err
  }

  function onPickMd(ev: Event) {
    const input = ev.target as HTMLInputElement
    const f = input.files?.[0]
    if (!f) {
      mdFileText.value = ''
      mdFileName.value = ''
      return
    }
    mdFileName.value = f.name
    const r = new FileReader()
    r.onload = () => {
      mdFileText.value = String(r.result || '').slice(0, 12000)
    }
    r.readAsText(f)
  }

  async function onPickImage(ev: Event) {
    const f = (ev.target as HTMLInputElement).files?.[0]
    if (f) await applyImageFile(f)
  }

  async function onDropImage(ev: DragEvent) {
    pasteHover.value = false
    const img = imageFromDataTransfer(ev.dataTransfer)
    if (img) await applyImageFile(img)
  }

  async function applyImageFile(f: File | Blob) {
    imageBase64.value = ''
    imageMime.value = ''
    imagePreview.value = ''
    imageName.value = ''
    const processed = await processAiImageFile(f)
    if (!processed) {
      message.warning(t('views.theme_design.design.components.overviewAiCard.kb8c953'))
      return
    }
    imageBase64.value = processed.base64
    imageMime.value = processed.mime
    imagePreview.value = processed.previewUrl
    imageName.value = processed.name
  }

  function onDocumentPaste(ev: ClipboardEvent) {
    if (aiMode.value !== 'image') return
    const img = imageFromDataTransfer(ev.clipboardData)
    if (img) {
      ev.preventDefault()
      applyImageFile(img)
    }
  }

  onMounted(() => document.addEventListener('paste', onDocumentPaste))
  onBeforeUnmount(() => document.removeEventListener('paste', onDocumentPaste))

  function buildSpec(): string {
    let s = spec.value.trim()
    if (mdFileText.value) s = (s ? `${s}\n\n` : '') + mdFileText.value
    return s
  }

  /**
   * 主题 AI 路径 A 接线：
   * - `detect`（文本/截图 base64/网址，入队）与 `generate-design`（入队）都要轮询
   *   `GET /admin/theme-ai/tasks/{id}` 到终态才拿得到结果；
   * - `generate-apply` 是**同步**的（不调 AI，把审阅后的识别结果落成主题）；
   * - 入口按 `theme_ai.enabled` 门控（拿不到配置按关闭处理）；任务进行中禁止重复提交。
   */
  const themeAiEnabled = ref(false)
  let pollTimer: ReturnType<typeof setTimeout> | null = null

  onMounted(async () => {
    try {
      /* helper 返回 `{title, config: {theme_ai: {...}}, meta}`，布尔在 UI 侧是 '0'/'1' 字符串 */
      const res = (await fetchThemeAiConfigForUi()) as unknown as {
        config?: { theme_ai?: { enabled?: unknown } }
      }
      const enabled = res?.config?.theme_ai?.enabled
      themeAiEnabled.value = enabled === '1' || enabled === true
    } catch {
      /* 拿不到配置按未启用处理（按钮禁用并给提示），后端仍会校验 */
    }
  })

  const busy = computed(() => generating.value || detecting.value || applying.value)

  /**
   * 轮询代次：`stopPoll()` 递增。离页或重新发起时，**已在途**的那次 `tasks/{id}` 请求返回后
   * 会看到代次已变而直接退出，不再续排下一次 `setTimeout`（否则 `stopPoll()` 清不到尚未
   * 设置的那个定时器，轮询会一直跑到终态或 100 次上限）。
   */
  let pollEpoch = 0

  function stopPoll() {
    pollEpoch++
    if (pollTimer) {
      clearTimeout(pollTimer)
      pollTimer = null
    }
  }
  onBeforeUnmount(stopPoll)

  /**
   * 轮询主题 AI 任务到终态（3 秒一次，上限 5 分钟）；返回结果对象，失败直接抛出可读原因。
   * 轮询被 `stopPoll()` 作废（离页或重新发起）时 resolve `null`，调用方据此静默退出。
   */
  function pollTask(taskId: number): Promise<Record<string, unknown> | null> {
    const epoch = pollEpoch
    return new Promise((resolve, reject) => {
      let attempt = 0
      const tick = async () => {
        if (epoch !== pollEpoch) {
          resolve(null)
          return
        }
        if (attempt++ >= 100) {
          reject(new Error(t('views.theme_design.design.components.overviewAiCard.taskTimeout')))
          return
        }
        try {
          const task = (await adminThemeAiTask(taskId)) as unknown as {
            state: string
            result?: Record<string, unknown> | null
            error?: string | null
          }
          if (epoch !== pollEpoch) {
            resolve(null)
            return
          }
          if (task.state === 'done') {
            resolve((task.result || {}) as Record<string, unknown>)
            return
          }
          if (task.state === 'failed') {
            reject(new Error(aiErrorText(String(task.error || ''))))
            return
          }
          setStatus(t('views.theme_design.design.components.overviewAiCard.taskRunning'))
          pollTimer = setTimeout(tick, 3000)
        } catch (e) {
          reject(e instanceof Error ? e : new Error(String(e)))
        }
      }
      tick()
    })
  }

  function errText(e: unknown): string {
    if (e instanceof ApiError) return e.message
    const msg = e instanceof Error ? e.message : ''
    if (msg === 'theme_ai_disabled_gate') return t('views.theme_design.design.components.overviewAiCard.aiDisabled')
    return msg || t('views.common.operateFailed')
  }

  /** 生成设计：`generate-design`（入队）→ 轮询 → 结果填充 `result`（applied/coverage/new_theme…） */
  async function runGenerate() {
    if (!themeAiEnabled.value) {
      message.warning(t('views.theme_design.design.components.overviewAiCard.aiDisabled'))
      return
    }
    const text = buildSpec()
    if (!text) {
      message.warning(t('views.theme_design.design.components.overviewAiCard.kaa7e20'))
      return
    }
    if (busy.value) return
    stopPoll()
    generating.value = true
    result.value = null
    setStatus(t('views.theme_design.design.components.overviewAiCard.taskQueued'))
    try {
      const payload: ThemeAiGenerateDesignRequest = {
        spec: text,
        new_name: newName.value.trim() || undefined,
        new_dir: newDir.value.trim() || undefined,
      }
      const created = (await adminThemeAiGenerateDesign(payload)) as unknown as { task_id?: number }
      if (!created?.task_id) throw new Error(t('views.common.operateFailed'))
      const res = await pollTask(created.task_id)
      if (res === null) return
      result.value = {
        code: 0,
        msg: '',
        applied: (res.applied || undefined) as TdAiGenerateResponse['applied'],
        coverage: (res.coverage || undefined) as TdAiGenerateResponse['coverage'],
        new_theme: res.new_theme ? String(res.new_theme) : undefined,
        new_created: res.new_created === true,
        preview: res.preview ? String(res.preview) : undefined,
      }
      setStatus('')
      message.success(t('views.theme_design.design.components.overviewAiCard.generateDone'))
    } catch (e) {
      setStatus(errText(e), true)
    } finally {
      generating.value = false
    }
  }

  /** 识别：`detect`（入队）→ 轮询 → 结果填进可编辑的识别区（8 色 + 字体 + 字号 + 说明） */
  async function runDetect() {
    if (!themeAiEnabled.value) {
      message.warning(t('views.theme_design.design.components.overviewAiCard.aiDisabled'))
      return
    }
    if (aiMode.value === 'image' && !imageBase64.value) {
      message.warning(t('views.theme_design.design.components.overviewAiCard.kbc8d9d'))
      return
    }
    if (aiMode.value === 'url' && !referenceUrl.value.trim()) {
      message.warning(t('views.theme_design.design.components.overviewAiCard.kbc8d9d'))
      return
    }
    if (busy.value) return
    stopPoll()
    detecting.value = true
    result.value = null
    detectedVisible.value = false
    setStatus(t('views.theme_design.design.components.overviewAiCard.taskQueued'))
    try {
      const body: ThemeAiDetectRequest = { mode: aiMode.value }
      if (aiMode.value === 'image') {
        body.image_type = detectImageType(imageMime.value)
        body.image_data = imageBase64.value
      } else if (aiMode.value === 'url') {
        body.url = referenceUrl.value.trim()
      } else {
        body.spec = buildSpec()
      }
      const created = (await adminThemeAiDetect(body)) as unknown as { task_id?: number }
      if (!created?.task_id) throw new Error(t('views.common.operateFailed'))
      const res = await pollTask(created.task_id)
      if (res === null) return
      const d = (res.detected || {}) as {
        colors?: Record<string, string>
        font_family?: string
        font_size?: number
        is_dark?: boolean
        theme_name?: string
        notes?: string[]
      }
      TD_COLOR_KEYS.forEach((k) => {
        detectedColors[k] = String(d.colors?.[k] || '#000000')
      })
      detectedFont.value = String(d.font_family || '')
      detectedSize.value = Number(d.font_size) || 16
      detectedNotes.value = Array.isArray(d.notes) ? d.notes.map((n) => String(n)) : []
      if (d.theme_name && !newName.value.trim()) newName.value = String(d.theme_name)
      detectedMode.value = aiMode.value
      detectedVisible.value = true
      setStatus('')
      message.success(t('views.theme_design.design.components.overviewAiCard.detectDone'))
    } catch (e) {
      setStatus(errText(e), true)
    } finally {
      detecting.value = false
    }
  }

  /** 应用识别结果：`generate-apply` 同步返回（不调 AI） */
  async function runApplyDetected() {
    if (!themeAiEnabled.value) {
      message.warning(t('views.theme_design.design.components.overviewAiCard.aiDisabled'))
      return
    }
    if (busy.value) return
    applying.value = true
    try {
      const colors: ThemeAiApplyRequestColors = {}
      TD_COLOR_KEYS.forEach((k) => {
        const v = String(detectedColors[k] || '').trim()
        if (v) colors[k] = v
      })
      const res = (await adminThemeAiGenerateApply({
        colors,
        font_family: detectedFont.value.trim() || undefined,
        font_size: detectedSize.value || undefined,
        new_name: newName.value.trim() || undefined,
        new_dir: newDir.value.trim() || undefined,
      })) as unknown as {
        applied?: TdAiGenerateResponse['applied']
        new_theme?: string
        new_created?: boolean
        preview?: string
      }
      result.value = {
        code: 0,
        msg: '',
        applied: res?.applied,
        new_theme: res?.new_theme,
        new_created: res?.new_created === true,
        preview: res?.preview,
      }
      detectedVisible.value = false
      setStatus('')
      message.success(t('views.theme_design.design.components.overviewAiCard.applyDone'))
    } catch (e) {
      setStatus(errText(e), true)
    } finally {
      applying.value = false
    }
  }

  function covClass(st: string) {
    if (st === 'implemented') return 'ok'
    if (st === 'skipped') return 'skip'
    return 'partial'
  }

  function covLabel(st: string) {
    if (st === 'implemented') return t('views.theme_design.design.components.overviewAiCard.k8368c7')
    if (st === 'skipped') return t('views.theme_design.design.components.overviewAiCard.kbda02d')
    return t('views.theme_design.design.components.overviewAiCard.k452744')
  }

  function openInDesigner() {
    const dir = result.value?.new_theme
    if (!dir) return
    emit('created', dir)
    router.push({
      path: route.path,
      query: { ...route.query, theme: dir },
    })
  }
</script>
