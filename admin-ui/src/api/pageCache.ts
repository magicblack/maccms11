/**
 * 页面缓存（v11 `GET/PUT /admin/config/page_cache`、`POST /admin/page-cache/purge`，
 * 阶段 14「SEO、静态化、多域名」任务包 14B）。
 *
 * 契约说明（写进注释、不上页面）：`PageCacheService` 是这组配置的唯一消费方，
 * 当前仓库内没有任何前台路由/主题接入它，改动这组键不会产生前台可观察效果，
 * 页面文案因此不做「保存即生效于前台」的暗示。缓存失效的主要手段是内容
 * 保存/删除事件按标签精确失效，TTL 只是兜底上限；「立即失效」是运维兜底入口。
 *
 * 同模块还收「静态生成 / 预热」（阶段 18U， 补 `today`）的
 * `POST /admin/page-cache/warm`、`GET warms`、`GET warms/{id}`：生成页与生成
 * 首页都走下面那组薄封装，错误按 `ApiError.error` 的 `static_disabled` /
 * `static_warm_already_running` 两个稳定码分支。
 */
import { http } from '@/adapters/http'
import {
  adminPageCacheWarmCreate,
  adminPageCacheWarmList,
  adminPageCacheWarmShow,
} from '@/api/generated/endpoints/admin-page-cache'
import type { PageCacheConfig, PageCachePurgeResult } from '@/api/generated/models'
import type { PageCacheWarmRequest } from '@/api/generated/models/pageCacheWarmRequest'
import type { StaticWarmTask } from '@/api/generated/models/staticWarmTask'
import { tr } from '@/api/i18nLabels'

/** 表单里的 UI 形状：布尔用 '1'/'0' 单选，数值用短文本，提交前在 api 层转换。 */
export type PageCacheUiConfig = {
  enabled: string
  disable_for_authenticated: string
  ttl_home: string
  ttl_detail: string
  ttl_category: string
}

function toInt(value: string, label: string): number {
  const n = Number(String(value).trim())
  if (!Number.isInteger(n)) {
    throw new TypeError(tr('api.common.err.notInt', { label }))
  }
  return n
}

/** UI 形状 → 请求体（只提交出现的键，未提交的键服务端保持原值）。 */
export function pageCacheUiToBody(ui: Partial<PageCacheUiConfig>): Partial<PageCacheConfig> {
  const body: Partial<PageCacheConfig> = {}
  if ('enabled' in ui && ui.enabled !== undefined) body.enabled = ui.enabled === '1'
  if ('disable_for_authenticated' in ui && ui.disable_for_authenticated !== undefined) {
    body.disable_for_authenticated = ui.disable_for_authenticated === '1'
  }
  if ('ttl_home' in ui && ui.ttl_home) body.ttl_home = toInt(String(ui.ttl_home), tr('api.pageCache.ttlHome'))
  if ('ttl_detail' in ui && ui.ttl_detail) body.ttl_detail = toInt(String(ui.ttl_detail), tr('api.pageCache.ttlDetail'))
  if ('ttl_category' in ui && ui.ttl_category) body.ttl_category = toInt(String(ui.ttl_category), tr('api.pageCache.ttlCategory'))
  return body
}

export async function fetchPageCacheForUi(): Promise<PageCacheUiConfig> {
  const raw = await http.get<PageCacheConfig>('/admin/config/page_cache')
  return {
    enabled: raw.enabled ? '1' : '0',
    disable_for_authenticated: raw.disable_for_authenticated ? '1' : '0',
    ttl_home: String(raw.ttl_home ?? ''),
    ttl_detail: String(raw.ttl_detail ?? ''),
    ttl_category: String(raw.ttl_category ?? ''),
  }
}

/** 保存页面缓存配置。payload 形如 `{ page_cache: { enabled: '1', ttl_home: '3600' } }`。 */
export async function savePageCacheFromUi(payload: Record<string, unknown>): Promise<null> {
  const ui = (payload.page_cache || {}) as Partial<PageCacheUiConfig>
  const body = pageCacheUiToBody(ui)
  if (!Object.keys(body).length) return null
  await http.put<PageCacheConfig>('/admin/config/page_cache', body)
  return null
}

export type PageCachePurgeBody = { tags?: string[]; all?: boolean }

/** 立即失效：`tags`（非空字符串数组）或 `all: true` 二选一，由调用方保证只传其一。 */
export async function purgePageCache(body: PageCachePurgeBody): Promise<PageCachePurgeResult> {
  return http.post<PageCachePurgeResult>('/admin/page-cache/purge', body)
}

/** 登记一次预热任务（201，`status=queued`） */
export async function createWarmTask(body: PageCacheWarmRequest): Promise<StaticWarmTask> {
  return (await adminPageCacheWarmCreate(body)) as unknown as StaticWarmTask
}

/** 轮询单个任务进度 */
export async function fetchWarmTask(id: number): Promise<StaticWarmTask> {
  return (await adminPageCacheWarmShow(id)) as unknown as StaticWarmTask
}

/** 最近一次任务（生成页「上次生成」与刷新状态用；没有过任务时为 null） */
export async function fetchLatestWarmTask(): Promise<StaticWarmTask | null> {
  const data = (await adminPageCacheWarmList({ page: 1, per_page: 1 })) as unknown as {
    items?: StaticWarmTask[]
  }

  return data.items?.[0] ?? null
}

/** 任务是否还在跑（`queued`/`running` 才需要继续轮询） */
export function isWarmTaskRunning(task: StaticWarmTask | null): boolean {
  return task?.status === 'queued' || task?.status === 'running'
}

/** 进度百分比：完成即 100，否则按已完成/计划数折算（计划数未知时为 0） */
export function warmTaskPercent(task: StaticWarmTask | null): number {
  if (!task) return 0
  if (task.status === 'done') return 100
  const total = Number(task.total_planned ?? 0)
  if (total <= 0) return 0

  return Math.min(99, Math.round(((task.success_count + task.failed_count) / total) * 100))
}

export type { PageCacheConfig, PageCachePurgeResult, PageCacheWarmRequest, StaticWarmTask }

/** ：对已部署的 Valkey 执行一次 PING（`POST /admin/system/cache-ping`，v10「测试缓存」） */
export function pingCache() {
  return http.post<{ ok: boolean; latency_ms: number; reason: string }>('/admin/system/cache-ping')
}
