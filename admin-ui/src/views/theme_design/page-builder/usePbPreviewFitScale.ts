import { nextTick, onBeforeUnmount, onMounted, ref, watch, type Ref } from 'vue'

/** 与 v10 `page-builder.js` `PREVIEW_WIDTH_*` 一致 */
const PREVIEW_WIDTH_DESKTOP_MIN = 1200
const PREVIEW_WIDTH_MOBILE = 390

export type PbPreviewViewport = 'desktop' | 'mobile'

/**
 * 预览 iframe 逻辑宽度固定、视觉等比缩小，避免中间栏过窄触发前台断点。
 * 对齐 mac10 `fitPreviewScale()`。
 */
export function usePbPreviewFitScale(
  scalerRef: Ref<HTMLElement | null>,
  frameRef: Ref<HTMLElement | null>,
  iframeRef: Ref<HTMLIFrameElement | null>,
  viewport: Ref<PbPreviewViewport | undefined>,
) {
  let resizeObserver: ResizeObserver | null = null
  let retryTimer: ReturnType<typeof setTimeout> | null = null
  let retries = 0

  const appliedScale = ref(1)

  function fitPreviewScale() {
    const scaler = scalerRef.value
    const frame = frameRef.value
    const iframe = iframeRef.value
    if (!scaler || !frame || !iframe) return

    const availW = scaler.clientWidth
    const availH = scaler.clientHeight
    if (availW <= 0 || availH <= 0) return

    const isMobile = viewport.value === 'mobile'
    let logicalW = isMobile
      ? PREVIEW_WIDTH_MOBILE
      : availW >= PREVIEW_WIDTH_DESKTOP_MIN
        ? Math.round(availW)
        : PREVIEW_WIDTH_DESKTOP_MIN

    let scale = availW / logicalW
    if (scale > 1) scale = 1

    const iframeH = Math.max(1, Math.round(availH / scale))
    const visualW = Math.round(logicalW * scale)
    const offsetX = Math.max(0, Math.round((availW - visualW) / 2))

    appliedScale.value = scale

    frame.style.position = 'absolute'
    frame.style.top = '0'
    frame.style.left = `${offsetX}px`
    frame.style.right = 'auto'
    frame.style.bottom = 'auto'
    frame.style.width = `${logicalW}px`
    frame.style.height = `${iframeH}px`
    frame.style.transform = scale === 1 ? 'none' : `scale(${scale})`
    frame.style.transformOrigin = 'top left'
    frame.style.margin = '0'

    iframe.style.width = `${logicalW}px`
    iframe.style.height = `${iframeH}px`
  }

  function scheduleFitPreviewScale() {
    if (retryTimer) clearTimeout(retryTimer)
    retryTimer = setTimeout(() => {
      retryTimer = null
      fitPreviewScale()
      const scaler = scalerRef.value
      if (
        scaler &&
        (scaler.clientWidth <= 0 || scaler.clientHeight <= 0) &&
        retries < 24
      ) {
        retries += 1
        scheduleFitPreviewScale()
      } else {
        retries = 0
      }
    }, 60)
  }

  function ensureResizeObserver() {
    if (resizeObserver || typeof ResizeObserver === 'undefined') return
    const scaler = scalerRef.value
    if (!scaler) return
    resizeObserver = new ResizeObserver(() => scheduleFitPreviewScale())
    resizeObserver.observe(scaler)
  }

  onMounted(() => {
    void nextTick(() => {
      scheduleFitPreviewScale()
      ensureResizeObserver()
    })
    window.addEventListener('resize', scheduleFitPreviewScale)
  })

  onBeforeUnmount(() => {
    if (retryTimer) clearTimeout(retryTimer)
    resizeObserver?.disconnect()
    resizeObserver = null
    window.removeEventListener('resize', scheduleFitPreviewScale)
  })

  watch(viewport, () => scheduleFitPreviewScale())

  return { scheduleFitPreviewScale, appliedScale }
}
