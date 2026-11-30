<script setup lang="ts">
  import { computed, onActivated, onBeforeUnmount, onDeactivated, ref, watch } from 'vue'
  import { message } from 'ant-design-vue'
  import { VueUeditorWrap } from 'vue-ueditor-wrap'
  import type { UploadConfig } from '@/api/upload'
  import { useI18n } from '@/hooks/useI18n'
  import {
    installUeditorAiBridge,
    ueditorAiDriverRequest,
  } from '@/api/editorAssist'
  import { useLocaleStoreWithOut } from '@/store/modules/locale'
  import { nextEditorId, ueditorPlusHomeUrl } from './config'
  import { prepareUeditorI18n, ueditorLangFor } from './lang'
  import { ueditorPlusProps, type UeditorInstance } from './props'
  import { catchRemoteImages, editorUploadOptions, loadEditorUploadConfig } from './upload'
  import { ensureUeditorScripts, ueditorScriptsReady } from './loader'
  import { disposeUeditorInstance, readEditorHtml } from './teardown'

  defineOptions({ name: 'UeditorPlusEditor' })

  const props = defineProps(ueditorPlusProps)

  const emit = defineEmits<{
    'update:modelValue': [string]
  }>()

  const { t } = useI18n()

  const editorId = nextEditorId()
  const homeUrl = ueditorPlusHomeUrl()
  /** 界面语言只在实例化时读一次：后台切换语言后，下次挂载的编辑器才用新语言 */
  const editorLang = ueditorLangFor(useLocaleStoreWithOut().getLocale)
  const placeholderStyleId = 'ueditor-plus-placeholder-style'
  const EDITOR_ASSIST_URL = '/admin/ai/editor-assist'

  let instance: UeditorInstance | null = null

  installUeditorAiBridge()

  /** 编辑器配置只在实例化时读一次，所以先拿到上传配置（扩展名白名单、大小上限）再挂编辑器 */
  const uploadConfig = ref<UploadConfig | null>(null)
  const uploadReady = ref(false)

  /** 卸载 / 失活后为 false：上传配置或脚本晚到时不再挂编辑器（否则挂到已离开的页面上） */
  let alive = true

  function bootstrapEditor() {
    alive = true
    // 预加载失败（脚本 404 等）不拦：照旧挂 wrap，由它自己再加载并报资源错误
    const scripts = ensureUeditorScripts(homeUrl).catch(() => undefined)
    void Promise.all([loadEditorUploadConfig(), scripts]).then(([config]) => {
      if (!alive) return
      uploadConfig.value = config
      prepareUeditorI18n(window.UE, editorLang)
      uploadReady.value = true
    })
  }

  bootstrapEditor()

  /**
   * UEditor 实例化/写内容时会 focus() 自己，浏览器把焦点滚进视野导致容器跳顶。
   * 不用 overflow:hidden —— 它会让滚动条消失引发横向回流（表单晃一下）；
   * 改为捕获阶段监听 scroll，把位置顶回挂载前的值，滚动条占位不变。
   */
  type ScrollLock = { el: HTMLElement; top: number; onScroll: () => void }

  let scrollLock: ScrollLock | null = null

  holdScrollLock()

  /** 对外只进出 HTML 字符串 */
  const html = computed({
    get: () => props.modelValue || '',
    set: (value: string) => emit('update:modelValue', value),
  })

  /** 高度只取数字（支持 360 / '360' / '360px'），取不到时回落到 320 */
  const frameHeight = computed(() => {
    const raw = props.height
    const value = typeof raw === 'number' ? raw : Number.parseInt(`${raw}`, 10)
    return Number.isFinite(value) && value > 0 ? value : 320
  })

  /** 默认开启；显式 `ai.enabled === false` 才收起工具栏 AI 入口 */
  const aiEnabled = computed(() => props.ai?.enabled !== false)

  /**
   * 非流式代理：dialogs/ai 经 `driverRequest` 调 `/admin/ai/editor-assist`（Bearer）。
   * 勿把 proxyUrl 塞进 OpenAi streaming driver，否则会按 SSE 解析 JSON 信封失败。
   */
  const aiOptions = computed(() => {
    if (!aiEnabled.value) {
      return {}
    }
    return {
      ai: {
        driver: 'ProxyOnly',
        driverConfig: { url: EDITOR_ASSIST_URL, key: '', model: '' },
        driverRequest: ueditorAiDriverRequest,
      },
      aiProxyUrl: EDITOR_ASSIST_URL,
    }
  })

  /**
   * 不从服务端拉 UEditor 配置（v11 没有 UEditor 协议的服务端），上传各入口的动作名、白名单、大小由 `editorUploadOptions()` 给，
   * 上传走 `uploadServiceUpload` 调 `POST /admin/uploads`。
   */
  const editorConfig = computed(() => {
    const hiddenShows = aiEnabled.value ? {} : { ai: false }
    return {
      UEDITOR_HOME_URL: homeUrl,
      UEDITOR_CORS_URL: homeUrl,
      loadConfigFromServer: false,
      lang: editorLang,
      ...editorUploadOptions(uploadConfig.value, t('components.panels.macImageUpload.uploadFailed')),
      tipError: (msg: string) => message.error(msg),
      initialFrameHeight: frameHeight.value,
      minFrameHeight: frameHeight.value,
      autoHeightEnabled: false,
      toolbarShows: hiddenShows,
      shortcutMenuShows: hiddenShows,
      ...aiOptions.value,
    }
  })

  /** 正文为空时显示占位文案：编辑器不带占位能力，把样式注入到编辑区文档里 */
  function syncPlaceholder(editor: UeditorInstance) {
    if (!props.placeholder || !editor.body) {
      return
    }
    const doc = editor.document
    if (doc && !doc.getElementById(placeholderStyleId)) {
      const style = doc.createElement('style')
      style.id = placeholderStyleId
      style.textContent =
        'body.ue-empty::before{content:attr(data-placeholder);position:absolute;top:4px;left:8px;color:#bfbfbf;pointer-events:none}'
      doc.head.appendChild(style)
      editor.body.dataset.placeholder = props.placeholder
    }
    const empty = !editor.body.textContent?.trim() && !editor.body.querySelector('img,video,table')
    editor.body.classList.toggle('ue-empty', empty)
  }

  function holdScrollLock() {
    if (scrollLock) return
    const el = document.querySelector<HTMLElement>('.mac-page-shell__body')
    if (!el) return
    const lock: ScrollLock = {
      el,
      top: el.scrollTop,
      onScroll: () => {
        el.scrollTop = lock.top
      },
    }
    el.addEventListener('scroll', lock.onScroll, true)
    scrollLock = lock
  }

  function releaseScrollLock() {
    if (!scrollLock) return
    scrollLock.el.removeEventListener('scroll', scrollLock.onScroll, true)
    scrollLock.el.scrollTop = scrollLock.top
    scrollLock = null
  }

  function onReady(editor: UeditorInstance) {
    instance = editor
    // 不从服务端拉配置时编辑器永远等不到 serverConfigLoaded，单图上传按钮（simpleupload）挂在这个事件上才会初始化；
    // 上传相关配置已经在 editorConfig 里给齐，这里补发一次
    editor._serverConfigLoaded = true
    editor.fireEvent?.('serverConfigLoaded')
    // v10 `catchRemoteImageEnable`：粘贴的外链图片转存到本站
    editor.addListener('afterpaste', () => catchRemoteImages(editor))
    syncPlaceholder(editor)
    releaseScrollLock()
    // 对齐 v10：把 driverRequest 钉到实例 options，对话框跨 iframe 也能发现
    if (aiEnabled.value) {
      const ed = editor as UeditorInstance & {
        options?: {
          ai?: Record<string, unknown>
          aiProxyUrl?: string
        }
      }
      ed.options = ed.options || {}
      ed.options.aiProxyUrl = EDITOR_ASSIST_URL
      ed.options.ai = {
        ...(ed.options.ai || {}),
        driver: 'ProxyOnly',
        driverRequest: ueditorAiDriverRequest,
      }
      installUeditorAiBridge()
    }
  }

  watch(
    () => props.modelValue,
    () => {
      if (instance) {
        syncPlaceholder(instance)
      }
    },
  )

  function teardownEditor() {
    alive = false
    const editor = instance
    if (!editor && !uploadReady.value) {
      releaseScrollLock()
      return
    }
    const finalContent = readEditorHtml(editor)
    if (finalContent !== null && finalContent !== html.value) {
      html.value = finalContent
    }
    disposeUeditorInstance(editorId, editor)
    instance = null
    uploadReady.value = false
    releaseScrollLock()
  }

  /** keep-alive 切页：须在 deactivated 销毁，否则 iframe 仍跑布局逻辑报 offsetWidth/parentNode */
  onDeactivated(teardownEditor)

  onBeforeUnmount(teardownEditor)

  onActivated(() => {
    holdScrollLock()
    bootstrapEditor()
  })
</script>

<template>
  <div class="mac-ueditor-plus">
    <VueUeditorWrap
      v-if="uploadReady"
      v-model="html"
      :editor-id="editorId"
      :config="editorConfig"
      :editor-dependencies="['ueditor.config.js', 'ueditor.all.js']"
      :editor-dependencies-checker="ueditorScriptsReady"
      :destroy="false"
      @ready="onReady"
    />
  </div>
</template>

<style scoped>
  .mac-ueditor-plus {
    width: 100%;
  }

  /* UEditor 初始化时会把当时量到的容器宽固化成内联 width（如 1834px），
     容器随后变窄（手风琴展开动画中挂载、窗口缩放）就横向溢出——用 !important 钉回自适应 */
  .mac-ueditor-plus :deep(.edui-editor),
  .mac-ueditor-plus :deep(.edui-editor .edui-editor-iframeholder),
  .mac-ueditor-plus :deep(.edui-editor .edui-toolbar) {
    width: 100% !important;
  }
</style>
