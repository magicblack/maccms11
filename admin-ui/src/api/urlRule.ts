/**
 * URL 规则（v11 `GET/PUT /admin/config/url_rule`，阶段 14 任务包 14E）。
 *
 * 契约说明（写进注释、不上页面）：十二个页型各一个伪静态模板字符串，
 * 占位符只接受白名单（见 openapi UrlRuleConfig）；阶段 19 RW 批次三起已接入
 * 兜底路由 / sitemap / 推送 canonical / 旧链 301，保存会真实改变前台路由。
 * 白名单与结构性校验在服务端做，违反返回 422，前端不重复实现校验。
 */
import { http } from '@/adapters/http'
import type { UrlRuleConfig } from '@/api/generated/models'
import { tr } from '@/api/i18nLabels'

export const URL_RULE_TYPES = [
  { key: 'vod', get label() { return tr('api.urlRule.vod') }, example: '/vod/{id}.html' },
  { key: 'art', get label() { return tr('api.urlRule.art') }, example: '/art/{id}.html' },
  { key: 'manga', get label() { return tr('api.urlRule.manga') }, example: '/manga/{id}.html' },
  { key: 'actor', get label() { return tr('api.urlRule.actor') }, example: '/actor/{id}.html' },
  { key: 'role', get label() { return tr('api.urlRule.role') }, example: '/role/{id}.html' },
  { key: 'topic', get label() { return tr('api.urlRule.topic') }, example: '/topic/{id}.html' },
  { key: 'website', get label() { return tr('api.urlRule.website') }, example: '/website/{id}.html' },
  { key: 'live', get label() { return tr('api.urlRule.live') }, example: '/live/{id}.html' },
  // 阶段 19 伪静态路由 RW-1 新增的四个页型
  { key: 'type', get label() { return tr('api.urlRule.type') }, example: '/type/{en}.html' },
  { key: 'play', get label() { return tr('api.urlRule.play') }, example: '/play/{id}/{sid}/{nid}.html' },
  { key: 'down', get label() { return tr('api.urlRule.down') }, example: '/down/{id}/{sid}/{nid}.html' },
  { key: 'manga_chapter', get label() { return tr('api.urlRule.mangaChapter') }, example: '/manga/{id}/{sid}/{nid}.html' },
] as const

/** RW-1 新增：各页型的 ID 编码方式（0=原样 / 1=ID 混淆 / 2=保留），整数枚举 */
export const URL_RULE_ID_MODES = [0, 1, 2] as const

/** RW-1 新增：`*_id_mode` 键名（页型 → 契约键） */
export const URL_RULE_ID_MODE_KEYS = [
  'vod', 'art', 'manga', 'actor', 'role', 'topic', 'website', 'live', 'type',
] as const

export type UrlRuleIdModeKey = (typeof URL_RULE_ID_MODE_KEYS)[number]

/** ID 混淆密钥（`encode_key`，≤100 字符）与混淆长度（`encode_len`，4–16） */
export const URL_RULE_ENCODE_KEYS = ['encode_key', 'encode_len'] as const

export type UrlRuleType = (typeof URL_RULE_TYPES)[number]['key']

export type UrlRuleUiConfig = Record<UrlRuleType, string>

/** UI 形状 → 请求体：清空为空串服务端会 422，空串跳过（保持原值）。 */
export function urlRuleUiToBody(ui: Partial<UrlRuleUiConfig>): Partial<UrlRuleConfig> {
  const body: Partial<UrlRuleConfig> = {}
  for (const { key } of URL_RULE_TYPES) {
    const value = ui[key]
    if (typeof value === 'string' && value.trim()) {
      body[key] = value.trim()
    }
  }
  return body
}

export async function fetchUrlRuleForUi(): Promise<UrlRuleUiConfig> {
  const raw = await http.get<UrlRuleConfig>('/admin/config/url_rule')
  const source = raw as unknown as Record<string, unknown>
  const ui = {} as UrlRuleUiConfig
  for (const { key } of URL_RULE_TYPES) {
    ui[key] = String(source[key] ?? '')
  }
  return ui
}

/**
 * 整组读取（含 RW-1 新增的 `*_id_mode` / `encode_key` / `encode_len`）。
 * 逐键形状校验（占位符白名单、清空为空串、取值越界、跨页型歧义）都在服务端，
 * 前端只负责如实提交与服务端报错回显。
 */
export async function fetchUrlRuleScope(): Promise<Record<string, unknown>> {
  return (await http.get<UrlRuleConfig>('/admin/config/url_rule')) as unknown as Record<string, unknown>
}

/** 只提交改动键的局部更新（局部更新语义：未提交的键保持原值） */
export async function saveUrlRulePatch(patch: Record<string, unknown>): Promise<void> {
  if (!Object.keys(patch).length) return
  await http.put<UrlRuleConfig>('/admin/config/url_rule', patch)
}

/** 保存 URL 规则。payload 形如 `{ url_rule: { vod: '/vod/{id}.html' } }`。 */
export async function saveUrlRuleFromUi(payload: Record<string, unknown>): Promise<null> {
  const ui = (payload.url_rule || {}) as Partial<UrlRuleUiConfig>
  const body = urlRuleUiToBody(ui)
  if (!Object.keys(body).length) return null
  await http.put<UrlRuleConfig>('/admin/config/url_rule', body)
  return null
}

export type { UrlRuleConfig }
