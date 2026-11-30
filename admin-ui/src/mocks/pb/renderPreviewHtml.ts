/** Mock：kit 同款 class + 打包 CSS，Shadow DOM 预览 */

import { KIT_PREVIEW_CSS } from './kitPreviewCss.generated'
import { renderMockBlockInner, resolveComponentId } from './mockBlockRender'
import { escapeHtml } from './demoContent'

export type MockPbBlock = {
  id: string
  component?: string
  label: string
  enabled: boolean
  props?: Record<string, unknown>
}

export type MockPreviewContext = {
  siteTitle?: string
  navLinks?: { label: string; url: string }[]
  primaryColor?: string
  bg?: string
  text?: string
}

function escapeAttr(s: string): string {
  return escapeHtml(s).replace(/'/g, '&#39;')
}

function blockHost(block: MockPbBlock, path: string, selectedPath?: string | null): string {
  const cid = resolveComponentId(block)
  const sel = selectedPath === path ? ' data-pb-selected="1"' : ''
  const inner = renderMockBlockInner(block)
  return `<div class="pb-block-host" data-pb-path="${path}" data-pb-id="${escapeAttr(block.id)}" data-pb-component="${escapeAttr(cid)}"${sel}>
  ${inner}
</div>`
}

export function renderPreviewHtml(
  blocks: MockPbBlock[],
  ctx: MockPreviewContext,
  rev: number,
  selectedPath?: string | null,
): { rev: number; html: string; css: string[] } {
  const enabled = blocks.filter((b) => b.enabled)
  const primary = ctx.primaryColor || '#fb7299'

  const nav = (ctx.navLinks || [])
    .map((l) => `<a class="pb-site-nav__link" href="#" style="margin-right:16px;color:var(--c-text-muted)">${escapeHtml(l.label)}</a>`)
    .join('')

  const body = enabled.length
    ? enabled.map((block, index) => blockHost(block, String(index), selectedPath)).join('')
    : `<div class="pb-empty-state" style="padding:48px;text-align:center;color:var(--c-text-muted)">从组件库拖入 kit 组件</div>`

  const html = `<div class="pb-mock-kit-root" style="--c-accent:${escapeAttr(primary)};--c-link-hover:${escapeAttr(primary)}">
  <header class="pb-preview-chrome" style="background:var(--c-surface);border-bottom:1px solid var(--c-surface-2);padding:10px 16px;display:flex;align-items:center;gap:12px">
    <strong style="color:var(--c-accent)">${escapeHtml(ctx.siteTitle || '演示站点')}</strong>
    <nav>${nav}</nav>
  </header>
  <div class="pbs-wrap pbs-main">${body}</div>
</div>`

  const cssOverride = `:host { display: block; min-height: 100%; }
.pb-mock-kit-root { min-height: 360px; }
`

  return { rev, html, css: [cssOverride + KIT_PREVIEW_CSS] }
}
