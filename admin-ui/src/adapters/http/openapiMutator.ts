/**
 * Orval 生成客户端的统一请求入口：走 v11 信封解包（`httpRequest`）。
 * 签名与 Orval fetch + mutator 一致：`(url, RequestInit?)`。
 */
import { httpRequest } from './request'
import type { HttpRequestOptions } from './request'

function pathFromOrvalUrl(url: string): string {
  if (url.startsWith('http://') || url.startsWith('https://')) {
    const u = new URL(url)
    return u.pathname
  }
  return url.startsWith('/') ? url.split('?')[0] : `/${url.split('?')[0]}`
}

function queryFromOrvalUrl(url: string): HttpRequestOptions['params'] | undefined {
  const q = url.includes('?') ? url.slice(url.indexOf('?') + 1) : ''
  if (!q) return undefined
  // Orval 用 URLSearchParams 拼查询串（空格编码成 `+`），这里必须按同一规则解析：decodeURIComponent 不把 `+` 还原成空格，
  // 之后 httpRequest 再编码会变成 `%2B`，含空格的搜索词就成了带加号的另一个词
  const params: Record<string, string> = {}
  new URLSearchParams(q).forEach((v, k) => {
    if (k) params[k] = v
  })
  return params
}

function skipAuthForPath(path: string): boolean {
  return path === '/admin/auth/login' || path === '/admin/auth/login-page'
}

function bodyFromInit(init?: RequestInit): unknown {
  const raw = init?.body
  if (raw == null) return undefined
  if (typeof raw === 'string') {
    try {
      return JSON.parse(raw) as unknown
    } catch {
      return raw
    }
  }
  return raw
}

export async function openapiMutator<T>(url: string, init?: RequestInit): Promise<T> {
  const path = pathFromOrvalUrl(url)
  const method = (init?.method || 'GET').toUpperCase()
  const options: HttpRequestOptions = {
    skipAuth: skipAuthForPath(path),
    signal: init?.signal,
    headers: init?.headers ? new Headers(init.headers) : undefined,
    params: queryFromOrvalUrl(url),
  }

  return httpRequest<T>(method, path, bodyFromInit(init), options)
}

export default openapiMutator
