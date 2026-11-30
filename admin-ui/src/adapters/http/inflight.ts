/**
 * 写请求在途合并（ 方案 B2）。
 *
 * `POST/PUT/PATCH/DELETE` 中「方法 + URL + 请求体 + 影响响应形状的选项」完全相同的请求，在第一个还没结束时再发起，
 * 直接复用第一个的 Promise（第二个调用方拿到同一个结果，不再发请求）。用来兜住点击层（`utils/submitGuard.ts`）放过的情形：
 * 慢请求超过点击时间窗仍在途、非 antd 按钮触发的提交等。
 *
 * **请求一结束（成功或失败）立即移除，不做结束后的时间窗缓存。** 仓库里有「同一个 POST 顺序反复调用直到批处理完成」的写法，
 * 结束后再缓存会让下一轮拿到上一轮的结果。失败也立即移除，用户可以马上重试。
 *
 * 不合并：读请求；请求体是 `FormData` / `Blob` / `ArrayBuffer` / `URLSearchParams` 等无法按内容比较的对象，或无法 JSON 序列化
 * （见 {@link inflightKey} 返回 `null` 的分支）。调用方传了 `signal` 或 `dedupe: false` 时由 `request.ts` 跳过。
 *
 * 本文件不依赖任何模块，便于 `node --experimental-strip-types` 直接测试（tests/js/admin-ui-inflight-dedupe.test.mjs）。
 */

const MUTATING_METHODS = new Set(['POST', 'PUT', 'PATCH', 'DELETE'])

/** 普通对象与数组以外的对象（FormData、Blob、ArrayBuffer、URLSearchParams、Date……）不按内容比较。 */
function isOpaqueBody(body: object): boolean {
  const tag = Object.prototype.toString.call(body)
  return tag !== '[object Object]' && tag !== '[object Array]'
}

/**
 * 合并键；返回 `null` 表示这个请求不参与合并。
 *
 * @param variant 影响响应形状的选项（例如 `raw`、`asBlob`），不同取值的请求不能互相复用结果
 */
export function inflightKey(method: string, url: string, body: unknown, variant = ''): string | null {
  const upper = method.toUpperCase()
  if (!MUTATING_METHODS.has(upper)) return null

  let serialized: string
  if (body === undefined || body === null) {
    serialized = '-'
  } else if (typeof body === 'string') {
    serialized = `s:${body}`
  } else if (typeof body === 'object' && isOpaqueBody(body)) {
    return null
  } else {
    try {
      serialized = `j:${JSON.stringify(body)}`
    } catch {
      return null
    }
  }

  return `${upper} ${url} ${variant}\n${serialized}`
}

export interface InflightDedupe {
  /** `key` 为 `null` 时直接调用 `send()`；否则同键在途时复用同一个 Promise。 */
  run: <T>(key: string | null, send: () => Promise<T>) => Promise<T>
  /** 当前在途的合并键个数（测试用）。 */
  size: () => number
}

export function createInflightDedupe(): InflightDedupe {
  const pending = new Map<string, Promise<unknown>>()

  return {
    run<T>(key: string | null, send: () => Promise<T>): Promise<T> {
      if (key === null) return send()
      const existing = pending.get(key)
      if (existing) return existing as Promise<T>
      const promise: Promise<T> = send().finally(() => {
        if (pending.get(key) === promise) pending.delete(key)
      })
      pending.set(key, promise)
      return promise
    },
    size: () => pending.size,
  }
}
