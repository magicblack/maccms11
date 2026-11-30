/**
 * 主题设计 / PB 本地 Mock（不依赖 MSW）。
 * 在后端尚无 themedesign OpenAPI 时，主题设计页本地预览用。
 */
import { renderPreviewHtml } from './renderPreviewHtml'
import { PB_DEFAULT_HOME_BLOCKS, PB_KIT_CATALOG } from './kitCatalog.generated'
import type {
  PageBuilderPage,
  PbBlock,
  PreviewHtmlPayload,
  PreviewHtmlResult,
  ThemeDesignDraft,
  ThemeDesignPage,
} from '@/views/theme_design/types'

const localDraft: ThemeDesignDraft = {
  theme: 'spike',
  step: 3,
  preset_id: 'preset-clean',
  header: { logo: '', title: '演示站点', chrome: 'site_nav' },
  nav: [
    { label: '首页', url: '/' },
    { label: '电影', url: '/vod/type/id/1.html' },
  ],
  nav_type_ids: ['1', '2'],
  colors: { primary: '#1677ff', bg: '#ffffff', text: '#1f1f1f', accent: '#4f46e5' },
  homepage_blocks: PB_DEFAULT_HOME_BLOCKS.map((b) => ({
    ...b,
    props: { ...(b.props || {}) },
  })),
}

let previewRev = 1

function cloneBlocks(blocks: PbBlock[]): PbBlock[] {
  return blocks.map((b) => ({ ...b, props: { ...(b.props || {}) } }))
}

export function getLocalThemeDesignPage(): ThemeDesignPage {
  return {
    title: '主题设计',
    theme: localDraft.theme,
    preview_url: '/',
    draft: { ...localDraft, homepage_blocks: cloneBlocks(localDraft.homepage_blocks || []) },
    themes: [
      { dir: 'spike', name: 'Spike', preset: 'preset-clean', active: true, designable: true },
      { dir: 'np2', name: 'NP2', preset: 'preset-np2', active: false, designable: true },
      { dir: 'site', name: 'Site', preset: 'preset-sidebar', active: false, designable: true },
    ],
    presets: [
      { id: 'preset-clean', label: '清爽单栏', desc: '顶栏 + 主内容', swatch: 'clean' },
      { id: 'preset-sidebar', label: '侧栏版式', desc: '左侧导航', swatch: 'sidebar' },
      { id: 'preset-np2', label: 'NP2', desc: '移动端优先', swatch: 'np2' },
    ],
    type_tree: [
      { id: '1', name: '电影', children: [{ id: '11', name: '动作片' }] },
      { id: '2', name: '电视剧' },
    ],
    step: localDraft.step,
  }
}

export function getLocalPageBuilderPage(): PageBuilderPage {
  return {
    title: '可视化搭建',
    theme: localDraft.theme,
    route: 'index/index',
    blocks: cloneBlocks(localDraft.homepage_blocks || []),
    kit: PB_KIT_CATALOG,
    preview_url: '/',
    draft: {
      header: localDraft.header,
      nav: localDraft.nav,
      colors: localDraft.colors,
    },
  }
}

export function saveLocalThemeDesignDraft(patch: Partial<ThemeDesignDraft>): ThemeDesignDraft {
  Object.assign(localDraft, patch)
  if (patch.homepage_blocks) {
    localDraft.homepage_blocks = cloneBlocks(patch.homepage_blocks)
  }
  previewRev += 1
  return { ...localDraft, homepage_blocks: cloneBlocks(localDraft.homepage_blocks || []) }
}

export function previewLocalHtml(payload: PreviewHtmlPayload): PreviewHtmlResult {
  if (payload.blocks?.length) {
    localDraft.homepage_blocks = cloneBlocks(payload.blocks)
  }
  previewRev += 1
  return renderPreviewHtml(
    localDraft.homepage_blocks || [],
    {
      siteTitle: payload.site_title ?? localDraft.header?.title,
      navLinks: payload.nav ?? localDraft.nav,
      primaryColor: payload.colors?.primary ?? localDraft.colors?.primary,
      bg: payload.colors?.bg ?? localDraft.colors?.bg,
      text: payload.colors?.text ?? localDraft.colors?.text,
    },
    previewRev,
    payload.selected_path,
  )
}

export function publishLocalThemeDesign(): { published_at: string } {
  return { published_at: new Date().toISOString() }
}

/** 开发环境：v11 联调时后端尚无 mac themedesign 路由 */
export function usePbLocalDevFallback(): boolean {
  return import.meta.env.DEV
}
