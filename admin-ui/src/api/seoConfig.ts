/**
 * SEO 推送的凭据与配额（v11 `config.seo` scope 的推送切片，阶段 13E）。
 *
 * 与 `api/seoPush.ts` 分工：那边是**推送任务**（列表/详情/创建），这边是**推送配置**
 * （自动推送开关、每日配额、百度站点与两家凭据）。
 *
 * 密钥口径（`SecretMask::MASK`，与 `config.ai`/`config.mail` 同一套）：
 * - 读取时 `baidu_token`/`bing_key` 回显**掩码串**；
 * - 保存时**掩码串原样提交 = 不修改**，提交空串 = 清空；
 * - 所以本模块负责把"掩码"翻译成"不改"，页面只管把输入框里的值交上来。
 *
 * 本模块只放取值/类型转换与数据获取，**不放展示文案**。
 */
import { http } from '@/adapters/http'

/** 与后端 `SecretMask::MASK` 一致 */
export const SEO_SECRET_MASK = '********'

/** 契约里 `daily_quota` 的取值范围（提交前自检用；文案在视图侧） */
export const SEO_DAILY_QUOTA_LIMIT = { min: 1, max: 100000 } as const

export type SeoPushConfig = {
  /** 自动推送开关（`POST /admin/seo-push` 之外的自动化总开关） */
  auto_push_enabled: boolean
  /** 每日推送配额 */
  daily_quota: number
  /** 百度站点（形如 https://example.com）；留空时后端回退为站点地址的协议+主机 */
  baidu_site: string
  /** 百度 Token（密钥：掩码回显） */
  baidu_token: string
  /** 百度快速收录 Token（密钥：掩码回显，#709） */
  baidufast_token: string
  /** Bing Key（密钥：掩码回显） */
  bing_key: string
}

type SeoConfigRaw = Record<string, unknown>

function normalize(raw: SeoConfigRaw): SeoPushConfig {
  return {
    auto_push_enabled: raw.auto_push_enabled === true || Number(raw.auto_push_enabled) === 1,
    daily_quota: Number(raw.daily_quota ?? 0),
    baidu_site: String(raw.baidu_site ?? ''),
    baidu_token: String(raw.baidu_token ?? ''),
    baidufast_token: String(raw.baidufast_token ?? ''),
    bing_key: String(raw.bing_key ?? ''),
  }
}

/** 站点地址 `config.site.url`（推送页横幅；百度站点留空时后端用它的协议+主机，#709） */
export async function fetchSiteUrl(): Promise<string> {
  const site = await http.get<{ url?: unknown }>('/admin/config/site')
  return String(site.url ?? '')
}

export async function fetchSeoPushConfig(): Promise<SeoPushConfig> {
  return normalize(await http.get<SeoConfigRaw>('/admin/config/seo'))
}

/**
 * 只提交推送切片这 6 个键（局部更新）。密钥为掩码串时不提交该键——
 * 那正是"保持原值"的约定。
 */
export async function saveSeoPushConfig(config: SeoPushConfig): Promise<void> {
  const body: Record<string, unknown> = {
    auto_push_enabled: config.auto_push_enabled,
    daily_quota: Number(config.daily_quota),
    baidu_site: config.baidu_site.trim(),
  }
  if (config.baidu_token !== SEO_SECRET_MASK) body.baidu_token = config.baidu_token
  if (config.baidufast_token !== SEO_SECRET_MASK) body.baidufast_token = config.baidufast_token
  if (config.bing_key !== SEO_SECRET_MASK) body.bing_key = config.bing_key
  await http.put('/admin/config/seo', body)
}
