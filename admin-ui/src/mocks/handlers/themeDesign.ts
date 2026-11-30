import { http } from 'msw'
import { macOk, withDelay } from '../utils'
import { renderPreviewHtml } from '../pb/renderPreviewHtml'
import { PB_DEFAULT_HOME_BLOCKS, PB_KIT_CATALOG } from '../pb/kitCatalog.generated'

const kit = PB_KIT_CATALOG

const draft = {
  theme: 'spike',
  step: 0,
  preset_id: 'preset-clean',
  header: { logo: '', title: '演示站点', chrome: 'site_nav' },
  nav: [{ label: '首页', url: '/' }, { label: '电影', url: '/vod/type/id/1.html' }],
  nav_type_ids: ['1', '2'],
  colors: { primary: '#1677ff', bg: '#ffffff', text: '#1f1f1f', accent: '#4f46e5' },
  homepage_blocks: PB_DEFAULT_HOME_BLOCKS.map((b) => ({ ...b, props: { ...(b.props || {}) } })),
}

let previewRev = 1

export const themeDesignHandlers = [
  http.get('/admin/spa/theme_design/design', async () => {
    await withDelay(60)
    return macOk({
      title: '主题设计',
      theme: draft.theme,
      preview_url: '/index.php?td_preview=1',
      draft,
      themes: [
        { dir: 'spike', name: 'Spike', preset: 'preset-clean', active: true, designable: true },
        { dir: 'np2', name: 'NP2', preset: 'preset-np2', active: false, designable: true },
        { dir: 'site', name: 'Site', preset: 'preset-sidebar', active: false, designable: true },
        { dir: 'default', name: '默认', active: false, designable: false },
      ],
      presets: [
        { id: 'preset-clean', label: '清爽单栏', desc: '顶栏 + 主内容', swatch: 'clean' },
        { id: 'preset-sidebar', label: '侧栏版式', desc: '左侧导航', swatch: 'sidebar' },
        { id: 'preset-np2', label: 'NP2', desc: '移动端优先', swatch: 'np2' },
      ],
      type_tree: [
        { id: '1', name: '电影', children: [{ id: '11', name: '动作片' }, { id: '12', name: '喜剧片' }] },
        { id: '2', name: '电视剧' },
        { id: '3', name: '动漫' },
      ],
      step: draft.step,
    })
  }),
  http.post('/admin/themedesign/saveDraft', async ({ request }) => {
    await withDelay(120)
    try {
      const body = (await request.json()) as Record<string, unknown>
      Object.assign(draft, body)
      if (Array.isArray(body.homepage_blocks)) {
        draft.homepage_blocks = body.homepage_blocks as typeof draft.homepage_blocks
      }
    } catch {
      /* form post */
    }
    previewRev += 1
    return macOk({ draft }, '草稿已保存')
  }),
  http.get('/admin/spa/theme_design/page_builder', async () => {
    await withDelay(60)
    return macOk({
      title: '可视化搭建',
      theme: draft.theme,
      route: 'index/index',
      blocks: draft.homepage_blocks,
      kit,
      preview_url: '/index.php?td_preview=1',
      draft: {
        header: draft.header,
        nav: draft.nav,
        colors: draft.colors,
      },
    })
  }),
  http.post('/admin/themedesign/previewHtml', async ({ request }) => {
    await withDelay(80)
    try {
      const body = (await request.json()) as {
        blocks?: typeof draft.homepage_blocks
        site_title?: string
        nav?: { label: string; url: string }[]
        colors?: { primary?: string; bg?: string; text?: string }
        selected_path?: string | null
      }
      const blocks = body.blocks ?? draft.homepage_blocks
      draft.homepage_blocks = blocks
      previewRev += 1
      const payload = renderPreviewHtml(
        blocks,
        {
          siteTitle: body.site_title ?? draft.header?.title,
          navLinks: body.nav ?? draft.nav,
          primaryColor: body.colors?.primary ?? draft.colors?.primary,
          bg: body.colors?.bg ?? draft.colors?.bg,
          text: body.colors?.text ?? draft.colors?.text,
        },
        previewRev,
        body.selected_path,
      )
      return macOk(payload)
    } catch {
      return macOk(renderPreviewHtml(draft.homepage_blocks, { siteTitle: draft.header?.title }, previewRev))
    }
  }),
  http.post('/admin/themedesign/publish', async () => {
    await withDelay(200)
    return macOk({ published_at: new Date().toISOString() }, '主题已发布')
  }),
]
