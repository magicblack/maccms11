/**
 * 表单里的图片路径 → 可预览 URL（纯函数，见 `upload.ts` 的 `resolveUploadPreviewUrl()`）。
 *
 * - 绝对地址（http(s)://、data:、blob:、mac:）原样返回，`mac:` 换成 `http:`；`//` 协议相对补当前协议；
 * - `/theme/…` 是站点自己的内建主题静态文件（`public/theme/`），不在对象存储里，原样返回（：
 *   主题呈现读出口把 v10 的 `template/default/…` 收成 `/theme/default/…`，加上存储前缀就成了 `NoSuchKey`）；
 * - 其余视为对象存储 key，拼在 `base`（`public_url_prefix`，默认 `/storage`）后面。
 */
export function uploadPreviewUrlFor(path: string, base: string, protocol: string): string {
  const raw = (path || '').trim()
  if (!raw) return ''
  if (/^(https?:|data:|blob:|mac:)/i.test(raw)) {
    return raw.replace(/^mac:/i, 'http:')
  }
  if (raw.startsWith('//')) return `${protocol}${raw}`
  if (raw.startsWith('/theme/')) return raw
  if (raw.startsWith('/')) return `${base}${raw}`
  return `${base}/${raw.replace(/^\.\//, '')}`
}
