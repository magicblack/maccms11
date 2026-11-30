/** 组件库缩略图标（对齐 v10 gjs-block__media 色条） */

const KIND_COLOR: Record<string, string> = {
  layout: '#60a5fa',
  carousel: '#f59e0b',
  hero: '#f59e0b',
  content: '#34d399',
  list: '#34d399',
  rank: '#a78bfa',
  detail: '#fb7185',
  play: '#f472b6',
  chrome: '#38bdf8',
  member: '#c084fc',
}

export function kindAccent(kind?: string, category?: string): string {
  const k = (kind || category || 'default').toLowerCase()
  if (KIND_COLOR[k]) return KIND_COLOR[k]
  if (k.includes('carousel')) return KIND_COLOR.carousel
  if (k.includes('list') || k.includes('content')) return KIND_COLOR.content
  return '#9aa3af'
}

export function blockThumbSvg(kind?: string, category?: string): string {
  const c = kindAccent(kind, category)
  return `<svg class="pb-block-thumb" viewBox="0 0 52 36" width="52" height="36" aria-hidden="true"><rect x="4" y="6" width="44" height="24" rx="4" fill="${c}" opacity="0.22"/><rect x="8" y="10" width="18" height="4" rx="1" fill="${c}"/><rect x="8" y="18" width="36" height="3" rx="1" fill="${c}" opacity="0.7"/><rect x="8" y="24" width="28" height="3" rx="1" fill="${c}" opacity="0.45"/></svg>`
}
