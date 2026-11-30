import type { PbBlock } from './types'

/** 预览 data-pb-path 前缀 → 站点壳组件（chrome fallback / region） */
export const CHROME_PATH_PREFIX: Record<string, string> = {
  sh: 'site_nav',
  ch: 'channel_strip',
  hero: 'header_decor',
  ft: 'site_footer',
  bn: 'bottom_nav',
}

export type PbChromeSelection = {
  path: string
  component: string
  props: Record<string, unknown>
}

export type PbPreviewSelection =
  | { kind: 'content'; blockId: string; path: string }
  | { kind: 'chrome'; chrome: PbChromeSelection }

function enabledList(blocks: PbBlock[] | undefined): PbBlock[] {
  return (blocks || []).filter((b) => b.enabled !== false)
}

/**
 * 按编译器 data-pb-path 下行：`顶层下标 / slotKey / 子下标 / …`
 * 例：`1/1/0/body/0` → columns → 右栏 → section → body → rank_list
 */
export function findBlockByPreviewPath(blocks: PbBlock[], path: string | null): PbBlock | null {
  if (!path) return null
  const parts = path.split('/').filter(Boolean)
  if (!parts.length) return null

  let list = enabledList(blocks)
  let current: PbBlock | null = null
  let i = 0
  while (i < parts.length) {
    const idxPart = parts[i]
    if (!/^\d+$/.test(idxPart)) return current
    current = list[Number(idxPart)] ?? null
    if (!current) return null
    i += 1
    if (i >= parts.length) return current
    const slotKey = parts[i]
    const slots = current.slots
    if (!slots || !Array.isArray(slots[slotKey])) {
      // 路径还有残余但无对应槽 — 选中当前容器
      return current
    }
    list = enabledList(slots[slotKey])
    i += 1
  }
  return current
}

/** 深度查找 block id，返回块与预览 path */
export function findBlockPathById(
  blocks: PbBlock[],
  id: string | null,
  prefix = '',
): { block: PbBlock; path: string } | null {
  if (!id) return null
  const list = enabledList(blocks)
  for (let i = 0; i < list.length; i++) {
    const b = list[i]
    const path = prefix === '' ? String(i) : `${prefix}/${i}`
    if (b.id === id) return { block: b, path }
    const slots = b.slots
    if (!slots) continue
    for (const [slotKey, children] of Object.entries(slots)) {
      if (!Array.isArray(children)) continue
      const hit = findBlockPathById(children, id, `${path}/${slotKey}`)
      if (hit) return hit
    }
  }
  return null
}

export function findBlockById(blocks: PbBlock[], id: string | null): PbBlock | null {
  return findBlockPathById(blocks, id)?.block ?? null
}

/** 不可变更新树中某 id 的块 */
export function mapBlockById(
  blocks: PbBlock[],
  id: string,
  fn: (b: PbBlock) => PbBlock,
): PbBlock[] {
  return blocks.map((b) => {
    if (b.id === id) return fn(b)
    if (!b.slots) return b
    const nextSlots: Record<string, PbBlock[]> = {}
    let changed = false
    for (const [k, children] of Object.entries(b.slots)) {
      if (!Array.isArray(children)) {
        nextSlots[k] = children as PbBlock[]
        continue
      }
      const mapped = mapBlockById(children, id, fn)
      nextSlots[k] = mapped
      if (mapped !== children) changed = true
    }
    return changed ? { ...b, slots: nextSlots } : b
  })
}

/** 从树中删除某 id（任意深度） */
export function removeBlockById(blocks: PbBlock[], id: string): PbBlock[] {
  const filtered = blocks.filter((b) => b.id !== id)
  return filtered.map((b) => {
    if (!b.slots) return b
    const nextSlots: Record<string, PbBlock[]> = {}
    let changed = false
    for (const [k, children] of Object.entries(b.slots)) {
      if (!Array.isArray(children)) {
        nextSlots[k] = children as PbBlock[]
        continue
      }
      const next = removeBlockById(children, id)
      nextSlots[k] = next
      if (next !== children) changed = true
    }
    return changed ? { ...b, slots: nextSlots } : b
  })
}

function findParentBlockById(blocks: PbBlock[], id: string, parent: PbBlock | null = null): PbBlock | null | undefined {
  for (const b of blocks) {
    if (b.id === id) return parent
    if (!b.slots) continue
    for (const children of Object.values(b.slots)) {
      if (!Array.isArray(children)) continue
      const hit = findParentBlockById(children, id, b)
      if (hit !== undefined) return hit
    }
  }
  return undefined
}

/**
 * 删除目标：列表是 section 壳里唯一子块时删整个 section，
 * 否则只删列表会留下空壳标题（如「专题推荐」），看起来像没删掉。
 */
export function deletionTargetId(blocks: PbBlock[], id: string): string {
  const parent = findParentBlockById(blocks, id)
  if (!parent || parent.component !== 'section') return id
  const childCount = Object.values(parent.slots || {}).reduce(
    (n, children) => n + (Array.isArray(children) ? children.length : 0),
    0,
  )
  return childCount <= 1 ? parent.id : id
}

/** content 顶层数字 path → block id（兼容旧调用） */
export function contentBlockIdForPath(blocks: PbBlock[], path: string | null): string | null {
  return findBlockByPreviewPath(blocks, path)?.id ?? null
}

export function contentPathForBlockId(blocks: PbBlock[], id: string | null): string | null {
  return findBlockPathById(blocks, id)?.path ?? null
}

export function chromeComponentForPath(path: string, componentAttr?: string | null): string | null {
  if (componentAttr) {
    const known = Object.values(CHROME_PATH_PREFIX)
    if (known.includes(componentAttr)) return componentAttr
    if (
      ['site_nav', 'channel_strip', 'header_decor', 'site_footer', 'bottom_nav', 'ads_grid', 'friend_links'].includes(
        componentAttr,
      )
    ) {
      return componentAttr
    }
  }
  const prefix = (path.split('/')[0] || '').toLowerCase()
  return CHROME_PATH_PREFIX[prefix] || null
}

export function isChromePreviewPath(path: string): boolean {
  const prefix = (path.split('/')[0] || '').toLowerCase()
  return prefix in CHROME_PATH_PREFIX
}

/**
 * 把预览 path（及可选 component）解析为内容块或 chrome 选中。
 * 嵌套 path（如 `1/1/0/body/0`）解析到里层块，不再回落到顶层 columns。
 */
/** 深度按 component 查找（预览 mid 错配时 path 对不上，仍尽量绑到本页同名块） */
export function findBlockByComponent(blocks: PbBlock[], component: string | null | undefined): PbBlock | null {
  if (!component) return null
  const list = enabledList(blocks)
  for (const b of list) {
    if ((b.component || '') === component) return b
    const slots = b.slots
    if (!slots) continue
    for (const children of Object.values(slots)) {
      if (!Array.isArray(children)) continue
      const hit = findBlockByComponent(children, component)
      if (hit) return hit
    }
  }
  return null
}

export function resolvePreviewSelection(
  blocks: PbBlock[],
  path: string,
  componentAttr?: string | null,
  existingChrome?: PbChromeSelection | null,
): PbPreviewSelection | null {
  const nested = findBlockByPreviewPath(blocks, path)
  if (nested) {
    // path 命中容器但 component 指向里层（如 section vs vod_list）时，优先同树内 component
    if (componentAttr && (nested.component || '') !== componentAttr) {
      const byComp = findBlockByComponent(blocks, componentAttr)
      if (byComp) {
        const resolved = findBlockPathById(blocks, byComp.id)
        return {
          kind: 'content',
          blockId: byComp.id,
          path: resolved?.path ?? path,
        }
      }
    }
    const resolved = findBlockPathById(blocks, nested.id)
    return {
      kind: 'content',
      blockId: nested.id,
      path: resolved?.path ?? path,
    }
  }

  // path 对不上（type/index mid 错配等）时按 component 回落
  if (componentAttr) {
    const byComp = findBlockByComponent(blocks, componentAttr)
    if (byComp) {
      const resolved = findBlockPathById(blocks, byComp.id)
      return {
        kind: 'content',
        blockId: byComp.id,
        path: resolved?.path ?? path,
      }
    }
  }

  const chromeComp = chromeComponentForPath(path, componentAttr)
  if (chromeComp) {
    const props =
      existingChrome && existingChrome.component === chromeComp ? { ...existingChrome.props } : {}
    return {
      kind: 'chrome',
      chrome: { path, component: chromeComp, props },
    }
  }

  return null
}
