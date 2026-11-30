/**
 * v10 旧地址兼容层配置（阶段 19L）：`GET/PUT /admin/config/legacy`。
 *
 * 服务对象是 `api.php/{provide,receive,timming,monitor}` 这组字面量旧地址——
 * v10 资源站/采集客户端的 URL 在 v11 下继续可用。字段按落点拆给四个既有页面
 * （内容接入 ×2 块、监控设置、网站参数），本模块只放取值/回写，不放展示文案。
 *
 * 两条掩码语义（同 `provide.token_*` 的既定口径）：
 *   - 读取时 `receive_pass`/`monitor_cron_token` 非空值回显 `********`；
 *   - 提交 `********` 视为"未修改"，提交空串才是清空。
 */
import type { V11LegacyConfig } from '@/api/adminScopedConfig'
import { V11_SECRET_MASK } from '@/api/collectConfig'

export type { V11LegacyConfig }

export const LEGACY_TYPES = ['vod', 'art', 'actor', 'role', 'website', 'manga'] as const
export type LegacyType = (typeof LEGACY_TYPES)[number]

/** 页面要展示/编辑的 UI 形态（布尔转开关、密钥保留掩码判断所需的原串） */
export type LegacyProvideUi = {
  status: boolean
  charge: boolean
  auth: string
  datafilter: string
  /** v10 `api.<t>.imgurl`：供应接口图片前缀 */
  imgurl: string
  /** v10 `api.<t>.cachetime`：整页缓存秒数，0 不缓存 */
  cachetime: number
  /** v10 `api.<t>.pagesize`：默认每页条数 */
  pagesize: number
  /** v10 `api.<t>.typefilter`：分类白名单，逗号分隔 id（`MacTypePicker` 多选的取值形态）；role 恒为空串 */
  typefilter: string
}

/** 有分类白名单的类型及其分类模块 mid（v10 `configapi.html`：role 没有 typefilter） */
export const LEGACY_TYPEFILTER_MIDS: Partial<Record<LegacyType, number>> = {
  vod: 1,
  art: 2,
  actor: 8,
  website: 11,
  manga: 12,
}

export function fetchLegacyConfig(): Promise<V11LegacyConfig> {
  return import('@/api/adminScopedConfig').then(({ fetchAdminConfigScope }) =>
    fetchAdminConfigScope<V11LegacyConfig>('legacy'),
  )
}

export function saveLegacyConfig(body: Partial<V11LegacyConfig>): Promise<unknown> {
  return import('@/api/adminScopedConfig').then(({ saveAdminConfigScope }) =>
    saveAdminConfigScope('legacy', body),
  )
}

/** 从 scope 读出某一内容类型的 UI 行 */
export function legacyProvideRow(cfg: V11LegacyConfig, type: LegacyType): LegacyProvideUi {
  return {
    status: Boolean(cfg[`provide_status_${type}`]),
    charge: Boolean(cfg[`provide_charge_${type}`]),
    auth: String(cfg[`provide_auth_${type}`] ?? ''),
    datafilter: String(cfg[`datafilter_${type}`] ?? ''),
    imgurl: String(cfg[`imgurl_${type}`] ?? ''),
    cachetime: Number(cfg[`cachetime_${type}`] ?? 0),
    pagesize: Number(cfg[`pagesize_${type}`] ?? 20),
    typefilter: type in LEGACY_TYPEFILTER_MIDS ? typefilterString(cfg[`typefilter_${type}` as keyof V11LegacyConfig]) : '',
  }
}

function typefilterString(raw: unknown): string {
  return Array.isArray(raw) ? raw.map((id) => String(id)).join(',') : ''
}

/** 逗号分隔 id → 后端 `string_list`（去空白、丢空项） */
function typefilterList(value: string): string[] {
  return value
    .split(',')
    .map((id) => id.trim())
    .filter((id) => id !== '')
}

/** 差量回写某一内容类型的改动键（对比 loaded 快照，只提交变化了的） */
export function legacyProvidePatch(
  type: LegacyType,
  current: LegacyProvideUi,
  loaded: LegacyProvideUi,
  out: Record<string, unknown>,
): void {
  if (current.status !== loaded.status) out[`provide_status_${type}`] = current.status
  if (current.charge !== loaded.charge) out[`provide_charge_${type}`] = current.charge
  if (current.auth !== loaded.auth) out[`provide_auth_${type}`] = current.auth
  if (current.datafilter !== loaded.datafilter) out[`datafilter_${type}`] = current.datafilter
  if (current.imgurl !== loaded.imgurl) out[`imgurl_${type}`] = current.imgurl
  if (current.cachetime !== loaded.cachetime) out[`cachetime_${type}`] = Number(current.cachetime ?? 0)
  if (current.pagesize !== loaded.pagesize) out[`pagesize_${type}`] = Number(current.pagesize ?? 20)
  if (type in LEGACY_TYPEFILTER_MIDS && current.typefilter !== loaded.typefilter) {
    out[`typefilter_${type}`] = typefilterList(current.typefilter)
  }
}

/** 密钥字段：`********` = 不改（不进 patch）；空串 = 清空 */
export function legacySecretPatch(
  key: 'receive_pass' | 'monitor_cron_token',
  current: string,
  loaded: string,
  out: Record<string, unknown>,
): void {
  if (current === loaded) return
  if (current === V11_SECRET_MASK) return
  out[key] = current
}
