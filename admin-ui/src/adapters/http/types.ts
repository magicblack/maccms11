/** OpenAPI 契约信封（docs/contracts/conventions.md） */
export type ApiSuccessEnvelope<T> = {
  status: 'ok'
  data: T
  trace_id?: string
}

export type ApiErrorEnvelope = {
  status: 'error'
  error: string
  message: string
  trace_id?: string
  /** 校验失败的字段（点分路径），只在服务端知道时出现 */
  field?: string
}

export type ApiEnvelope<T> = ApiSuccessEnvelope<T> | ApiErrorEnvelope

export class ApiError extends Error {
  error: string
  traceId?: string
  field?: string

  constructor(error: string, message: string, traceId?: string, field?: string) {
    super(message)
    this.name = 'ApiError'
    this.error = error
    this.traceId = traceId
    this.field = field
  }
}

export class HttpError extends Error {
  status: number

  constructor(status: number, message: string) {
    super(message)
    this.name = 'HttpError'
    this.status = status
  }
}

/** @deprecated 使用 ApiError */
export { ApiError as V11ApiError, HttpError as V11HttpError }
export type { ApiEnvelope as V11Envelope, ApiErrorEnvelope as V11ErrorEnvelope }
