/**
 * 开发联调：把 SPA blocks 写入 mac10 ThemeDesign 草稿并刷新 td_preview URL。
 * 需同源 cookie（vite proxy xyadmin.php）+ 可选 VITE_MAC10_CSRF。
 */
import type { PbBlock } from './types'
import { absolutePreviewUrl } from '../design/v11SiteOrigin'
import { i18n } from '@/locales'

type Mac10Json = { code?: number; msg?: string; url?: string; preview_url?: string }

const ADMIN_BASE = () =>
  (import.meta.env.VITE_MAC10_ADMIN_BASE as string | undefined)?.replace(/\/$/, '') ||
  '/xyadmin.php/admin'

function csrfToken(): string {
  return (import.meta.env.VITE_MAC10_CSRF as string | undefined) || ''
}

function cacheBust(url: string): string {
  const sep = url.includes('?') ? '&' : '?'
  return `${url}${sep}_=${Date.now()}`
}

async function parseMac10Json(res: Response): Promise<Mac10Json> {
  const text = await res.text()
  const trimmed = text.trim()
  if (!trimmed) {
    throw new Error(i18n.global.t('views.theme_design.pageBuilder.mac10.emptyResponse'))
  }
  if (trimmed.startsWith('<')) {
    throw new Error(i18n.global.t('views.theme_design.pageBuilder.mac10.loginPage'))
  }
  try {
    return JSON.parse(trimmed) as Mac10Json
  } catch {
    throw new Error(i18n.global.t('views.theme_design.pageBuilder.mac10.notJson'))
  }
}

async function postMac10(path: string, body: Record<string, string>): Promise<Mac10Json> {
  const data = { ...body }
  const token = csrfToken()
  if (token) data.__token__ = token

  const res = await fetch(`${ADMIN_BASE()}${path}`, {
    method: 'POST',
    credentials: 'include',
    headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
    body: new URLSearchParams(data),
  })
  return parseMac10Json(res)
}

async function getMac10(path: string, query: Record<string, string>): Promise<Mac10Json> {
  const qs = new URLSearchParams(query)
  const res = await fetch(`${ADMIN_BASE()}${path}?${qs}`, { credentials: 'include' })
  return parseMac10Json(res)
}

/** preset-clean 首页壳：只替换 content，避免 save 清空 hero/channel */
const HOME_SHELL = {
  template: 'index/index',
  layout: 'base',
  page_type: 'home',
  layout_mod: 'home',
  regions: {
    site_header: [] as unknown[],
    hero: [
      {
        component: 'header_decor',
        props: { width: '100%', height: 72, image: '' },
      },
    ],
    channel: [
      {
        component: 'channel_strip',
        props: {
          compact: false,
          chip_limit: 11,
          show_icons: true,
          show_more: true,
          type_ids: [] as unknown[],
        },
      },
    ],
    content: [] as unknown[],
    sidebar: [] as unknown[],
    footer: [] as unknown[],
  },
}

function blockToMac10(b: PbBlock) {
  const comp = b.component || b.id.replace(/_\d{10,}$/, '').replace(/^seed_/, '')
  return {
    id: b.id,
    component: comp,
    enabled: b.enabled !== false,
    props: { ...(b.props || {}) },
  }
}

function buildPageJson(blocks: PbBlock[], route: string) {
  const enabled = blocks.filter((b) => b.enabled)
  const page = JSON.parse(JSON.stringify(HOME_SHELL)) as typeof HOME_SHELL & { template: string }
  page.template = route || 'index/index'
  page.regions.content = enabled.map(blockToMac10)
  return page
}

export function isMac10BridgeEnabled(): boolean {
  if (import.meta.env.VITE_PB_MAC10_BRIDGE === 'false') return false
  if (import.meta.env.VITE_PB_PREVIEW_MODE === 'shadow') return false
  return import.meta.env.DEV || import.meta.env.VITE_PB_MAC10_BRIDGE === 'true'
}

export async function saveMac10ContentBlocks(
  theme: string,
  route: string,
  blocks: PbBlock[],
): Promise<Mac10Json> {
  const page = buildPageJson(blocks, route)
  return postMac10('/theme_design/save_step', {
    theme,
    step: 'page',
    route: route || 'index/index',
    data: JSON.stringify(page),
  })
}

export async function fetchMac10PreviewUrl(theme: string, route: string): Promise<string> {
  const res = await getMac10('/theme_design/preview', {
    theme,
    route: route || 'index/index',
  })
  if (res.code === 1 && res.url) {
    // ：本函数只供搭建器画布使用，声明编辑模式（td_pb_edit=1）才会注入组件点选桥
    const url = String(res.url).replace(/&amp;/g, '&')
    return cacheBust(`${url}${url.includes('?') ? '&' : '?'}td_pb_edit=1`)
  }
  throw new Error(res.msg || i18n.global.t('views.theme_design.pageBuilder.mac10.previewFailed'))
}

export function fallbackPreviewUrl(theme: string): string {
  const path = `/?td_preview=1&td_theme=${encodeURIComponent(theme)}`
  return cacheBust(absolutePreviewUrl(path))
}
