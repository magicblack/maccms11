export type CompanionField = {
  key: string
  type: string
  label: string
  group?: string
  pair?: string
  help?: string
  required?: boolean
  mid?: number
  multiple?: boolean
  min?: number | null
  max?: number | null
  options?: { value: string; label: string }[]
}

export type CompanionPlugin = {
  slug: string
  name: string
  can_update: boolean
  schema: CompanionField[]
  values: Record<string, unknown>
}

export type CompanionTab = {
  id: string
  label: string
  slug: string
  canUpdate: boolean
  fields: CompanionField[]
}

const BUILTIN = ['basic', 'home', 'nav', 'other', 'page', 'seo', 'ads'] as const

export function isBuiltinThemeTab(id: string): boolean {
  return (BUILTIN as readonly string[]).includes(id)
}

export type CompanionSavePlan = 'theme' | 'plugin' | 'readonly'

/** 原有页签只写主题展示配置；配套页签只写插件配置；无写权限则不发插件 PUT。 */
export function companionSavePlan(tabId: string, canUpdate: boolean): CompanionSavePlan {
  if (isBuiltinThemeTab(tabId)) return 'theme'
  return canUpdate ? 'plugin' : 'readonly'
}

export type CompanionInnerBlock =
  | { id: string; kind: 'pair'; pair: string; fields: CompanionField[] }
  | { id: string; kind: 'media_rows'; field: CompanionField }
  | { id: string; kind: 'type_id'; field: CompanionField }
  | { id: string; kind: 'cal_pins'; field: CompanionField }
  | { id: string; kind: 'cal_channels'; field: CompanionField }
  | { id: string; kind: 'cal_exclude_vods'; field: CompanionField }
  | { id: string; kind: 'bool'; field: CompanionField }
  | { id: string; kind: 'int'; field: CompanionField }
  | { id: string; kind: 'text'; field: CompanionField }

export type CompanionFieldsetSection = {
  id: string
  legendKey: string
  blocks: CompanionInnerBlock[]
}

export type CompanionBlock = {
  id: string
  kind: 'fieldset'
  legendKey: string
  /** 扁平字段；有 sections 时作兜底/测试用扁平列表 */
  blocks: CompanionInnerBlock[]
  /** 内层小组（真 fieldset 卡片）；追剧日历用 */
  sections?: CompanionFieldsetSection[]
}

/** 同页 fieldset 分区 legend（不走 schema.group，避免拆顶栏配套 tab）。 */
export const COMPANION_SECTION_DOWNLOAD = 'views.tpl_config.theme.sections.companionDownload'
export const COMPANION_SECTION_SHORT_DRAMA = 'views.tpl_config.theme.sections.companionShortDrama'
export const COMPANION_SECTION_MIDNIGHT = 'views.tpl_config.theme.sections.companionMidnight'
export const COMPANION_SECTION_HOME = 'views.tpl_config.theme.sections.companionHomeSections'
export const COMPANION_SECTION_ADS = 'views.tpl_config.theme.sections.companionAds'
export const COMPANION_SECTION_AI = 'views.tpl_config.theme.sections.companionAi'
export const COMPANION_SECTION_OTHER = 'views.tpl_config.theme.sections.companionOther'
export const WATCH_CALENDAR_FIELDSET_LEGEND_KEY = 'views.tpl_config.theme.sections.watchCalendar'
export const WATCH_CALENDAR_SECTION_AUTO_KEY = 'views.tpl_config.theme.sections.watchCalendarAuto'
export const WATCH_CALENDAR_SECTION_PINS_KEY = 'views.tpl_config.theme.sections.watchCalendarPins'
export const WATCH_CALENDAR_SECTION_EXCLUDE_KEY = 'views.tpl_config.theme.sections.watchCalendarExclude'
export const WATCH_CALENDAR_SECTION_CHANNELS_KEY = 'views.tpl_config.theme.sections.watchCalendarChannels'

const WATCH_CALENDAR_AUTO_KEYS = new Set([
  'cal_auto_enabled',
  'cal_source_type_ids',
  'cal_exclude_type_ids',
  'cal_max_per_day',
])

type FieldsetBucketId =
  | 'download'
  | 'shortDrama'
  | 'midnight'
  | 'home'
  | 'ads'
  | 'ai'
  | 'watchCalendar'
  | 'other'

const FIELDSET_ORDER: FieldsetBucketId[] = [
  'download',
  'shortDrama',
  'midnight',
  'home',
  'ads',
  'ai',
  'watchCalendar',
  'other',
]

const FIELDSET_LEGEND: Record<FieldsetBucketId, string> = {
  download: COMPANION_SECTION_DOWNLOAD,
  shortDrama: COMPANION_SECTION_SHORT_DRAMA,
  midnight: COMPANION_SECTION_MIDNIGHT,
  home: COMPANION_SECTION_HOME,
  ads: COMPANION_SECTION_ADS,
  ai: COMPANION_SECTION_AI,
  watchCalendar: WATCH_CALENDAR_FIELDSET_LEGEND_KEY,
  other: COMPANION_SECTION_OTHER,
}

/** 按 key 语义归进同页 fieldset（kanjutheme configFields；其它插件未命中规则则进 other）。 */
export function companionFieldsetBucket(key: string): FieldsetBucketId {
  if (key.startsWith('apk_')) return 'download'
  if (key === 'short_drama_type_id') return 'shortDrama'
  if (key === 'midnight_type_id' || key.startsWith('midnight_eth_')) return 'midnight'
  if (key.startsWith('sec_') || key.startsWith('feed_') || key.startsWith('catalog_')) return 'home'
  if (key.startsWith('ad_')) return 'ads'
  if (key.startsWith('ai_') || key === 'hero_suggest_chips') return 'ai'
  if (key.startsWith('cal_')) return 'watchCalendar'
  return 'other'
}

function singleInner(field: CompanionField): CompanionInnerBlock {
  if (field.type === 'media_rows') return { id: field.key, kind: 'media_rows', field }
  if (field.type === 'type_id') return { id: field.key, kind: 'type_id', field }
  if (field.key === 'cal_pins' && field.type === 'string_list')
    return { id: field.key, kind: 'cal_pins', field }
  if (field.key === 'cal_channels' && field.type === 'string_list')
    return { id: field.key, kind: 'cal_channels', field }
  if (field.key === 'cal_exclude_vod_ids' && field.type === 'string_list')
    return { id: field.key, kind: 'cal_exclude_vods', field }
  if (field.type === 'bool') return { id: field.key, kind: 'bool', field }
  if (field.type === 'int') return { id: field.key, kind: 'int', field }
  return { id: field.key, kind: 'text', field }
}

/** schema.pair，或同前缀 `_title` + `_sub`（kanju 分区文案）。 */
function resolvePairId(field: CompanionField): string | undefined {
  if (field.pair && field.pair !== '') return field.pair
  if (field.key.endsWith('_title')) return `auto:${field.key.slice(0, -'_title'.length)}`
  if (field.key.endsWith('_sub')) return `auto:${field.key.slice(0, -'_sub'.length)}`
  return undefined
}

function isPairMate(a: CompanionField, b: CompanionField, pairId: string): boolean {
  if (a.pair && a.pair === pairId && b.pair === pairId) return true
  if (!pairId.startsWith('auto:')) return false
  const base = pairId.slice('auto:'.length)
  const keys = new Set([a.key, b.key])
  return keys.has(`${base}_title`) && keys.has(`${base}_sub`)
}

/** 把一组字段收成 inner blocks：pair 合成一行，其余单控。 */
function buildInnerBlocks(fields: CompanionField[]): CompanionInnerBlock[] {
  const out: CompanionInnerBlock[] = []
  const seenPair = new Set<string>()
  for (let i = 0; i < fields.length; i += 1) {
    const field = fields[i]!
    const pairId = resolvePairId(field)
    if (pairId) {
      if (seenPair.has(pairId)) continue
      const mates = fields.filter((item) => {
        const id = resolvePairId(item)
        return id === pairId && (item.pair === pairId || isPairMate(field, item, pairId) || item.key === field.key)
      })
      // 仅当能凑齐 title+sub（或 schema 显式 pair ≥2）才并排
      if (mates.length >= 2) {
        seenPair.add(pairId)
        out.push({ id: pairId, kind: 'pair', pair: pairId, fields: mates })
        continue
      }
    }
    out.push(singleInner(field))
  }
  return out
}

function watchCalendarSections(inner: CompanionInnerBlock[]): CompanionFieldsetSection[] {
  const auto: CompanionInnerBlock[] = []
  const channels: CompanionInnerBlock[] = []
  const pins: CompanionInnerBlock[] = []
  const exclude: CompanionInnerBlock[] = []
  const other: CompanionInnerBlock[] = []
  for (const block of inner) {
    if (block.kind === 'pair') {
      other.push(block)
      continue
    }
    const key = block.field.key
    if (WATCH_CALENDAR_AUTO_KEYS.has(key)) auto.push(block)
    else if (key === 'cal_channels') channels.push(block)
    else if (key === 'cal_pins') pins.push(block)
    else if (key === 'cal_exclude_vod_ids') exclude.push(block)
    else other.push(block)
  }
  const sections: CompanionFieldsetSection[] = []
  if (auto.length)
    sections.push({ id: 'auto', legendKey: WATCH_CALENDAR_SECTION_AUTO_KEY, blocks: auto })
  if (channels.length)
    sections.push({
      id: 'channels',
      legendKey: WATCH_CALENDAR_SECTION_CHANNELS_KEY,
      blocks: channels,
    })
  if (pins.length)
    sections.push({ id: 'pins', legendKey: WATCH_CALENDAR_SECTION_PINS_KEY, blocks: pins })
  if (exclude.length)
    sections.push({
      id: 'exclude',
      legendKey: WATCH_CALENDAR_SECTION_EXCLUDE_KEY,
      blocks: exclude,
    })
  if (other.length)
    sections.push({
      id: 'other',
      legendKey: WATCH_CALENDAR_FIELDSET_LEGEND_KEY,
      blocks: other,
    })
  return sections
}

/**
 * 整页配套字段一律收进 mac-layui-field（下载/短剧/午夜/首页分区/AI/追剧日历…；ad_* 桶保留但 kanju 已无广告字段）。
 * 不读 schema.group，避免拆顶栏配套 tab。广告统一走主题「广告设置」。
 */
export function companionBlocks(fields: CompanionField[]): CompanionBlock[] {
  const buckets = new Map<FieldsetBucketId, CompanionField[]>()
  for (const id of FIELDSET_ORDER) buckets.set(id, [])
  for (const field of fields) {
    const id = companionFieldsetBucket(field.key)
    buckets.get(id)!.push(field)
  }
  const out: CompanionBlock[] = []
  for (const id of FIELDSET_ORDER) {
    const list = buckets.get(id) ?? []
    if (list.length === 0) continue
    const inner = buildInnerBlocks(list)
    const block: CompanionBlock = {
      id: `fieldset:${id}`,
      kind: 'fieldset',
      legendKey: FIELDSET_LEGEND[id],
      blocks: inner,
    }
    if (id === 'watchCalendar') block.sections = watchCalendarSections(inner)
    out.push(block)
  }
  return out
}

/** 原有七个页签在前；配套分组在后。分组标题跨插件重复时加上插件名。 */
export function companionTabs(companions: CompanionPlugin[]): CompanionTab[] {
  const drafts: { slug: string; name: string; canUpdate: boolean; group: string; fields: CompanionField[] }[] = []
  for (const plugin of companions) {
    const byGroup = new Map<string, CompanionField[]>()
    for (const field of plugin.schema) {
      const group = field.group && field.group !== '' ? field.group : plugin.name
      const list = byGroup.get(group) ?? []
      list.push(field)
      byGroup.set(group, list)
    }
    for (const [group, fields] of byGroup) {
      drafts.push({ slug: plugin.slug, name: plugin.name, canUpdate: plugin.can_update, group, fields })
    }
  }
  const counts = new Map<string, number>()
  for (const row of drafts) counts.set(row.group, (counts.get(row.group) ?? 0) + 1)
  return drafts.map((row) => ({
    id: `c:${row.slug}:${row.group}`,
    label: (counts.get(row.group) ?? 0) > 1 ? `${row.name} · ${row.group}` : row.group,
    slug: row.slug,
    canUpdate: row.canUpdate,
    fields: row.fields,
  }))
}
