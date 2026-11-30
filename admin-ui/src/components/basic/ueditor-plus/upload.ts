/**
 * 编辑器正文上传。
 *
 * - 上传：UEditorPlus 的 `uploadServiceUpload` 钩子调 `POST /admin/uploads`，图片/涂鸦/Word 图片 `type=image`，附件 `type=attachment`，
 *   视频/音频 `type=media`；插入正文用响应里后端算好的公开地址 `url`。扩展名与大小以 `GET /admin/uploads/limits` 为准（读不到时用出厂值），
 *   服务端仍是唯一权威判定，失败把后端文案交给编辑器显示。
 * - 远程图片：编辑器自带的 catchremoteimage 走 UEditor 服务端协议（不带 Bearer、不认 v11 信封），所以关掉它，粘贴后自己逐个调
 *   `POST /admin/uploads/fetch-remote`，成功换成本站地址，失败保留原地址。
 */
import { message } from 'ant-design-vue'
import { fetchRemoteAnnex, fetchUploadConfig, uploadFile, type UploadConfig, type UploadType } from '@/api/upload'
import type { UeditorInstance } from './props'

/** 读不到上传配置（例如没有 `config.read` 权限）时的回退：ConfigService 出厂值 */
const FALLBACK = {
  image_exts: ['jpg', 'jpeg', 'png', 'gif', 'webp'],
  image_max_size: 5 * 1024 * 1024,
  attachment_exts: ['doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'pdf', 'wps', 'txt', 'rar', 'zip', 'torrent'],
  attachment_max_size: 20 * 1024 * 1024,
  media_exts: ['rm', 'rmvb', 'avi', 'mkv', 'mp4', 'mp3'],
  media_max_size: 100 * 1024 * 1024,
}

let configPromise: Promise<UploadConfig | null> | null = null

/** 同一页面多个编辑器共用一次请求 */
export function loadEditorUploadConfig(): Promise<UploadConfig | null> {
  configPromise ??= fetchUploadConfig().catch(() => null)
  return configPromise
}

type UploadCallbacks = {
  success: (res: Record<string, unknown>) => void
  error: (message: string) => void
  progress?: (percent: number) => void
}

type BlobLike = Blob & { name?: string }

function isBlobLike(value: unknown): value is BlobLike {
  // 对话框在 iframe 里，传进来的 File 属于另一个 realm，`instanceof File` 恒为 false，按形状判断
  const v = value as { size?: unknown; slice?: unknown } | null
  return !!v && typeof v.size === 'number' && typeof v.slice === 'function'
}

/** 编辑器各入口传来的文件形态不一：原生 File、涂鸦的 Blob、WebUploader 的分块对象 */
function toFile(input: unknown, fallbackName: string): File | null {
  const block = input as {
    name?: unknown
    source?: { source?: unknown }
    file?: { name?: unknown; source?: { source?: unknown } }
    blob?: { source?: unknown }
  } | null
  const raw = isBlobLike(input) ? input : (block?.file?.source?.source ?? block?.source?.source ?? block?.blob?.source)
  if (!isBlobLike(raw)) return null
  const name = String(raw.name || block?.file?.name || block?.name || fallbackName)
  return new File([raw], name, { type: raw.type || '' })
}

const dotted = (exts: readonly string[]) => exts.map((ext) => `.${ext}`)

/** 本站公开地址的 origin：抓取成功或上传成功后记下来，再粘贴本站图片时不重复抓 */
const localOrigins = new Set<string>([window.location.origin])

function rememberOrigin(url: string) {
  try {
    localOrigins.add(new URL(url, window.location.href).origin)
  } catch {
    /* 非法地址不记 */
  }
}

/** 编辑器配置里与上传相关的部分（关掉了服务端配置拉取，各入口要的动作名、白名单、大小都在这里给） */
export function editorUploadOptions(config: UploadConfig | null, failText: string): Record<string, unknown> {
  const imageExts = config?.image_exts.length ? config.image_exts : FALLBACK.image_exts
  const imageMax = config?.image_max_size || FALLBACK.image_max_size
  const fileExts = config?.attachment_exts.length ? config.attachment_exts : FALLBACK.attachment_exts
  const fileMax = config?.attachment_max_size || FALLBACK.attachment_max_size
  const mediaExts = config?.media_exts.length ? config.media_exts : FALLBACK.media_exts
  const mediaMax = config?.media_max_size || FALLBACK.media_max_size

  const upload = (type: string, input: unknown, callbacks: UploadCallbacks, option?: { from?: string }) => {
    const uploadType: UploadType = type === 'image' ? 'image' : type === 'video' || type === 'audio' ? 'media' : 'attachment'
    // 工具栏「单图上传」的失败由编辑器自己经 tipError 弹出；对话框里只在文件条目上显示通用的「上传失败」，后端文案另外弹一次
    const fail = (text: string) => {
      if (option?.from !== 'upload') message.error(text)
      callbacks.error(text)
    }
    const file = toFile(input, uploadType === 'image' ? 'image.png' : 'file')
    if (!file) {
      fail(failText)
      return
    }
    uploadFile(file, { type: uploadType })
      .then((annex) => {
        if (!annex.url) {
          fail(failText)
          return
        }
        rememberOrigin(annex.url)
        callbacks.success({ state: 'SUCCESS', url: annex.url, title: annex.original_name, original: annex.original_name })
      })
      .catch((err: unknown) => fail(err instanceof Error && err.message ? err.message : failText))
  }

  return {
    uploadServiceEnable: true,
    uploadServiceUpload: upload,
    imageActionName: 'uploadimage',
    imageFieldName: 'file',
    imageAllowFiles: dotted(imageExts),
    imageMaxSize: imageMax,
    imageUrlPrefix: '',
    imageCompressEnable: false,
    imageConfig: { disableUpload: false, disableOnline: true },
    scrawlActionName: 'uploadscrawl',
    scrawlFieldName: 'file',
    scrawlUrlPrefix: '',
    fileActionName: 'uploadfile',
    fileFieldName: 'file',
    fileAllowFiles: dotted(fileExts),
    fileMaxSize: fileMax,
    fileUrlPrefix: '',
    videoActionName: 'uploadvideo',
    videoFieldName: 'file',
    videoAllowFiles: dotted(mediaExts),
    videoMaxSize: mediaMax,
    videoUrlPrefix: '',
    videoConfig: { disableUpload: false },
    audioActionName: 'uploadaudio',
    audioFieldName: 'file',
    audioAllowFiles: dotted(mediaExts),
    audioMaxSize: mediaMax,
    audioUrlPrefix: '',
    audioConfig: { disableUpload: false },
    catchRemoteImageEnable: false,
  }
}

const caught = new WeakSet<HTMLImageElement>()

function isRemote(src: string): boolean {
  if (!/^https?:\/\//i.test(src)) return false
  try {
    return !localOrigins.has(new URL(src).origin)
  } catch {
    return false
  }
}

/** 粘贴后把正文里的外链图片抓回本站（v10 `catchRemoteImageEnable`） */
export function catchRemoteImages(editor: UeditorInstance) {
  const images = Array.from(editor.body?.querySelectorAll('img') ?? [])
  for (const img of images) {
    const src = img.getAttribute('_src') || img.getAttribute('src') || ''
    if (caught.has(img) || !isRemote(src)) continue
    caught.add(img)
    fetchRemoteAnnex(src)
      .then((annex) => {
        if (!annex.url) return
        rememberOrigin(annex.url)
        img.setAttribute('src', annex.url)
        img.setAttribute('_src', annex.url)
        editor.fireEvent?.('contentchange')
      })
      .catch(() => {
        /* 抓不回来保留原地址（同 v10 抓取失败不改正文） */
      })
  }
}
