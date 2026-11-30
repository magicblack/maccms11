/** 自定义规则里的一个「分组」（旧版自定义规则页的一组名称/匹配/过滤） */
export type CjDiyRule = {
  name: string
  en_name: string
  rule: string
  html_rule: string
}

/**
 * 采集规则表单模型（字段与 `@/api/cj.ts` 的读写字段一一对应）。
 * 数值字段统一用短文本承载，类型转换由 api 层完成。
 */
export type CjEditModel = {
  nodeid: number
  name: string
  mid: number
  sourcecharset: string
  sourcetype: number
  urlpage: string
  pagesize_start: string
  pagesize_end: string
  /** 序号步进（v10 `par_num`，偏移分页 0,20,40… 填 20） */
  par_num: string
  url_contain: string
  url_except: string
  url_start: string
  url_end: string
  title_rule: string
  title_html_rule: string
  type_rule: string
  type_html_rule: string
  content_rule: string
  content_html_rule: string
  content_page_rule: number
  content_nextpage: string
  content_page_start: string
  content_page_end: string
  content_page: number
  coll_order: number
  customize_config: CjDiyRule[]
  /** 发布方案：目标字段 → 来源字段（`play_url` 可多个，其余至多一个） */
  program_map: Record<string, string[]>
  /** 发布方案：目标字段 → 处理函数 */
  program_convert: Record<string, string[]>
}

/**
 * 发布方案可映射的目标字段：
 * `type` 加后端入库条目字段 `CollectIngestService::ITEM_FIELDS`（两边要一致，后端以并集校验）。
 */
export const CJ_PROGRAM_TARGETS: Record<number, string[]> = {
  1: [
    'name', 'type', 'sub', 'en', 'letter', 'color', 'pic', 'pic_thumb', 'pic_slide', 'year', 'area', 'lang', 'remarks', 'actor', 'director', 'writer',
    'behind', 'content', 'blurb', 'tag', 'class', 'serial', 'total', 'isend', 'version', 'state', 'tv', 'weekday', 'pubdate', 'duration',
    'author', 'jumpurl', 'reurl', 'douban_id', 'douban_score', 'level', 'lock', 'copyright', 'points', 'points_play', 'points_down', 'trysee',
    'play_from', 'play_server', 'play_note', 'play_url', 'down_from', 'down_server', 'down_note', 'down_url', 'plot_name', 'plot_detail',
  ],
  2: [
    'name', 'type', 'sub', 'en', 'letter', 'color', 'pic', 'pic_thumb', 'pic_slide', 'remarks', 'title', 'note', 'content', 'author', 'from', 'blurb',
    'tag', 'class', 'jumpurl', 'level', 'lock', 'points', 'points_detail',
  ],
  12: [
    'name', 'type', 'sub', 'en', 'letter', 'color', 'pic', 'pic_thumb', 'pic_slide', 'remarks', 'content', 'author', 'from', 'blurb', 'tag', 'class',
    'serial', 'total', 'jumpurl', 'level', 'lock', 'points', 'points_detail', 'age_rating', 'play_from', 'play_url',
  ],
}

export const CJ_PROGRAM_CONVERT_OPTIONS = [
  { labelKey: 'views.cj.info.convertTrim', value: 'trim' },
  { labelKey: 'views.cj.info.convertStripTags', value: 'strip_tags' },
  { labelKey: 'views.cj.info.convertHtmlDecode', value: 'html_entity_decode' },
  { labelKey: 'views.cj.info.convertDate', value: 'date' },
]

export const CJ_CHARSET_OPTIONS = [
  { label: 'GBK', value: 'GBK' },
  { label: 'UTF-8', value: 'UTF-8' },
  { label: 'BIG5', value: 'BIG5' },
]

export const CJ_MID_OPTIONS = [
  { labelKey: 'views.cj.info.midVideo', value: 1 },
  { labelKey: 'views.cj.info.midArticle', value: 2 },
  { labelKey: 'views.cj.info.midManga', value: 12 },
]

export const CJ_SOURCE_TYPE_OPTIONS = [
  { labelKey: 'views.cj.info.sourceTypeSeq', value: 1 },
  { labelKey: 'views.cj.info.sourceTypeMulti', value: 2 },
  { labelKey: 'views.cj.info.sourceTypeSingle', value: 3 },
]

export const CJ_CONTENT_PAGE_RULE_OPTIONS = [
  { labelKey: 'views.cj.info.pageRuleAll', value: 1 },
  { labelKey: 'views.cj.info.pageRulePrevNext', value: 2 },
]

export const CJ_CONTENT_PAGE_OPTIONS = [
  { labelKey: 'views.cj.info.pageNoSplit', value: 0 },
  { labelKey: 'views.cj.info.pageBySource', value: 1 },
]

// v10 导入顺序：1=与目标站相同 2=与目标站相反，只保存、不影响采集顺序。
export const CJ_COLL_ORDER_OPTIONS = [
  { labelKey: 'views.cj.info.sameToSite', value: 1 },
  { labelKey: 'views.cj.info.oppositeToSite', value: 2 },
]

export function emptyCjModel(): CjEditModel {
  return {
    nodeid: 0,
    name: '',
    mid: 1,
    sourcecharset: 'UTF-8',
    sourcetype: 1,
    urlpage: '',
    pagesize_start: '1',
    pagesize_end: '1',
    par_num: '1',
    url_contain: '',
    url_except: '',
    url_start: '',
    url_end: '',
    title_rule: '',
    title_html_rule: '',
    type_rule: '',
    type_html_rule: '',
    content_rule: '',
    content_html_rule: '',
    content_page_rule: 1,
    content_nextpage: '',
    content_page_start: '',
    content_page_end: '',
    content_page: 1,
    coll_order: 2,
    customize_config: [],
    program_map: { name: ['title'], content: ['content'] },
    program_convert: {},
  }
}

function numText(value: unknown, fallback = 0): string {
  return String(value ?? fallback)
}

/** 详情回填：缺失字段回落为默认值，避免 undefined 进入受控输入 */
export function applyCjInfo(model: CjEditModel, info: Record<string, unknown>) {
  Object.assign(model, {
    nodeid: Number(info.nodeid || 0),
    name: String(info.name || ''),
    mid: Number(info.mid ?? 1),
    sourcecharset: String(info.sourcecharset || 'UTF-8'),
    sourcetype: Number(info.sourcetype ?? 1),
    urlpage: String(info.urlpage || ''),
    pagesize_start: numText(info.pagesize_start, 1),
    pagesize_end: numText(info.pagesize_end, 1),
    par_num: numText(info.par_num, 1),
    url_contain: String(info.url_contain || ''),
    url_except: String(info.url_except || ''),
    url_start: String(info.url_start || ''),
    url_end: String(info.url_end || ''),
    title_rule: String(info.title_rule || ''),
    title_html_rule: String(info.title_html_rule || ''),
    type_rule: String(info.type_rule || ''),
    type_html_rule: String(info.type_html_rule || ''),
    content_rule: String(info.content_rule || ''),
    content_html_rule: String(info.content_html_rule || ''),
    content_page_rule: Number(info.content_page_rule ?? 1),
    content_nextpage: String(info.content_nextpage || ''),
    content_page_start: String(info.content_page_start || ''),
    content_page_end: String(info.content_page_end || ''),
    content_page: Number(info.content_page ?? 1),
    // v10 编辑页对任何取值都显示「相反」选中，0（库缺省）同样按 2 显示。
    coll_order: Number(info.coll_order) === 1 ? 1 : 2,
    customize_config: diyRulesFromApi(info.customize_config),
    ...programFromApi(info.program_config),
  })
}

/** 发布方案回填：来源统一成列表，便于 `play_url` 多选与其余字段单选共用一个模型 */
export function programFromApi(raw: unknown): Pick<CjEditModel, 'program_map' | 'program_convert'> {
  const cfg = (raw || {}) as { map?: Record<string, unknown>; convert?: Record<string, unknown> }
  const programMap: Record<string, string[]> = {}
  for (const [target, source] of Object.entries(cfg.map || {})) {
    const list = (Array.isArray(source) ? source : [source]).filter((x): x is string => typeof x === 'string' && x !== '')
    if (list.length) programMap[target] = list
  }
  const programConvert: Record<string, string[]> = {}
  for (const [target, names] of Object.entries(cfg.convert || {})) {
    if (Array.isArray(names)) programConvert[target] = names.filter((x): x is string => typeof x === 'string')
  }
  return { program_map: programMap, program_convert: programConvert }
}

/** 发布方案提交：`play_url` 多个来源写成列表，其余取第一个；没映射的目标不提交处理函数 */
export function programToApi(model: Pick<CjEditModel, 'program_map' | 'program_convert'>) {
  const map: Record<string, string | string[]> = {}
  const convert: Record<string, string[]> = {}
  for (const [target, list] of Object.entries(model.program_map)) {
    const sources = (list || []).filter(Boolean)
    if (!sources.length) continue
    map[target] = target === 'play_url' && sources.length > 1 ? sources : sources[0]
    const names = model.program_convert[target] || []
    if (names.length) convert[target] = [...names]
  }
  return { map, convert }
}

/** 自定义规则回填：剔除非字符串值，避免脏数据进入受控输入 */
export function diyRulesFromApi(raw: unknown): CjDiyRule[] {
  if (!Array.isArray(raw)) return []
  return raw.map((row) => {
    const item = (row || {}) as Record<string, unknown>
    return {
      name: String(item.name || ''),
      en_name: String(item.en_name || ''),
      rule: String(item.rule || ''),
      html_rule: String(item.html_rule || ''),
    }
  })
}

export function emptyDiyRule(): CjDiyRule {
  return { name: '', en_name: '', rule: '', html_rule: '' }
}

/** 采集模块路由前缀（`/mac/<moduleKey>`），随菜单模块 id 走，不写死 */
export function cjRouteBase(moduleKey: unknown) {
  return `/mac/${String(moduleKey || '9')}`
}
