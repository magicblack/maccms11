/**
 * SEO 推送（v11 `admin-seo-push` 标签，阶段 13「系统设置与外部整合」任务包
 * 13E）。
 *
 * 三个入口：
 * - `POST /admin/seo-push`      登记一次推送任务（真正的出站推送由后台异步执行）
 * - `GET  /admin/seo-push`      历史列表（分页）+ 当天配额用量
 * - `GET  /admin/seo-push/{id}` 任务详情
 *
 * 推送目标只能从后端登记过的端点里选——这里只是把契约里的端点枚举做成可选列表，
 * 目标地址由后端决定，前端既不提交该字段、也不展示它。
 */
import type {
  AdminSeoPushListEndpoint,
  AdminSeoPushListParams,
  AdminSeoPushListStatus,
  Pagination,
  SeoPushCreateRequest,
  SeoPushQuota,
  SeoPushTask,
} from '@/api/generated/models'
import {
  adminSeoPushCreate,
  adminSeoPushList,
  adminSeoPushShow,
} from '@/api/generated/endpoints/admin-seo-push'
import { SeoPushCreateRequestEndpoint } from '@/api/generated/models/seoPushCreateRequestEndpoint'
import { ApiError, HttpError } from '@/adapters/http'
import { tr } from '@/api/i18nLabels'

export type { SeoPushQuota, SeoPushTask }

/**
 * 可选推送目标（后端登记过的端点代码）：取自契约生成的枚举（百度实时推送、百度快速收录、Bing；#709 起含 baidufast），
 * 文案在视图侧（`views.urlsend.index.endpoints.*`）。
 */
export const SEO_ENDPOINTS = Object.values(SeoPushCreateRequestEndpoint)

/** 任务状态文案（列表与详情共用）。 */
export const SEO_STATUS_LABEL: Record<string, string> = {
  get queued() { return tr('api.common.job.queued') },
  get done() { return tr('api.seoPush.done') },
  get failed() { return tr('api.seoPush.failed') },
}

export function seoStatusLabel(value: string | undefined | null): string {
  if (!value) return '—'
  return SEO_STATUS_LABEL[value] || value
}

/** 状态筛选（`''` = 不限）。 */
export const SEO_STATUS_FILTER_OPTIONS = [
  { get label() { return tr('api.seoPush.all') }, value: '' },
  { get label() { return tr('api.common.job.queued') }, value: 'queued' },
  { get label() { return tr('api.seoPush.done') }, value: 'done' },
  { get label() { return tr('api.seoPush.failed') }, value: 'failed' },
]

export type SeoPushListQuery = {
  page?: number
  per_page?: number
  /** `''` / 不传 = 不限 */
  status?: string
  /** `''` / 不传 = 不限 */
  endpoint?: string
}

export type SeoPushListResult = {
  items: SeoPushTask[]
  pagination: Pagination
  quota: SeoPushQuota
}

/** 历史列表 + 当天配额用量（配额是后端现查现算的只读快照）。 */
export async function fetchSeoPushList(query: SeoPushListQuery = {}): Promise<SeoPushListResult> {
  const params: AdminSeoPushListParams = {
    page: query.page ?? 1,
    per_page: query.per_page ?? 10,
  }
  if (query.status) params.status = query.status as AdminSeoPushListStatus
  if (query.endpoint) params.endpoint = query.endpoint as AdminSeoPushListEndpoint

  return (await adminSeoPushList(params)) as unknown as SeoPushListResult
}

/** 登记一次推送任务；只登记并入队，真正的出站推送在后台执行。 */
export async function createSeoPush(endpoint: string, url: string): Promise<SeoPushTask> {
  const body: SeoPushCreateRequest = {
    endpoint: endpoint as SeoPushCreateRequestEndpoint,
    url,
  }

  return (await adminSeoPushCreate(body)) as unknown as SeoPushTask
}

/** 任务详情。 */
export async function fetchSeoPushDetail(id: number): Promise<SeoPushTask> {
  return (await adminSeoPushShow(id)) as unknown as SeoPushTask
}

/**
 * 登记失败的页面提示。**配额用尽（429）是正常的业务失败**：如实告诉站长，
 * 既不能吞掉不提，也不能自动重试（重试只会继续撞配额）。
 */
export function seoPushErrorMessage(e: unknown): string {
  if (e instanceof ApiError) {
    switch (e.error) {
      case 'too_many_requests':
        return tr('api.seoPush.quotaExceeded')
      case 'validation_failed':
        return tr('api.seoPush.badUrl')
      case 'forbidden':
        return tr('api.seoPush.forbidden')
      default:
        return e.message || tr('api.seoPush.createFailed')
    }
  }
  if (e instanceof HttpError) return tr('api.common.err.requestFailed')
  return e instanceof Error && e.message ? e.message : tr('api.seoPush.createFailed')
}

/**
 * 推送失败的原因文案。后端的诊断串是给日志用的（可能带请求细节），这里按 `error_code`
 * 归一到站长看得懂的说明，不原样回显；只有 `rejected`（目标端点自己给的拒绝原因，如
 * 凭据无效、站点未验证）才带上 `error_message` 的前 80 个字符。
 */
const SEO_FAIL_REASON_KEY: Record<string, string> = {
  timeout: 'api.seoPush.reason.timeout',
  client_error: 'api.seoPush.reason.clientError',
  server_error: 'api.seoPush.reason.serverError',
  connection_failed: 'api.seoPush.reason.connectionFailed',
  blocked: 'api.seoPush.reason.blocked',
  not_accepted: 'api.seoPush.reason.notAccepted',
  invalid_response: 'api.seoPush.reason.invalidResponse',
}

export function seoFailReasonLabel(code: string | null | undefined, message?: string | null): string {
  if (code && Object.hasOwn(SEO_FAIL_REASON_KEY, code)) return tr(SEO_FAIL_REASON_KEY[code])
  const detail = (message || '').trim()
  if (code === 'rejected' && detail) return tr('api.seoPush.reason.rejected', { detail: detail.slice(0, 80) })
  return tr('api.seoPush.failed')
}
