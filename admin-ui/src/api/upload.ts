/**
 * 上传与附件台账（v11 `/admin/uploads`、`/admin/annexes`，阶段 13A/13B）。
 *
 * 几条影响调用方的口径：
 * - 扩展名白名单、大小上限、重编码质量全部来自 `GET /admin/uploads/limits`，
 *   调用方一律经由 `fetchUploadConfig()` 读取，不自己维护一份清单；
 * - `POST /admin/uploads` 与 `POST /admin/uploads/fetch-remote` 返回**同形状**
 *   的 `Annex`，两条路径可以共用同一段响应处理；
 * - `mid`/`rid` 必须同时给或同时不给，因此调用方用一个可选对象一次传入；
 * - `POST /admin/uploads/presign` 只在站长打开预签名开关后可用，且只对
 *   字幕/附件开放；签发结果不会在台账里登记任何行。
 */
import { http } from '@/adapters/http'
import { uploadPreviewUrlFor } from './uploadPreviewUrl'

/** 表单路径 → 可预览 URL */
/**
 * 附件/图片的公开访问 URL。
 *
 * 对象存储 key（如 `uploads/20260919/<sha256>.png`）本身不含域名，公开 base
 * 取决于部署：本地盘是 `/storage`，S3 是桶的公开地址（`FILESYSTEM_S3_URL`）。
 * base 优先 `GET /admin/uploads/limits` 的 `public_url_prefix`（与后端 `FILESYSTEM_S3_URL` 一致），
 * 否则用构建环境变量 `VITE_UPLOAD_URL_BASE`（默认 `/storage`）。绝对路径（http(s)://、data: 等）原样返回。
 */
let uploadPublicUrlPrefix: string | null = null

export function setUploadPublicUrlPrefix(prefix: string): void {
  const trimmed = (prefix || '').trim()
  uploadPublicUrlPrefix = trimmed !== '' ? trimmed.replace(/\/$/, '') : null
}

function uploadPreviewBase(): string {
  if (uploadPublicUrlPrefix) return uploadPublicUrlPrefix
  return (import.meta.env.VITE_UPLOAD_URL_BASE || '/storage').replace(/\/$/, '')
}

export function resolveUploadPreviewUrl(path: string): string {
  return uploadPreviewUrlFor(path, uploadPreviewBase(), window.location.protocol)
}

let uploadLimitsWarmup: Promise<void> | null = null

/** 拉取 limits 以同步 `public_url_prefix`（MacImageUpload 等首屏预览用）。 */
export function preloadUploadLimits(): Promise<void> {
  if (!uploadLimitsWarmup) {
    uploadLimitsWarmup = fetchUploadConfig().then(
      () => undefined,
      () => undefined,
    )
  }
  return uploadLimitsWarmup
}

/* ------------------------------------------------------------------ *
 * v11 类型
 * ------------------------------------------------------------------ */

/** 上传材料类型（`POST /admin/uploads` 的 `type`） */
export type UploadType = 'image' | 'video_cover' | 'subtitle' | 'attachment' | 'media'

/** `POST /admin/uploads` 带 `thumb=1` 时返回的缩略图 */
export type AnnexThumb = { path: string; file: string; url: string | null }

/** 引用来源，`mid`/`rid` 必须同时给或同时不给 */
export type AnnexRef = {
  mid?: number | null
  rid?: number | null
}

/**
 * 附件台账行（对象存储 key 即 `path`）。`url` 只有 `POST /admin/uploads` 与 `fetch-remote` 返回：
 * 后端按 `upload.mode` 与磁盘公开前缀算好的公开地址，编辑器插图直接用它；列表接口没有这个字段。
 */
export type Annex = {
  id: number
  disk: string
  path: string
  hash: string
  size: number
  mime: string
  ext: string
  original_name: string
  mid: number | null
  rid: number | null
  created_at: string
  url?: string | null
  /** 表单字段存库的值：上传驱动推送成功时是驱动地址的 `mac:` 形态，否则同 `path`；只有上传/抓取接口返回 */
  file?: string
  /** 上传驱动返回的远端地址 */
  remote_url?: string | null
  /** 请求带 `thumb` 时才有：按 `config.upload.thumb*` 生成的缩略图，开关关闭或生成失败时为空数组 */
  thumbs?: AnnexThumb[]
}

/** `GET /admin/uploads/limits` */
export type UploadConfig = {
  /** 对象存储公开读前缀（与上传 API 的 `url` 同源） */
  public_url_prefix?: string
  image_exts: string[]
  image_max_size: number
  video_cover_exts: string[]
  video_cover_max_size: number
  subtitle_exts: string[]
  subtitle_max_size: number
  attachment_exts: string[]
  attachment_max_size: number
  media_exts: string[]
  media_max_size: number
  presign_enabled: boolean
  presign_max_size: number
  retain_days: number
  image_quality: number
}

/** `POST /admin/uploads/presign` 的签发结果（不登记台账行） */
export type UploadPresignResult = {
  url: string
  method: 'PUT'
  key: string
  headers: Record<string, string>
  expires_in: number
}

export type UploadPresignPayload = {
  type: Extract<UploadType, 'subtitle' | 'attachment' | 'media'>
  filename: string
  content_type: string
  size: number
}

/* ------------------------------------------------------------------ *
 * v11 小工具（类型/单位转换只在这一层做）
 * ------------------------------------------------------------------ */

function toExtList(value: unknown): string[] {
  if (!Array.isArray(value)) return []
  return value
    .map((item) => String(item ?? '').trim().replace(/^\.+/, '').toLowerCase())
    .filter(Boolean)
}

function toInt(value: unknown): number {
  const n = Number(value)
  return Number.isFinite(n) ? Math.trunc(n) : 0
}

/** 扩展名清单 → `<input accept>` 取值（如 `.jpg,.png`） */
export function acceptOf(exts: readonly string[]): string {
  return (exts || [])
    .map((ext) => String(ext ?? '').trim().replace(/^\.+/, ''))
    .filter(Boolean)
    .map((ext) => `.${ext}`)
    .join(',')
}

/** 客户端大小预校验，仅减少一次无意义的往返；服务端仍会独立判定 */
export function isOverSize(file: { size?: number } | null | undefined, maxBytes: number): boolean {
  const max = toInt(maxBytes)
  if (max <= 0) return false
  return toInt(file?.size) > max
}

const SIZE_UNITS = ['B', 'KB', 'MB', 'GB', 'TB']

/** 字节数 → 展示用字符串 */
export function formatSize(bytes: number | string): string {
  const n = Number(bytes)
  if (!Number.isFinite(n) || n <= 0) return '0 B'
  let value = n
  let unit = 0
  while (value >= 1024 && unit < SIZE_UNITS.length - 1) {
    value /= 1024
    unit += 1
  }
  const text = unit === 0 ? String(Math.round(value)) : String(Math.round(value * 100) / 100)
  return `${text} ${SIZE_UNITS[unit]}`
}

function normalizeAnnex(raw: unknown): Annex {
  const row = (raw || {}) as Record<string, unknown>
  return {
    id: toInt(row.id),
    disk: String(row.disk ?? ''),
    path: String(row.path ?? ''),
    hash: String(row.hash ?? ''),
    size: toInt(row.size),
    mime: String(row.mime ?? ''),
    ext: String(row.ext ?? ''),
    original_name: String(row.original_name ?? ''),
    mid: row.mid == null ? null : toInt(row.mid),
    rid: row.rid == null ? null : toInt(row.rid),
    created_at: String(row.created_at ?? ''),
    url: typeof row.url === 'string' && row.url !== '' ? row.url : null,
    file: typeof row.file === 'string' && row.file !== '' ? row.file : String(row.path ?? ''),
    remote_url: typeof row.remote_url === 'string' && row.remote_url !== '' ? row.remote_url : null,
    ...(Array.isArray(row.thumbs)
      ? {
          thumbs: (row.thumbs as Record<string, unknown>[]).map((t) => ({
            path: String(t?.path ?? ''),
            file: typeof t?.file === 'string' && t.file !== '' ? t.file : String(t?.path ?? ''),
            url: typeof t?.url === 'string' && t.url !== '' ? t.url : null,
          })),
        }
      : {}),
  }
}

/* ------------------------------------------------------------------ *
 * v11 端点
 * ------------------------------------------------------------------ */

/** 当前生效的上传限制（扩展名白名单 / 大小上限 / 预签名开关） */
export async function fetchUploadConfig(): Promise<UploadConfig> {
  const raw = (await http.get<Record<string, unknown>>('/admin/uploads/limits')) as Record<string, unknown>
  const publicPrefix = String(raw?.public_url_prefix ?? '').trim()
  if (publicPrefix !== '') {
    setUploadPublicUrlPrefix(publicPrefix)
  }
  return {
    public_url_prefix: publicPrefix || uploadPreviewBase(),
    image_exts: toExtList(raw?.image_exts),
    image_max_size: toInt(raw?.image_max_size),
    video_cover_exts: toExtList(raw?.video_cover_exts),
    video_cover_max_size: toInt(raw?.video_cover_max_size),
    subtitle_exts: toExtList(raw?.subtitle_exts),
    subtitle_max_size: toInt(raw?.subtitle_max_size),
    attachment_exts: toExtList(raw?.attachment_exts),
    attachment_max_size: toInt(raw?.attachment_max_size),
    media_exts: toExtList(raw?.media_exts),
    media_max_size: toInt(raw?.media_max_size),
    presign_enabled: raw?.presign_enabled === true,
    presign_max_size: toInt(raw?.presign_max_size),
    retain_days: toInt(raw?.retain_days),
    image_quality: toInt(raw?.image_quality),
  }
}

/**
 * 服务端代传：`multipart/form-data`，同一内容第二次上传命中秒传去重，
 * 返回已存在的台账行。`mid`/`rid` 要么都给要么都不给。
 */
export async function uploadFile(
  file: File,
  options: { type: UploadType; thumb?: boolean } & AnnexRef,
): Promise<Annex> {
  const form = new FormData()
  form.append('file', file)
  form.append('type', options.type)
  // ：主图上传带 thumb=1（v10 编辑页 `{thumb:1, thumb_class:'upload-thumb'}`），服务端按配置生成缩略图
  if (options.thumb) form.append('thumb', '1')
  if (options.mid != null && options.rid != null) {
    form.append('mid', String(toInt(options.mid)))
    form.append('rid', String(toInt(options.rid)))
  }
  const raw = await http.post<unknown>('/admin/uploads', form)
  return normalizeAnnex(raw)
}

/** 预签名直传：只签字幕/附件，签发结果不登记台账行 */
export async function presignUpload(payload: UploadPresignPayload): Promise<UploadPresignResult> {
  const raw = (await http.post<Record<string, unknown>>('/admin/uploads/presign', {
    type: payload.type,
    filename: String(payload.filename ?? '').trim(),
    content_type: String(payload.content_type ?? '').trim(),
    size: toInt(payload.size),
  })) as Record<string, unknown>
  return {
    url: String(raw?.url ?? ''),
    method: 'PUT',
    key: String(raw?.key ?? ''),
    headers: (raw?.headers || {}) as Record<string, string>,
    expires_in: toInt(raw?.expires_in),
  }
}

/** 把远程图片抓回本站，返回与 `uploadFile()` 同形状的台账行 */
export async function fetchRemoteAnnex(url: string, ref: AnnexRef = {}): Promise<Annex> {
  const body: Record<string, string | number> = { url: String(url ?? '').trim() }
  if (ref.mid != null && ref.rid != null) {
    body.mid = toInt(ref.mid)
    body.rid = toInt(ref.rid)
  }
  const raw = await http.post<unknown>('/admin/uploads/fetch-remote', body)
  return normalizeAnnex(raw)
}
