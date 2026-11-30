import { demoTopics, demoVods, escapeHtml, topicCardHtml, vodCardHtml } from './demoContent'
import type { MockPbBlock } from './renderPreviewHtml'

function numProp(block: MockPbBlock, key: string, fallback: number): number {
  const v = Number(block.props?.[key] ?? fallback)
  return Number.isFinite(v) ? v : fallback
}

function strProp(block: MockPbBlock, key: string, fallback: string): string {
  const v = block.props?.[key]
  return v != null && v !== '' ? String(v) : fallback
}

export function renderVodCarousel(block: MockPbBlock): string {
  const n = Math.min(6, Math.max(1, numProp(block, 'num', 6)))
  const items = demoVods(n)
  const slides = items
    .map(
      (vo, i) => `<a class="bili-feed__slide${i === 0 ? ' is-on' : ''}" href="#" data-i="${i}">
      <span class="pb-preview-demo-pic" style="display:block;width:100%;height:100%;min-height:280px;background:linear-gradient(135deg,#312e81,#be185d)"></span>
      <span class="bili-feed__cap">${escapeHtml(vo.vod_name)}</span>
    </a>`,
    )
    .join('')
  const dots = items
    .map((_, i) => `<button type="button" class="bili-feed__dot${i === 0 ? ' is-on' : ''}" data-i="${i}" aria-label="第${i + 1}张"></button>`)
    .join('')
  return `<div class="bili-feed__carousel pb-cf__carousel" data-pb-vc-root data-bili-banner aria-label="轮播">
  <div class="bili-feed__slides">${slides}</div>
  <div class="bili-feed__tools">
    <div class="bili-feed__dots" role="tablist">${dots}</div>
    <div class="bili-feed__btns">
      <button type="button" class="bili-feed__btn" data-dir="-1" aria-label="上一张">‹</button>
      <button type="button" class="bili-feed__btn" data-dir="1" aria-label="下一张">›</button>
    </div>
  </div>
</div>`
}

export function renderVodList(block: MockPbBlock): string {
  const render = strProp(block, 'render', 'grid')
  const n = numProp(block, 'num', 12)
  const list = demoVods(Math.min(n, 10))
  const coverCls = 'pb-cover pb-cover--poster-h'

  if (render === 'list') {
    const rows = list.map((vo) => `<div class="row-line"><a href="#">${escapeHtml(vo.vod_name)}</a></div>`).join('')
    return `<div class="rows">${rows}</div>`
  }
  if (render === 'slider' || render === 'filmstrip') {
    const cards = list.map((vo) => vodCardHtml(vo)).join('')
    return `<div class="${coverCls}"><div class="bili-scroll-row" style="display:flex;gap:10px;overflow-x:auto;padding:4px 0">${cards}</div></div>`
  }
  const cards = list.map((vo) => vodCardHtml(vo)).join('')
  return `<div class="bili-grid pb-vod-list ${coverCls}">${cards}</div>`
}

export function renderSection(block: MockPbBlock): string {
  const title = strProp(block, 'title', block.label || '分区')
  const variant = strProp(block, 'variant', 'plain')
  const showMore = block.props?.show_more !== false
  return `<section class="bili-sec${variant === 'card' ? ' bili-sec--card' : ''}">
  <h2 class="bili-sec__head">
    <span class="bili-sec__head-main">
      <span class="bili-sec__ico bili-sec__ico--type" aria-hidden="true"></span>
      <span class="bili-sec__title">${escapeHtml(title)}</span>
    </span>
    ${showMore ? '<a class="more" href="#">更多 ›</a>' : ''}
  </h2>
  <div class="bili-sec__body">
    ${renderVodList({ ...block, id: `${block.id}_inner`, label: title, props: { ...(block.props || {}), num: 8, render: 'grid' } })}
  </div>
</section>`
}

export function renderRankList(block: MockPbBlock): string {
  const n = Math.min(10, numProp(block, 'num', 5))
  const list = demoVods(n)
  const title = strProp(block, 'title', '本周排行')
  const rows = list
    .map(
      (vo, i) => {
        const rank = i + 1
        return `<li class="pb-rank-list__item${rank <= 3 ? ' is-top' : ''}">
      <a class="pb-rank-list__link" href="#" title="${escapeHtml(vo.vod_name)}">
        <span class="pb-rank-list__no" aria-hidden="true">${rank}</span>
        <span class="pb-rank-list__poster"><span class="pb-preview-demo-pic" style="display:block;width:56px;height:75px;border-radius:4px"></span></span>
        <span class="pb-rank-list__body">
          <span class="pb-rank-list__name">${escapeHtml(vo.vod_name)}</span>
          <span class="pb-rank-list__meta">${escapeHtml(vo.type_name)} · ${vo.vod_hits} 播放</span>
        </span>
      </a>
    </li>`
      },
    )
    .join('')
  return `<section class="pb-rank-list" data-component="rank_list">
  <h3 class="pb-rank-list__title">${escapeHtml(title)}</h3>
  <ol class="pb-rank-list__ol">${rows}</ol>
</section>`
}

export function renderTopicList(block: MockPbBlock): string {
  const n = Math.min(8, numProp(block, 'num', 6))
  const cards = demoTopics(n).map((t) => topicCardHtml(t)).join('')
  return `<div class="bili-grid pb-topic-list pb-cover pb-cover--poster-h">${cards}</div>`
}

export function renderGenericList(block: MockPbBlock, componentId: string): string {
  const n = numProp(block, 'num', 6)
  const list = demoVods(n)
  const cards = list.map((vo) => vodCardHtml(vo)).join('')
  return `<div class="pb-vod-list pb-cover pb-cover--poster-h">${cards}</div>`
}
