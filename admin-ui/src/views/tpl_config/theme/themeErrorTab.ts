import type { TplThemeTabKey } from './tplThemeFields'

/**
 * ：主题配置整页提交，422 的 `field`（如 `ads.vod_w.content`）按顶层分组落到哪个标签页。
 * 分组与 `tplThemeFields()` 各标签页的字段、以及各标签页里的表格组件（type/hotvod/topic、nav/allmenu/bnav/homemenu、ad_slots）一一对应。
 */
const GROUP_TAB: Record<string, TplThemeTabKey> = {
  logo: 'basic',
  lazy: 'basic',
  head: 'basic',
  foot: 'basic',
  contact: 'basic',
  site_card: 'basic',
  app_dl: 'basic',
  type: 'home',
  vod: 'home',
  hotvod: 'home',
  manga: 'home',
  art: 'home',
  live: 'home',
  topic: 'home',
  actor: 'home',
  rank: 'home',
  links: 'home',
  banner: 'home',
  play: 'page',
  show: 'page',
  playlink: 'page',
  badge: 'page',
  nav: 'nav',
  allmenu: 'nav',
  bnav: 'nav',
  homemenu: 'nav',
  color: 'other',
  gbook: 'other',
  user: 'other',
  seos: 'seo',
  ads: 'ads',
  ad_slots: 'ads',
}

export function themeTabForField(field: string | undefined | null): TplThemeTabKey | null {
  if (!field) return null
  const group = field.split('.')[0] ?? ''
  return Object.prototype.hasOwnProperty.call(GROUP_TAB, group) ? GROUP_TAB[group] : null
}
