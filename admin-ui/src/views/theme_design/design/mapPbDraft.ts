import type { PbBlock } from '@/views/theme_design/types'

/** 将草稿里的 slots 规范为 Record<slotKey, PbBlock[]>（兼容 columns 误存成二维数组）。 */
export function normalizePbSlots(raw: unknown): Record<string, PbBlock[]> | undefined {
  if (raw == null) return undefined

  // columns 偶发存成 [[{...}], [{...}]] —— 按列下标 0/1 还原
  if (Array.isArray(raw)) {
    const out: Record<string, PbBlock[]> = {}
    raw.forEach((col, idx) => {
      const children = Array.isArray(col) ? col : [col]
      const mapped = children
        .filter((row): row is Record<string, unknown> => typeof row === 'object' && row !== null)
        .map(mapPbBlockRow)
        .filter((b) => b.id)
      if (mapped.length) out[String(idx)] = mapped
    })
    return Object.keys(out).length ? out : undefined
  }

  if (typeof raw !== 'object') return undefined
  const out: Record<string, PbBlock[]> = {}
  for (const [slotKey, children] of Object.entries(raw as Record<string, unknown>)) {
    if (!Array.isArray(children)) continue
    const mapped = children
      .filter((row): row is Record<string, unknown> => typeof row === 'object' && row !== null)
      .map(mapPbBlockRow)
      .filter((b) => b.id)
    if (mapped.length) out[slotKey] = mapped
  }
  return Object.keys(out).length ? out : undefined
}

let loadedBlockSeq = 0

/** 草稿行常无 id；按组件名兜底会让同类块撞 id（删一个连带删全部同名块），故补唯一 id。 */
function loadedBlockId(row: Record<string, unknown>): string {
  if (row.id) return String(row.id)
  if (!row.component) return ''
  loadedBlockSeq += 1
  return `${String(row.component)}_load${loadedBlockSeq}`
}

export function mapPbBlockRow(row: Record<string, unknown>): PbBlock {
  const slots = normalizePbSlots(row.slots)
  const block: PbBlock = {
    id: loadedBlockId(row),
    component: row.component ? String(row.component) : undefined,
    label: String(row.label || row.component || ''),
    enabled: row.enabled !== false,
    props: (row.props as Record<string, unknown>) || {},
  }
  if (slots) block.slots = slots
  return block
}

function blockToApiPayload(b: PbBlock): Record<string, unknown> {
  const out: Record<string, unknown> = {
    id: b.id,
    component: b.component || b.id.replace(/_\d+$/, ''),
    label: b.label,
    enabled: b.enabled,
    props: b.props || {},
  }
  if (b.slots && Object.keys(b.slots).length) {
    const slots: Record<string, unknown[]> = {}
    for (const [k, children] of Object.entries(b.slots)) {
      if (!Array.isArray(children) || !children.length) continue
      slots[k] = children.map(blockToApiPayload)
    }
    if (Object.keys(slots).length) out.slots = slots
  }
  return out
}

export type PbPageRegions = Partial<Record<string, PbBlock[]>>

/** chrome path 组件 → draft region（不含 content 区组件） */
export const PB_CHROME_REGION: Record<string, string> = {
  site_nav: 'site_header',
  channel_strip: 'channel',
  header_decor: 'hero',
  site_footer: 'footer',
  bottom_nav: 'footer',
}

/** UI blocks → API homepage step payload */
export function uiBlocksToHomepagePayload(blocks: PbBlock[], regions?: PbPageRegions): Record<string, unknown> {
  return uiBlocksToPagePayloadWithRegions('index/index', blocks, regions)
}

/** API draft → UI blocks（指定路由的 content region） */
export function pageBlocksFromDraft(
  draft: Record<string, unknown> | undefined,
  route = 'index/index',
): PbBlock[] {
  if (!draft || typeof draft !== 'object') return []
  const pages = draft.pages as Record<string, unknown> | undefined
  const fromPages = pages?.[route] as Record<string, unknown> | undefined
  let src: Record<string, unknown> | null = fromPages || null
  if (!src && route === 'index/index') {
    const homepage = draft.homepage as Record<string, unknown> | undefined
    src = (homepage?.page as Record<string, unknown>) || null
  }
  if (!src) return []

  let raw: unknown[] = []
  if (Array.isArray(src.blocks)) raw = src.blocks
  else if (src.regions && typeof src.regions === 'object') {
    const regions = src.regions as Record<string, unknown>
    if (Array.isArray(regions.content)) raw = regions.content
  }

  return raw
    .filter((row): row is Record<string, unknown> => typeof row === 'object' && row !== null)
    .map(mapPbBlockRow)
    .filter((b) => b.id)
}

/** @deprecated 使用 pageBlocksFromDraft(draft, 'index/index') */
export function homepageBlocksFromDraft(draft: Record<string, unknown> | undefined): PbBlock[] {
  return pageBlocksFromDraft(draft, 'index/index')
}

export function uiBlocksToPagePayload(
  route: string,
  blocks: PbBlock[],
  regions?: PbPageRegions,
): Record<string, unknown> {
  return uiBlocksToPagePayloadWithRegions(route, blocks, regions)
}



/** 从草稿取出除 content 外的壳区域（供 chrome 点选回填 props） */
export function pageRegionsFromDraft(
  draft: Record<string, unknown> | undefined,
  route = 'index/index',
): PbPageRegions {
  if (!draft || typeof draft !== 'object') return {}
  const pages = draft.pages as Record<string, unknown> | undefined
  const fromPages = pages?.[route] as Record<string, unknown> | undefined
  let src: Record<string, unknown> | null = fromPages || null
  if (!src && route === 'index/index') {
    const homepage = draft.homepage as Record<string, unknown> | undefined
    src = (homepage?.page as Record<string, unknown>) || null
  }
  if (!src || !src.regions || typeof src.regions !== 'object') return {}
  const regions = src.regions as Record<string, unknown>
  const out: PbPageRegions = {}
  for (const key of ['site_header', 'hero', 'channel', 'footer', 'sidebar']) {
    const raw = regions[key]
    if (!Array.isArray(raw)) continue
    out[key] = raw
      .filter((row): row is Record<string, unknown> => typeof row === 'object' && row !== null)
      .map(mapPbBlockRow)
      .filter((b) => b.id)
  }
  return out
}

export function findChromeBlockInRegions(
  regions: PbPageRegions,
  component: string,
): PbBlock | null {
  const regionKey = PB_CHROME_REGION[component]
  if (!regionKey) return null
  const list = regions[regionKey] || []
  return list.find((b) => (b.component || '') === component) || null
}

/** 把 chrome 组件 props 写进 regions（空则新建块） */
export function upsertChromeBlockInRegions(
  regions: PbPageRegions,
  component: string,
  props: Record<string, unknown>,
): PbPageRegions {
  const regionKey = PB_CHROME_REGION[component]
  if (!regionKey) return regions
  const list = [...(regions[regionKey] || [])]
  const idx = list.findIndex((b) => (b.component || '') === component)
  if (idx >= 0) {
    list[idx] = {
      ...list[idx],
      props: { ...(list[idx].props || {}), ...props },
    }
  } else {
    list.push({
      id: `${component}_chrome`,
      component,
      label: component,
      enabled: true,
      props: { ...props },
    })
  }
  return { ...regions, [regionKey]: list }
}

export function uiBlocksToPagePayloadWithRegions(
  route: string,
  blocks: PbBlock[],
  regions?: PbPageRegions,
): Record<string, unknown> {
  const regionPayload: Record<string, unknown> = {
    content: blocks.map(blockToApiPayload),
  }
  if (regions) {
    for (const [key, list] of Object.entries(regions)) {
      if (key === 'content' || !list?.length) continue
      regionPayload[key] = list.map(blockToApiPayload)
    }
  }
  const payload: Record<string, unknown> = {
    page: {
      template: route,
      regions: regionPayload,
    },
  }
  if (route !== 'index/index') {
    payload.route = route
  }
  return payload
}
