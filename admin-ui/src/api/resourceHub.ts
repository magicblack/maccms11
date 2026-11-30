/**
 * 资源站中心（v11 admin-ext / resource-center）
 *
 * 两类数据面，别混：
 * 1. **云端目录**（`GET /admin/resource-center/catalog`）：一行一个第三方资源站，
 *    按分类分组，带健康检测结果与「是否已加入采集」。目录条目**没有 id**，
 *    只能按 `url` 操作；
 * 2. **自定义数据源**（`/admin/ext-providers`，即目录里的 `custom` 一类）：
 *    站长自己维护的，有 id、可增删改。
 *
 * 检测一律走 `POST /admin/resource-center/check`（按 URL，不要求先加入采集）；
 * 加采集：云端条目走 `catalog/add-to-collect`（按 URL），自定义数据源走
 * `providers/{id}/add-to-collect`。
 */
import type { Collect } from '@/api/generated/models/collect'
import type { ExtProvider } from '@/api/generated/models/extProvider'
import type { ExtProviderConf } from '@/api/generated/models/extProviderConf'
import type { ExtProviderWriteRequest } from '@/api/generated/models/extProviderWriteRequest'
import type { ResourceCenterProvider } from '@/api/generated/models/resourceCenterProvider'
import type { ResourceHubSite } from '@/api/generated/models/resourceHubSite'
import type { V11Data } from '@/api/generated/helpers'
import {
  adminExtProviderCreate,
  adminExtProviderDelete,
  adminExtProviderShow,
  adminExtProviderUpdate,
  adminResourceCenterAddTiming,
  adminResourceCenterAddToCollect,
  adminResourceCenterAutoConfig,
  adminResourceCenterCatalog,
  adminResourceCenterCatalogAddToCollect,
  adminResourceCenterCheck,
  adminResourceCenterProviders,
  adminResourceCenterQuickCollect,
  adminResourceCenterSyncTypes,
} from '@/api/generated/endpoints/admin-ext'
import { tr } from '@/api/i18nLabels'

export type { ResourceHubSite }

export type ResourceHubProviderRow = ResourceCenterProvider & {
  conf_url?: string
}

export type ResourceHubListResult = {
  list: ResourceHubProviderRow[]
  total: number
  page: number
  limit: number
}

export type AddToCollectResult = {
  collect: Collect
  created: boolean
}

/** 云端目录的分类顺序（固定六类 + 自定义）；未知分类由目录自行带出 */
export const RESOURCE_HUB_CATEGORY_ORDER = ['main', 'vod', 'short', 'anime', 'art', 'midnight', 'custom'] as const

/** 检测状态：0 未检测 / 1 正常 / 2 失败 */
export const RESOURCE_HUB_CHECK_STATUS = { unknown: 0, ok: 1, failed: 2 } as const

/** 检测失败归类词（服务端固定这四个，不返回异常原文） */
export const RESOURCE_HUB_CHECK_ERRORS = ['blocked', 'network', 'too_large', 'parse'] as const

export type ResourceHubCatalogData = {
  categories: Record<string, ResourceHubSite[]>
  cloudUnavailable: boolean
}

export const EXT_MID_OPTIONS = [
  { get label() { return tr('api.common.mod.vod') }, value: 1 },
  { get label() { return tr('api.common.mod.art') }, value: 2 },
  { get label() { return tr('api.common.mod.manga') }, value: 12 },
]

export const EXT_COLLECT_TYPE_OPTIONS = [
  { label: 'json', value: 1 },
  { label: 'xml', value: 2 },
]

function slugFromName(name: string): string {
  const base = name
    .trim()
    .replace(/[^A-Za-z0-9_-]+/g, '_')
    .replace(/^_+|_+$/g, '')
    .slice(0, 28)
  return base || `site_${Date.now()}`
}

export async function fetchResourceHubProviders(params?: {
  page?: number
  limit?: number
}): Promise<ResourceHubListResult> {
  const page = params?.page ?? 1
  const perPage = params?.limit ?? 20
  const data = (await adminResourceCenterProviders({ page, per_page: perPage })) as unknown as V11Data<{
    items: ResourceCenterProvider[]
    pagination: { page: number; per_page: number; total: number }
  }>
  const pg = data.pagination
  return {
    list: data.items || [],
    total: pg?.total ?? 0,
    page: pg?.page ?? page,
    limit: pg?.per_page ?? perPage,
  }
}

export async function fetchResourceHubProvider(id: number) {
  return (await adminExtProviderShow(id)) as unknown as V11Data<ExtProvider>
}

export async function createResourceHubProvider(payload: {
  code?: string
  name: string
  url: string
  mid: number
  collect_type?: number
  appid?: string
  appkey?: string
  param?: string
}) {
  const body: ExtProviderWriteRequest = {
    code: payload.code || slugFromName(payload.name),
    name: payload.name.trim(),
    enabled: 1,
    type: 'api',
    conf: {
      url: payload.url.trim(),
      mid: payload.mid as ExtProviderConf['mid'],
      collect_type: (payload.collect_type ?? 1) as ExtProviderConf['collect_type'],
      appid: payload.appid || '',
      appkey: payload.appkey || '',
      param: payload.param || '',
    },
  }
  return (await adminExtProviderCreate(body)) as unknown as V11Data<ExtProvider>
}

export async function deleteResourceHubProvider(id: number) {
  await adminExtProviderDelete(id)
}

/** 服务端读取 `conf.appkey` 时回显的固定掩码占位串（`app\common\util\SecretMask`）。 */
export const EXT_APPKEY_MASK = '********'

/**
 * 编辑数据源（`PUT /admin/ext-providers/{id}`）。
 *
 * 契约是「局部更新」，但 `conf` 一旦提交就是整体替换——`assertConf` 要求
 * `url`/`mid` 必填，所以这里始终提交完整 `conf`。
 *
 * `code` 是主键语义、创建后不可改（提交不同值直接 422），因此**不提交 `code`**。
 * `appkey` 若仍是回显掩码，原样提交即代表「未修改」，服务端会从锁行取回真实值
 * （`SecretMask::isMask`），不会把真实密钥写成八个星号。
 */
export async function updateResourceHubProvider(
  id: number,
  payload: {
    name: string
    enabled: number
    url: string
    mid: number
    collect_type?: number
    appid?: string
    appkey?: string
    param?: string
  },
) {
  const body: ExtProviderWriteRequest = {
    name: payload.name.trim(),
    enabled: payload.enabled ? 1 : 0,
    conf: {
      url: payload.url.trim(),
      mid: payload.mid as ExtProviderConf['mid'],
      collect_type: (payload.collect_type ?? 1) as ExtProviderConf['collect_type'],
      appid: payload.appid || '',
      appkey: payload.appkey || '',
      param: payload.param || '',
    },
  }
  return (await adminExtProviderUpdate(id, body)) as unknown as V11Data<ExtProvider>
}

export async function addResourceHubToCollect(providerId: number): Promise<AddToCollectResult> {
  const data = (await adminResourceCenterAddToCollect(providerId)) as unknown as V11Data<AddToCollectResult>
  return data
}

/**
 * 云端目录。`categories` 的键**不是固定那几个**——云端带了六类之外的分类值时
 * 会多出对应键，所以要按 `Object.keys` 遍历（顺序：固定六类 → 未知分类 → custom）。
 * 远端完全不可用时返回 `cloudUnavailable=true` 且各分类为空数组，仍是正常响应。
 */
export async function fetchResourceHubCatalog(): Promise<ResourceHubCatalogData> {
  const data = (await adminResourceCenterCatalog()) as unknown as V11Data<{
    categories?: Record<string, ResourceHubSite[]>
    cloud_unavailable?: boolean
  }>
  return {
    categories: data?.categories ?? {},
    cloudUnavailable: data?.cloud_unavailable === true,
  }
}

/** 分类渲染顺序：固定六类（存在的）→ 未知分类（按目录给的顺序）→ custom */
export function orderedCatalogKeys(categories: Record<string, unknown>): string[] {
  const fixed = RESOURCE_HUB_CATEGORY_ORDER.filter((key) => key !== 'custom')
  const known = fixed.filter((key) => key in categories)
  const unknown = Object.keys(categories).filter(
    (key) => key !== 'custom' && !(fixed as readonly string[]).includes(key),
  )
  return [...known, ...unknown, ...('custom' in categories ? ['custom'] : [])]
}

/** 该目录条目是否已加入采集（是则按钮变「进入采集」） */
export function isSiteCollected(site: ResourceHubSite): boolean {
  return site.collect_id !== null && site.collect_id !== undefined
}

/**
 * 按 URL 检测，**不要求先加入采集**（旧交互已废弃）。
 *
 * 注意：**失败也是检测结果**——服务端会返回 502 并把归类词落库，目录里的
 * `health` 随即变成失败。调用方要刷新目录让红点出来，别只把 502 当成
 * 「操作失败」弹一下就完事。
 */
export async function checkResourceSite(url: string, type?: number) {
  const body: { url: string; type?: 1 | 2 } = { url }
  if (type === 1 || type === 2) body.type = type
  return (await adminResourceCenterCheck(body)) as unknown as V11Data<{
    url: string
    check_status: number
    checked_at: string
    latency_ms: number
    total: number
  }>
}

/** 云端目录条目加入采集（按 URL，幂等：已存在则 `created=false`） */
export async function addCatalogSiteToCollect(url: string): Promise<AddToCollectResult> {
  return (await adminResourceCenterCatalogAddToCollect({ url })) as unknown as V11Data<AddToCollectResult>
}

/**
 * ：卡片按 URL 的一键操作。四个端点都会在需要时自动为该 URL 建采集行（已有则复用，
 * 同「加入采集」），返回 `collect_id`/`collect_created`。
 */
export type ResourceHubCollectRef = { collect_id: number; collect_created: boolean }

/** 定时采集范围（小时），0 = 全部；同资源站同范围重复添加服务端 422 `custom_schedule_task_name_duplicate` */
export const RESOURCE_HUB_TIMING_HOURS = [2, 12, 24, 48, 168, 0] as const
export type ResourceHubTimingHours = (typeof RESOURCE_HUB_TIMING_HOURS)[number]

function typeBody(url: string, type?: number): { url: string; type?: 1 | 2 } {
  const body: { url: string; type?: 1 | 2 } = { url }
  if (type === 1 || type === 2) body.type = type
  return body
}

/** 同步分类：`message` 是服务端本地化的 v10 文案，直接提示即可 */
export async function syncResourceSiteTypes(url: string) {
  return (await adminResourceCenterSyncTypes({ url })) as unknown as V11Data<
    ResourceHubCollectRef & { added: number; skipped: number; message: string }
  >
}

/** 自动配置 = 自动绑定（已绑定不覆盖，`bound` 含原有绑定）+ 自动补建播放器 */
export async function autoConfigResourceSite(url: string, type?: number) {
  return (await adminResourceCenterAutoConfig(typeBody(url, type))) as unknown as V11Data<
    ResourceHubCollectRef & { bound: number; total: number; players: string[]; players_added: number }
  >
}

export async function addResourceSiteTiming(url: string, hours: ResourceHubTimingHours) {
  return (await adminResourceCenterAddTiming({ url, hours })) as unknown as V11Data<
    ResourceHubCollectRef & { task: { id: number; name: string } }
  >
}

/** 进入资源库：服务端静默自动配置后返回 `collect_id`，调用方跳转远端浏览页 */
export async function quickCollectResourceSite(url: string, type?: number) {
  return (await adminResourceCenterQuickCollect(typeBody(url, type))) as unknown as V11Data<ResourceHubCollectRef>
}
