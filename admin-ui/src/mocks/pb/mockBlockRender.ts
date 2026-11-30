import { kitMetaForComponent } from './kitCatalog.generated'
import {
  renderGenericList,
  renderRankList,
  renderSection,
  renderTopicList,
  renderVodCarousel,
  renderVodList,
} from './kitRealisticRender'
import { escapeHtml } from './demoContent'
import type { MockPbBlock } from './renderPreviewHtml'

export function resolveComponentId(block: MockPbBlock): string {
  if (block.component) return block.component
  if (block.id.startsWith('seed_')) {
    const parts = block.id.split('_')
    if (parts.length >= 3) return parts.slice(1, -1).join('_')
  }
  const m = /^(.+)_\d{10,}$/.exec(block.id)
  if (m) return m[1]
  return block.id
}

export function renderMockBlockInner(block: MockPbBlock): string {
  const cid = resolveComponentId(block)
  const meta = kitMetaForComponent(cid)
  const kind = (meta as { kind?: string } | undefined)?.kind || meta?.category || ''

  if (cid === 'vod_carousel' || cid === 'carousel-compact' || cid === 'carousel-fullbleed') {
    return renderVodCarousel(block)
  }
  if (cid === 'vod_list') {
    return renderVodList(block)
  }
  if (cid === 'section') {
    return renderSection(block)
  }
  if (cid === 'rank_list' || kind === 'rank') {
    return renderRankList(block)
  }
  if (cid === 'topic_list') {
    return renderTopicList(block)
  }
  if (cid.includes('vod') && (cid.includes('list') || kind === 'content')) {
    return renderVodList(block)
  }
  if (cid.includes('art_list') || cid.includes('manga_list')) {
    return renderGenericList(block, cid)
  }
  if (kind === 'carousel') {
    return renderVodCarousel(block)
  }
  if (kind === 'section' || kind === 'layout') {
    return renderSection(block)
  }

  return `<div class="pb-empty-state" style="padding:24px;text-align:center;color:var(--c-text-muted)">
    <code style="font-size:11px">${escapeHtml(cid)}</code>
    <div style="margin-top:8px">${escapeHtml(block.label)}</div>
  </div>`
}
