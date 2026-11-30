import { ref } from 'vue'
import { fetchTypeList, midLabel, type TypeRow } from '@/api/type'

export type TypePickerEntry = {
  id: number
  name: string
  mid: number
  depth: number
  parentId: number
  hasChildren: boolean
  /** 完整路径，供搜索与失效 ID 回显 */
  label: string
}

const listCache = new Map<string, Promise<TypeRow[]>>()

function cacheKey(mid?: number) {
  return mid != null && mid > 0 ? String(mid) : 'all'
}

export function loadTypePickerList(mid?: number): Promise<TypeRow[]> {
  const key = cacheKey(mid)
  let pending = listCache.get(key)
  if (!pending) {
    pending = fetchTypeList(mid != null && mid > 0 ? { mid } : undefined).then((res) => res.list || [])
    listCache.set(key, pending)
  }
  return pending
}

/** 扁平列表 + id → 条目索引（展示与失效 id 文案） */
export function buildTypePickerEntries(rows: TypeRow[], midFilter?: number): TypePickerEntry[] {
  const out: TypePickerEntry[] = []
  const walk = (nodes: TypeRow[], depth: number, prefix: string, parentId: number) => {
    for (const node of nodes) {
      if (midFilter != null && midFilter > 0 && Number(node.type_mid) !== midFilter) continue
      const base = String(node.type_name || '').trim()
      const label = prefix ? `${prefix}${base}` : base
      const id = Number(node.type_id)
      out.push({
        id,
        name: base,
        mid: Number(node.type_mid),
        depth,
        parentId,
        hasChildren: false,
        label,
      })
      if (node.children?.length) {
        walk(node.children, depth + 1, `${label} / `, id)
      }
    }
  }
  walk(rows, 0, '', 0)
  const childParentIds = new Set<number>()
  for (const e of out) {
    if (e.parentId > 0) {
      childParentIds.add(e.parentId)
    }
  }
  for (const e of out) {
    e.hasChildren = childParentIds.has(e.id)
  }
  return out
}

function reindexDepthInSubset(entries: TypePickerEntry[], index: Map<number, TypePickerEntry>): TypePickerEntry[] {
  const idSet = new Set(entries.map((e) => e.id))
  const depthOf = (entry: TypePickerEntry): number => {
    let depth = 0
    let pid = entry.parentId
    while (pid > 0 && idSet.has(pid)) {
      depth += 1
      const parent = index.get(pid)
      pid = parent?.parentId ?? 0
    }
    return depth
  }
  return entries.map((e) => {
    const depth = depthOf(e)
    const hasChildren = entries.some((c) => c.parentId === e.id)
    return { ...e, depth, hasChildren }
  })
}

export function joinTypeIdList(ids: string[]): string {
  return ids.filter((s) => s && s !== '0').join(',')
}

/** v10 theme[nav][id] 等逗号分隔分类 ID */
export function parseTypeIdList(raw: string | undefined): string[] {
  if (!raw || raw === '0') return []
  return String(raw)
    .split(/[,，\s]+/)
    .map((s) => s.trim())
    .filter((s) => s && s !== '0')
}

export function buildTypePickerIndex(entries: TypePickerEntry[]): Map<number, TypePickerEntry> {
  const map = new Map<number, TypePickerEntry>()
  for (const e of entries) {
    map.set(e.id, e)
  }
  return map
}

function entryMatchesKeyword(entry: TypePickerEntry, q: string): boolean {
  return (
    entry.name.toLowerCase().includes(q) ||
    entry.label.toLowerCase().includes(q) ||
    String(entry.id).includes(q) ||
    midLabel(entry.mid).toLowerCase().includes(q)
  )
}

/** 搜索时保留匹配项及其在 current 列表内的祖先，维持树形 */
export function filterTypePickerEntries(
  entries: TypePickerEntry[],
  keyword: string,
  index: Map<number, TypePickerEntry>,
): TypePickerEntry[] {
  const q = keyword.trim().toLowerCase()
  if (!q) return entries
  const idSet = new Set(entries.map((e) => e.id))
  const visible = new Set<number>()
  for (const e of entries) {
    if (!entryMatchesKeyword(e, q)) continue
    let cur: TypePickerEntry | undefined = e
    while (cur) {
      if (!idSet.has(cur.id)) break
      visible.add(cur.id)
      const pid = cur.parentId
      if (!pid || !idSet.has(pid)) break
      cur = index.get(pid)
    }
  }
  return entries.filter((e) => visible.has(e.id))
}

/** v10 主题配置弹层：视频 / 文章(小说) / 漫画 */
export const THEME_TYPE_PICKER_MIDS = [1, 2, 12] as const

export type ThemeTypePickerMid = (typeof THEME_TYPE_PICKER_MIDS)[number]

export function filterEntriesByMidTab(
  entries: TypePickerEntry[],
  index: Map<number, TypePickerEntry>,
  tab: 'all' | ThemeTypePickerMid,
): TypePickerEntry[] {
  if (tab === 'all') return entries
  const subset = entries.filter((e) => e.mid === tab)
  return reindexDepthInSubset(subset, index)
}

export function resolveThemeMidTab(
  typeId: string | number | undefined,
  index: Map<number, TypePickerEntry>,
): 'all' | ThemeTypePickerMid {
  const list = parseTypeIdList(typeId != null ? String(typeId) : '')
  const raw = list.length ? list[0] : typeId
  const n = Number(raw)
  if (!Number.isFinite(n) || n < 1) return 'all'
  const hit = index.get(n)
  if (hit && (THEME_TYPE_PICKER_MIDS as readonly number[]).includes(hit.mid)) {
    return hit.mid as ThemeTypePickerMid
  }
  return 'all'
}

export function useTypePickerTree(mid?: number) {
  const loading = ref(false)
  const entries = ref<TypePickerEntry[]>([])
  const index = ref(new Map<number, TypePickerEntry>())

  async function load() {
    loading.value = true
    try {
      const list = await loadTypePickerList(mid)
      entries.value = buildTypePickerEntries(list, mid)
      index.value = buildTypePickerIndex(entries.value)
    } finally {
      loading.value = false
    }
  }

  return { loading, entries, index, load }
}
