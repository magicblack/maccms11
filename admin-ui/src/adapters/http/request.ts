import { i18n } from '@/locales'
import { withDeployPrefix } from '@/utils/deployPath'
import { clearV11Token, getV11Token } from './token'
import { createInflightDedupe, inflightKey } from './inflight'
import type { ApiEnvelope, ApiErrorEnvelope } from './types'
import { ApiError, HttpError } from './types'

export type HttpRequestOptions = Omit<RequestInit, 'method' | 'body'> & {
  params?: Record<string, string | number | boolean | null | undefined>
  raw?: boolean
  /** 登录等无需 Bearer 的请求 */
  skipAuth?: boolean
  /**
   * 二进制响应（如站点导出 `application/octet-stream`）：直接回 `Blob`，
   * 不解 v11 信封。调用方自己用 `URL.createObjectURL` 触发下载。
   */
  asBlob?: boolean
  /**
   * 写请求在途合并（默认开启，见 `./inflight.ts`）：相同的 POST/PUT/PATCH/DELETE 在前一个还没结束时再发，复用前一个的结果。
   * 确实要并发发出两个完全相同的写请求时传 `false`。传了 `signal` 的请求不合并（一个调用方取消不能连带取消另一个）。
   */
  dedupe?: boolean
}

const inflight = createInflightDedupe()

let unauthorizedHandler: (() => void) | null = null

export function setV11UnauthorizedHandler(handler: (() => void) | null): void {
  unauthorizedHandler = handler
}

function buildUrl(path: string, params?: HttpRequestOptions['params']): string {
  const normalized = path.startsWith('/') ? path : `/${path}`
  // 子目录部署：接口地址带上部署前缀
  const url = new URL(withDeployPrefix(normalized), window.location.origin)
  if (params) {
    for (const [key, value] of Object.entries(params)) {
      if (value != null && value !== '') url.searchParams.set(key, String(value))
    }
  }
  return url.toString()
}

function isErrorEnvelope(json: ApiEnvelope<unknown>): json is ApiErrorEnvelope {
  return json.status === 'error'
}

export async function httpRequest<T>(
  method: string,
  path: string,
  body?: unknown,
  options?: HttpRequestOptions,
): Promise<T> {
  const url = buildUrl(path, options?.params)
  const key
    = options?.dedupe === false || options?.signal
      ? null
      : inflightKey(method, url, body, `${options?.raw ? 'raw' : ''}|${options?.asBlob ? 'blob' : ''}|${options?.skipAuth ? 'anon' : ''}`)
  return inflight.run(key, () => sendRequest<T>(method, url, body, options))
}

async function sendRequest<T>(
  method: string,
  url: string,
  body: unknown,
  options: HttpRequestOptions | undefined,
): Promise<T> {
  const headers = new Headers(options?.headers)
  const upper = method.toUpperCase()

  if (!headers.has('Content-Type') && body != null && !(body instanceof FormData)) {
    headers.set('Content-Type', 'application/json')
  }

  if (!options?.skipAuth) {
    const token = getV11Token()
    if (token) headers.set('Authorization', `Bearer ${token}`)
  }

  const res = await fetch(url, {
    ...options,
    method: upper,
    headers,
    body:
      body == null || body instanceof FormData
        ? (body as BodyInit | undefined)
        : JSON.stringify(body),
  })

  if (options?.asBlob) {
    if (res.status === 401 && !options?.skipAuth) {
      clearV11Token()
      unauthorizedHandler?.()
    }
    if (!res.ok) {
      // 失败时后端仍返回 JSON 错误信封（如导出参数 422），读出来让调用方能展示原因
      let envelope: ApiEnvelope<unknown> | null = null
      try {
        envelope = (await res.json()) as ApiEnvelope<unknown>
      } catch {
        envelope = null
      }
      if (envelope && envelope.status === 'error') {
        throw new ApiError(envelope.error, envelope.message || `HTTP ${res.status}`, envelope.trace_id, envelope.field)
      }
      throw new HttpError(res.status, `HTTP ${res.status}: ${res.statusText}`)
    }
    return (await res.blob()) as T
  }

  let json: ApiEnvelope<T> | null = null
  try {
    json = (await res.json()) as ApiEnvelope<T>
  } catch {
    if (!res.ok) {
      throw new HttpError(res.status, `HTTP ${res.status}: ${res.statusText}`)
    }
  }

  if (res.status === 401 && !options?.skipAuth) {
    clearV11Token()
    unauthorizedHandler?.()
  }

  if (json && isErrorEnvelope(json)) {
    if (res.status === 401 && !options?.skipAuth) {
      throw new ApiError(json.error, json.message || i18n.global.t('component.request.loginRequired'), json.trace_id, json.field)
    }
    throw new ApiError(json.error, json.message || i18n.global.t('component.request.failed'), json.trace_id, json.field)
  }

  if (!res.ok) {
    // 错误信封已在上面按 ApiError 抛出，这里只剩非信封的 HTTP 失败
    throw new HttpError(res.status, `HTTP ${res.status}: ${res.statusText}`)
  }

  if (!json || json.status !== 'ok') {
    throw new ApiError('invalid_response', i18n.global.t('component.request.invalidResponse'))
  }

  if (options?.raw) return json as T
  return json.data as T
}

export const http = {
  get: <T>(path: string, options?: HttpRequestOptions) =>
    httpRequest<T>('GET', path, undefined, options),
  post: <T>(path: string, body?: unknown, options?: HttpRequestOptions) =>
    httpRequest<T>('POST', path, body, options),
  put: <T>(path: string, body?: unknown, options?: HttpRequestOptions) =>
    httpRequest<T>('PUT', path, body, options),
  patch: <T>(path: string, body?: unknown, options?: HttpRequestOptions) =>
    httpRequest<T>('PATCH', path, body, options),
  delete: <T>(path: string, body?: unknown, options?: HttpRequestOptions) =>
    httpRequest<T>('DELETE', path, body, options),
}

/** @deprecated 使用 httpRequest */
export const v11Request = httpRequest
