/**
 * Web Push 配置与推送批次（v11 `config.webpush` scope + `admin-push` 标签，
 * 阶段 10 任务包 10D）。
 *
 * `vapid_private_key` 是 secret 字段（读取回显 `********`，原样回写视为
 * 「不修改」）。推送批次 `status`：0=待推送 1=推送中 2=已完成 -1=失败。
 */
import { http } from '@/adapters/http'
import type { PushQueue } from '@/api/generated/models/pushQueue'
import type { PushQueueCreateRequest } from '@/api/generated/models/pushQueueCreateRequest'
import type { V11Data } from '@/api/generated/helpers'
import { adminPushQueueCreate, adminPushQueueList } from '@/api/generated/endpoints/admin-push'
import { tr } from '@/api/i18nLabels'

export type { PushQueue }

export const WEBPUSH_SECRET_MASK = '********'

export type WebpushFieldKind = 'text' | 'secret' | 'number' | 'switch'

export type WebpushFieldDef = {
  key: string
  label: string
  kind: WebpushFieldKind
  tip?: string
  /** 透传到控件的 data-testid，供自动化定位 */
  testid: string
}

export const WEBPUSH_FIELDS: WebpushFieldDef[] = [
  {
    key: 'enabled',
    get label() { return tr('api.webpush.enabled') },
    kind: 'switch',
    get tip() { return tr('api.webpush.enabledTip') },
    testid: 'webpush-enabled',
  },
  {
    key: 'vapid_public_key',
    get label() { return tr('api.webpush.publicKey') },
    kind: 'text',
    get tip() { return tr('api.webpush.publicKeyTip') },
    testid: 'webpush-public-key',
  },
  {
    key: 'vapid_private_key',
    get label() { return tr('api.webpush.privateKey') },
    kind: 'secret',
    get tip() { return tr('api.webpush.privateKeyTip') },
    testid: 'webpush-private-key',
  },
  {
    key: 'vapid_subject',
    get label() { return tr('api.webpush.subject') },
    kind: 'text',
    get tip() { return tr('api.webpush.subjectTip') },
    testid: 'webpush-subject',
  },
  { key: 'batch_size', get label() { return tr('api.webpush.batchSize') }, kind: 'number', tip: '1–500', testid: 'webpush-batch-size' },
  {
    key: 'subscribe_timespan',
    get label() { return tr('api.webpush.rateLimit') },
    kind: 'number',
    get tip() { return tr('api.webpush.rateLimitTip') },
    testid: 'webpush-subscribe-timespan',
  },
  { key: 'stuck_timeout_seconds', get label() { return tr('api.webpush.stuckTimeout') }, kind: 'number', tip: '60–86400', testid: 'webpush-stuck-timeout' },
]

const NUMERIC_KEYS = WEBPUSH_FIELDS.filter((f) => f.kind === 'number').map((f) => f.key)
const SWITCH_KEYS = WEBPUSH_FIELDS.filter((f) => f.kind === 'switch').map((f) => f.key)

function toForm(cfg: Record<string, unknown>): Record<string, string> {
  const out: Record<string, string> = {}
  for (const def of WEBPUSH_FIELDS) {
    const raw = cfg[def.key]
    if (def.kind === 'switch') {
      out[def.key] = raw === true || raw === 1 || raw === '1' ? '1' : '0'
      continue
    }
    out[def.key] = raw === undefined || raw === null ? '' : String(raw)
  }
  return out
}

export async function fetchWebpushConfig(): Promise<Record<string, string>> {
  return toForm((await http.get<Record<string, unknown>>('/admin/config/webpush')) as Record<string, unknown>)
}

/** 只提交改动过的键；数值转 number、开关转 boolean（转换放 api 层） */
export async function saveWebpushConfig(patch: Record<string, string>): Promise<Record<string, string>> {
  const body: Record<string, unknown> = { ...patch }
  for (const key of NUMERIC_KEYS) {
    if (key in body && typeof body[key] === 'string') {
      body[key] = body[key] === '' ? 0 : Number(body[key])
    }
  }
  for (const key of SWITCH_KEYS) {
    if (key in body) body[key] = body[key] === '1'
  }
  return toForm((await http.put<Record<string, unknown>>('/admin/config/webpush', body)) as Record<string, unknown>)
}

export const PUSH_QUEUE_STATUS_OPTIONS = [
  { get label() { return tr('api.webpush.queued') }, value: 0 },
  { get label() { return tr('api.webpush.running') }, value: 1 },
  { get label() { return tr('api.common.job.done') }, value: 2 },
  { get label() { return tr('api.common.job.failed') }, value: -1 },
]

export function pushQueueStatusLabel(value: number | string | undefined): string {
  return PUSH_QUEUE_STATUS_OPTIONS.find((o) => o.value === Number(value))?.label || String(value ?? '—')
}

export function pushQueueStatusColor(value: number | string | undefined): string {
  const n = Number(value)
  if (n === 2) return 'green'
  if (n === 1) return 'blue'
  if (n === -1) return 'red'
  return 'orange'
}

export async function fetchPushQueueList(params?: { page?: number; limit?: number }) {
  const page = params?.page ?? 1
  const limit = params?.limit ?? 20
  const data = (await adminPushQueueList({ page, per_page: limit })) as unknown as V11Data<{
    items: PushQueue[]
    pagination: { page: number; per_page: number; total: number }
  }>
  const pg = data.pagination
  return { list: data.items || [], total: pg?.total ?? 0, page: pg?.page ?? page, limit: pg?.per_page ?? limit }
}

/** 新建推送批次（服务端由 `push:dispatch-due` 认领并分批投递） */
export async function createPushQueue(body: {
  title: string
  body: string
  url?: string
  icon?: string
}) {
  const payload: PushQueueCreateRequest = {
    title: body.title.trim(),
    body: body.body.trim(),
    ...(body.url ? { url: body.url.trim() } : {}),
    ...(body.icon ? { icon: body.icon.trim() } : {}),
  }
  await adminPushQueueCreate(payload)
}

/** ：服务端生成 VAPID 密钥对并直接保存，只返回公钥（`POST /admin/config/webpush/vapid-keys`） */
export function generateVapidKeys() {
  return http.post<{ vapid_public_key: string }>('/admin/config/webpush/vapid-keys')
}
