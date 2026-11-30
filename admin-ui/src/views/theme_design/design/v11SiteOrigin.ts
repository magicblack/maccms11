function mergeDevPortFromApi(siteOrigin: string, apiTarget: string): string {
  try {
    const site = new URL(siteOrigin)
    const api = new URL(apiTarget)
    const isLocal =
      site.hostname === '127.0.0.1' || site.hostname === 'localhost' || site.hostname === '::1'
    if (isLocal && site.port === '' && api.port !== '') {
      site.port = api.port
      return site.origin
    }
  } catch {
    // ignore
  }
  return siteOrigin.replace(/\/$/, '')
}

/** v11 前台源站 origin（预览 iframe 与 AI 预览链接拼接） */
export function v11SiteOrigin(): string {
  const api =
    (import.meta.env.VITE_V11_API_TARGET as string | undefined)?.trim() || 'http://127.0.0.1:8099'
  const explicit = (import.meta.env.VITE_V11_SITE_ORIGIN as string | undefined)?.trim()
  if (explicit) {
    return mergeDevPortFromApi(explicit, api)
  }
  // 生产后台与前台同源部署时，不能把开发 API 的 8099 端口带进 iframe。
  // 跨源部署仍通过 VITE_V11_SITE_ORIGIN 显式指定前台站点地址。
  if (!import.meta.env.DEV && typeof window !== 'undefined' && window.location.origin) {
    return window.location.origin
  }
  try {
    return new URL(api).origin
  } catch {
    return 'http://127.0.0.1:8099'
  }
}

export function absolutePreviewUrl(relative: string): string {
  const rel = relative.trim()
  if (!rel) return v11SiteOrigin()
  if (rel.startsWith('http://') || rel.startsWith('https://')) return rel
  const origin = v11SiteOrigin()
  return `${origin}${rel.startsWith('/') ? rel : `/${rel}`}`
}

/**
 * 签发预览 API 的 `path` 参数：只允许站内相对路径（如 `/`），禁止把完整前台 URL 当 path。
 */
export function normalizeThemeDesignPreviewPath(seed: string): string {
  const raw = (seed || '/').trim()
  const barePath = (raw.split('?')[0] || '/').replace(/\/+$/, '') || '/'
  if (barePath === 'index/index' || barePath === '/index/index') return '/'
  if (!raw || raw === '/') return '/'

  const tryUrl = (href: string): string | null => {
    try {
      const u = new URL(href)
      const p = u.pathname || '/'
      return p.startsWith('/') ? p.split('?')[0] || '/' : `/${p.split('?')[0]}`
    } catch {
      return null
    }
  }

  if (raw.startsWith('http://') || raw.startsWith('https://')) {
    return tryUrl(raw) ?? '/'
  }
  if (raw.startsWith('/http://') || raw.startsWith('/https://')) {
    return tryUrl(raw.slice(1)) ?? '/'
  }
  if (raw.startsWith('//')) {
    return tryUrl(`https:${raw}`) ?? '/'
  }

  if (raw.startsWith('/')) {
    const qIdx = raw.indexOf('?')
    let pathOnly = (qIdx >= 0 ? raw.slice(0, qIdx) : raw) || '/'
    const query = qIdx >= 0 ? raw.slice(qIdx) : ''
    if (pathOnly.includes('://')) {
      return tryUrl(pathOnly.replace(/^\//, '')) ?? '/'
    }
    if (pathOnly === '/index/index' || pathOnly.replace(/\/$/, '') === '/index/index') {
      pathOnly = '/'
    }
    return pathOnly + query
  }

  const bare = raw.split('?')[0]
  const query = raw.includes('?') ? raw.slice(raw.indexOf('?')) : ''
  return `/${bare}${query}`
}
