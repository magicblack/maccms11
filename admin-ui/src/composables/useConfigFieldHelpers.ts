import { get, set } from 'lodash-es'
import { WEBSITE_PARAM_WIRED_KEYS } from '@/api/websiteParamBindings'
import { URL_RULE_ID_MODE_KEYS, URL_RULE_TYPES } from '@/api/urlRule'
import { PAGE_CACHE_WARM_TYPES } from '@/api/pageCacheWarm'

export type ConfigSectionDef = {
  id: string
  label: string
  keys: string[]
}

/**
 * 字段控件类型。收窄成字面量联合，字段定义里的拼写错误（如 `'type-idz'`）会在 vue-tsc 报错，
 * 而不是运行时静默退回成纯文本框。新增控件类型要同时改这里与 SystemConfigFieldItem / SystemConfigFields。
 */
export type ConfigFieldType =
  | 'text'
  | 'input'
  | 'textarea'
  | 'number'
  | 'radio'
  | 'select'
  /** 可手填的下拉：选项只是候选，值可以是清单外的任意文本 */
  | 'autocomplete'
  | 'switch'
  | 'checkbox-group'
  | 'range'
  | 'upload'
  | 'type-ids'
  | 'template-pair'
  | 'template-settings'
  | 'publish-groups'
  | 'publish-permanent'
  | 'invite-reward'
  | 'page-cache-warm'
  | 'play-colors'
  | 'site-banner'
  | 'site-brand'
  | 'site-image'
  | 'weixin-keywords'

export type ConfigField = {
  key: string
  type: ConfigFieldType
  name: string
  /** 展示文案的 i18n key（components.configFields.*）；渲染边界（SystemConfigFields / SystemConfigFieldItem）经 t() 解析 */
  label: string
  /** 可选：透传到控件的 data-testid（自动化定位用） */
  testid?: string
  /**
   * 可选：从这一项起**另起一行**（默认两列自动流式排布）。用来对齐 v10 后台「哪些
   * 字段同一行」的分组：v10 是每个字段一行、只有少数成对同行，不打断的话会被自动
   * 配成别的对（如「注册赠分」被配走、「每 IP 限制」独自占一行），整行控件
   * （textarea / 复杂区块）前面也会留出空位。
   */
  newRow?: boolean
  section?: string
  options?: { label: string; value: string }[]
  min?: number
  max?: number
  rows?: number
  secret?: boolean
  /**
   * 可选：该字段在后端没有对应能力（或所在页的保存链路未接通）时置 true ——
   * 控件只读展示、不可编辑，避免"改了保存不上"被误认为已生效。
   */
  disabled?: boolean
  /** 字段提示文案的 i18n key */
  tip?: string
  /** 可选：透传到 a-input 的占位提示 */
  placeholder?: string
  /** @deprecated MacImageUpload 不再使用 flag，保留仅为旧字段定义兼容 */
  uploadFlag?: string
  /** 透传 MacImageUpload.layout：inline | card | tile */
  uploadLayout?: 'inline' | 'card' | 'tile'
  /** card 布局比例：logo | square | portrait | banner */
  uploadCardPreset?: 'logo' | 'square' | 'portrait' | 'banner'
  /** 透传 MacImageUpload.readOnlyPath */
  uploadReadOnlyPath?: boolean
  /** 透传 MacImageUpload.pathHoverPreview（inline 路径悬停大图） */
  uploadPathHoverPreview?: boolean
  /** 透传 MacImageUpload.pathAllowClear（false 可避免 affix 撑高） */
  uploadPathAllowClear?: boolean
  rangeStart?: string
  rangeEnd?: string
  /** 选项来自页面 meta（如 templates / editors） */
  optionsMetaKey?: string
  /** template-pair：模板目录键 */
  templateKey?: string
  /** template-pair：HTML 目录键 */
  htmlDirKey?: string
  /** publish-permanent：文字 / URL 键 */
  textKey?: string
  urlKey?: string
  /** publish-groups：UI 数组在 config 中的路径 */
  groupsKey?: string
  /** select：允许清空（如手机独立模板包） */
  allowClear?: boolean
  /** select：多选（值存 string[]，与 checkbox-group 同形） */
  multiple?: boolean
  /** type-ids：只允许选这个模块（`type.mid`）的分类，对齐后端消费方实际认的模块 */
  typeMid?: number
  /** type-ids：后端允许整串等于它的保留字（如 rank 的 `parent`），不当作无效 id 回显 */
  typeSentinels?: string[]
}

/** 网站参数里走 PUT /admin/config/template，不进 site scope payload */
export const SITE_TEMPLATE_UI_KEYS = new Set([
  'site.template_dir',
  'site.mob_template_dir',
  'site.html_dir',
  'site.mob_html_dir',
  'site.mob_ads_dir',
])

/** 勾选值归一化。旧版 maccms 常把单字母规则存成连写字符串（如 abch）。 */
export function checkboxVal(val: unknown, options?: { value: string }[]): string[] {
  if (Array.isArray(val)) return val.map(String)
  if (val == null || val === '') return []
  const s = String(val)
  if (s.includes(',') || s.includes('|') || /\s/.test(s)) {
    return s.split(/[,|\s]+/).filter(Boolean)
  }
  const singleLetterOpts = options?.length && options.every((o) => String(o.value).length === 1)
  if (singleLetterOpts && /^[a-z]+$/i.test(s)) {
    return s.split('')
  }
  return [s]
}

export function fieldsToPayload(config: Record<string, unknown>, fields: ConfigField[]) {
  const payload: Record<string, unknown> = {}
  for (const field of fields) {
    if (field.type === 'template-settings' || SITE_TEMPLATE_UI_KEYS.has(field.key)) {
      continue
    }
    if (field.type === 'template-pair') {
      if (field.templateKey) set(payload, field.templateKey, get(config, field.templateKey) ?? '')
      if (field.htmlDirKey) set(payload, field.htmlDirKey, get(config, field.htmlDirKey) ?? '')
      continue
    }
    if (field.type === 'publish-permanent') {
      if (field.textKey) set(payload, field.textKey, get(config, field.textKey) ?? '')
      if (field.urlKey) set(payload, field.urlKey, get(config, field.urlKey) ?? '')
      continue
    }
    if (field.type === 'publish-groups') {
      const groupsKey = field.groupsKey || 'site.publish_groups_ui'
      const groups = get(config, groupsKey)
      set(payload, 'site.publish_groups_ui', Array.isArray(groups) ? groups : [])
      continue
    }
    const val = get(config, field.key)
    if (field.type === 'checkbox-group' || (field.type === 'select' && field.multiple)) {
      set(payload, field.key.replace(/\.\[\]$/, ''), checkboxVal(val, field.options))
    } else if (field.type === 'switch') {
      set(payload, field.key, val === '1' || val === 1 ? '1' : '0')
    } else {
      set(payload, field.key, val ?? '')
    }
  }
  return payload
}

export const SEO_MODULES = [
  { key: 'vod', label: 'components.configFields.vodIndex', route: 'vod/index' },
  { key: 'art', label: 'components.configFields.artIndex', route: 'art/index' },
  { key: 'actor', label: 'components.configFields.actorIndex', route: 'actor/index' },
  { key: 'role', label: 'components.configFields.roleIndex', route: 'role/index' },
  { key: 'plot', label: 'components.configFields.plotIndex', route: 'plot/index' },
  { key: 'website', label: 'components.configFields.urlIndex', route: 'website/index' },
] as const

export const PLAY_FIELDS: ConfigField[] = [
  { key: 'play.width', name: 'play[width]', label: 'components.configFields.playerWidth', type: 'text' },
  { key: 'play.height', name: 'play[height]', label: 'components.configFields.playerHeight', type: 'text' },
  { key: 'play.widthmob', name: 'play[widthmob]', label: 'components.configFields.mobileWidth', type: 'text' },
  { key: 'play.heightmob', name: 'play[heightmob]', label: 'components.configFields.mobileHeight', type: 'text' },
  { key: 'play.widthpop', name: 'play[widthpop]', label: 'components.configFields.popupWidth', type: 'text' },
  { key: 'play.heightpop', name: 'play[heightpop]', label: 'components.configFields.popupHeight', type: 'text' },
  { key: 'play.second', name: 'play[second]', label: 'components.configFields.preloadTime', type: 'text', tip: 'components.configFields.unitSecondTip' },
  { key: 'play.prestrain', name: 'play[prestrain]', label: 'components.configFields.preloadTip', type: 'text' },
  { key: 'play.buffer', name: 'play[buffer]', label: 'components.configFields.bufferTip', type: 'text' },
  { key: 'play.parse', name: 'play[parse]', label: 'components.configFields.parseAddress', type: 'text' },
  { key: 'play.autofull', name: 'play[autofull]', label: 'components.configFields.playAutofull', type: 'radio', options: [{ label: 'components.configFields.close', value: '0' }, { label: 'components.configFields.open', value: '1' }] },
  { key: 'play.showtop', name: 'play[showtop]', label: 'components.configFields.headerSwitch', type: 'radio', options: [{ label: 'components.configFields.close', value: '0' }, { label: 'components.configFields.open', value: '1' }] },
  { key: 'play.showlist', name: 'play[showlist]', label: 'components.configFields.listSwitch', type: 'radio', options: [{ label: 'components.configFields.close', value: '0' }, { label: 'components.configFields.open', value: '1' }] },
  { key: 'play.flag', name: 'play[flag]', label: 'components.configFields.playerFile', type: 'radio', options: [{ label: 'components.configFields.localPlayer', value: '0' }], tip: 'components.configFields.legacyOnlyKeepLocalPlayerOptionTip' },
  {
    key: 'play.colors',
    name: 'play[colors]',
    label: 'components.configFields.colorsValue',
    type: 'play-colors',
    tip: 'components.configFields.playColorsTip',
    newRow: true,
  },
]

export const COLLECT_MODULES = [
  { key: 'vod', label: 'components.configFields.vod' },
  { key: 'art', label: 'components.configFields.art' },
  { key: 'actor', label: 'components.configFields.actor' },
  { key: 'role', label: 'components.configFields.role' },
  { key: 'website', label: 'components.configFields.url' },
  { key: 'comment', label: 'components.configFields.comment' },
  { key: 'manga', label: 'components.configFields.manga' },
  { key: 'words', label: 'components.configFields.synonym' },
] as const

const collectOnOff = [
  { label: 'components.configFields.close', value: '0' },
  { label: 'components.configFields.open', value: '1' },
]

const collectStatusOpts = [
  { label: 'components.configFields.unAudit', value: '0' },
  { label: 'components.configFields.doneAudit', value: '1' },
]

/** 入库/二更字段勾选（对齐 v10 configcollect.html） */
const COLLECT_RULE_OPTIONS: Record<string, { inrule: { label: string; value: string }[]; uprule: { label: string; value: string }[] }> = {
  vod: {
    inrule: [
      { value: 'a', label: 'components.configFields.name' },
      { value: 'b', label: 'components.configFields.category' },
      { value: 'c', label: 'components.configFields.year' },
      { value: 'd', label: 'components.configFields.area' },
      { value: 'e', label: 'components.configFields.language' },
      { value: 'f', label: 'components.configFields.actor' },
      { value: 'g', label: 'components.configFields.director' },
      { value: 'h', label: 'components.configFields.doubanId' },
    ],
    uprule: [
      { value: 'a', label: 'components.configFields.playAddress' },
      { value: 'b', label: 'components.configFields.downloadAddress' },
      { value: 'c', label: 'components.configFields.serializing' },
      { value: 'd', label: 'components.configFields.remark' },
      { value: 'e', label: 'components.configFields.director' },
      { value: 'f', label: 'components.configFields.actor' },
      { value: 'g', label: 'components.configFields.year' },
      { value: 'h', label: 'components.configFields.area' },
      { value: 'i', label: 'components.configFields.language' },
      { value: 'j', label: 'components.configFields.image' },
      { value: 'k', label: 'components.configFields.content' },
      { value: 'l', label: 'TAG' },
      { value: 'm', label: 'components.configFields.subtitle' },
      { value: 'n', label: 'components.configFields.extendCategory' },
      { value: 'o', label: 'components.configFields.screenwriter' },
      { value: 'p', label: 'components.configFields.version' },
      { value: 'q', label: 'components.configFields.resourceCategory' },
      { value: 'r', label: 'components.configFields.intro' },
      { value: 's', label: 'components.configFields.tvStation' },
      { value: 't', label: 'components.configFields.cycle' },
      { value: 'u', label: 'components.configFields.totalEpisodeCount' },
      { value: 'v', label: 'components.configFields.completed' },
      { value: 'w', label: 'components.configFields.episodesPlot' },
    ],
  },
  art: {
    inrule: [
      { value: 'a', label: 'components.configFields.name' },
      { value: 'b', label: 'components.configFields.category' },
    ],
    uprule: [
      { value: 'a', label: 'components.configFields.content' },
      { value: 'b', label: 'components.configFields.author' },
      { value: 'c', label: 'components.configFields.source' },
      { value: 'd', label: 'components.configFields.image' },
      { value: 'e', label: 'TAG' },
      { value: 'f', label: 'components.configFields.intro' },
    ],
  },
  actor: {
    inrule: [
      { value: 'a', label: 'components.configFields.actorName' },
      { value: 'b', label: 'components.configFields.gender' },
      { value: 'c', label: 'components.configFields.category' },
    ],
    uprule: [
      { value: 'a', label: 'components.configFields.content' },
      { value: 'b', label: 'components.configFields.intro' },
      { value: 'c', label: 'components.configFields.remark' },
      { value: 'd', label: 'components.configFields.work' },
      { value: 'e', label: 'components.configFields.image' },
    ],
  },
  role: {
    inrule: [
      { value: 'a', label: 'components.configFields.roleName' },
      { value: 'b', label: 'components.configFields.relatedVodOrDoubanId' },
      { value: 'c', label: 'components.configFields.actorName' },
      { value: 'd', label: 'components.configFields.director' },
    ],
    uprule: [
      { value: 'a', label: 'components.configFields.content' },
      { value: 'b', label: 'components.configFields.remark' },
      { value: 'c', label: 'components.configFields.image' },
    ],
  },
  website: {
    inrule: [
      { value: 'a', label: 'components.configFields.name' },
      { value: 'b', label: 'components.configFields.category' },
      { value: 'c', label: 'components.configFields.redirectUrl' },
    ],
    uprule: [
      { value: 'a', label: 'components.configFields.content' },
      { value: 'b', label: 'components.configFields.intro' },
      { value: 'c', label: 'components.configFields.remark' },
      { value: 'd', label: 'components.configFields.redirectUrl' },
      { value: 'e', label: 'components.configFields.image' },
    ],
  },
  comment: {
    inrule: [
      { value: 'a', label: 'components.configFields.relatedNameOrDoubanId' },
      { value: 'b', label: 'components.configFields.commentContent' },
      { value: 'c', label: 'components.configFields.commentNickname' },
    ],
    uprule: [],
  },
  manga: {
    inrule: [
      { value: 'a', label: 'components.configFields.name' },
      { value: 'b', label: 'components.configFields.category' },
    ],
    uprule: [{ value: 'a', label: 'components.configFields.playAddress' }],
  },
}

export function collectModuleFields(module: string): ConfigField[] {
  if (module === 'words') {
    return [
      { key: 'collect.vod.namewords', name: 'collect[vod][namewords]', label: 'components.configFields.vodNameSynonym', type: 'textarea', rows: 6, tip: 'components.configFields.collectVodNamewordsTip' },
      { key: 'collect.vod.thesaurus', name: 'collect[vod][thesaurus]', label: 'components.configFields.vodDetailSynonym', type: 'textarea', rows: 6 },
      { key: 'collect.vod.playerwords', name: 'collect[vod][playerwords]', label: 'components.configFields.vodPlayerSynonym', type: 'textarea', rows: 4 },
      { key: 'collect.vod.areawords', name: 'collect[vod][areawords]', label: 'components.configFields.vodAreaSynonym', type: 'textarea', rows: 4 },
      { key: 'collect.vod.langwords', name: 'collect[vod][langwords]', label: 'components.configFields.vodLanguageSynonym', type: 'textarea', rows: 4 },
      { key: 'collect.vod.words', name: 'collect[vod][words]', label: 'components.configFields.collectVodWords', type: 'textarea', rows: 4 },
      { key: 'collect.art.thesaurus', name: 'collect[art][thesaurus]', label: 'components.configFields.artDetailSynonym', type: 'textarea', rows: 4 },
      { key: 'collect.art.words', name: 'collect[art][words]', label: 'components.configFields.collectArtWords', type: 'textarea', rows: 4 },
      { key: 'collect.actor.thesaurus', name: 'collect[actor][thesaurus]', label: 'components.configFields.actorDetailSynonym', type: 'textarea', rows: 4 },
      { key: 'collect.actor.words', name: 'collect[actor][words]', label: 'components.configFields.collectActorWords', type: 'textarea', rows: 4 },
      { key: 'collect.role.thesaurus', name: 'collect[role][thesaurus]', label: 'components.configFields.roleDetailSynonym', type: 'textarea', rows: 4 },
      { key: 'collect.role.words', name: 'collect[role][words]', label: 'components.configFields.collectRoleWords', type: 'textarea', rows: 4 },
      { key: 'collect.website.thesaurus', name: 'collect[website][thesaurus]', label: 'components.configFields.urlDetailSynonym', type: 'textarea', rows: 4 },
      { key: 'collect.website.words', name: 'collect[website][words]', label: 'components.configFields.collectWebsiteWords', type: 'textarea', rows: 4 },
      { key: 'collect.comment.thesaurus', name: 'collect[comment][thesaurus]', label: 'components.configFields.commentSynonym', type: 'textarea', rows: 4 },
      { key: 'collect.comment.words', name: 'collect[comment][words]', label: 'components.configFields.collectCommentWords', type: 'textarea', rows: 4 },
      { key: 'collect.words', name: 'collect[words]', label: 'components.configFields.globalSynonymLib', type: 'textarea', rows: 8, tip: 'components.configFields.collectVodNamewordsTip' },
    ]
  }

  const prefix = `collect.${module}`
  const rules = COLLECT_RULE_OPTIONS[module] || { inrule: [], uprule: [] }
  const fields: ConfigField[] = [
    { key: `${prefix}.status`, name: `collect[${module}][status]`, label: 'components.configFields.dataStatus', type: 'radio', options: collectStatusOpts },
  ]

  if (module !== 'manga' && module !== 'comment') {
    fields.push(
      { key: `${prefix}.hits_start`, name: `collect[${module}][hits_start]`, label: 'components.configFields.randomHitsCountStart', type: 'text' },
      { key: `${prefix}.hits_end`, name: `collect[${module}][hits_end]`, label: 'components.configFields.randomHitsCountEnd', type: 'text' },
    )
  }
  if (module !== 'manga') {
    fields.push(
      { key: `${prefix}.updown_start`, name: `collect[${module}][updown_start]`, label: 'components.configFields.randomUpDownStart', type: 'text' },
      { key: `${prefix}.updown_end`, name: `collect[${module}][updown_end]`, label: 'components.configFields.randomUpDownEnd', type: 'text' },
    )
  }
  if (module !== 'manga' && module !== 'comment') {
    fields.push(
      { key: `${prefix}.score`, name: `collect[${module}][score]`, label: 'components.configFields.randomScore', type: 'radio', options: collectOnOff },
    )
  }
  if (module !== 'comment') {
    fields.push(
      { key: `${prefix}.pic`, name: `collect[${module}][pic]`, label: 'components.configFields.autoSyncImage', type: 'radio', options: collectOnOff },
    )
  }
  if (module === 'vod' || module === 'art') {
    fields.push(
      { key: `${prefix}.tag`, name: `collect[${module}][tag]`, label: 'components.configFields.autoGenerateTag', type: 'radio', options: collectOnOff },
    )
  }
  if (module === 'vod') {
    fields.push(
      { key: `${prefix}.class_filter`, name: `collect[vod][class_filter]`, label: 'components.configFields.extendCategoryOptimize', type: 'radio', options: collectOnOff },
      { key: `${prefix}.psename`, name: `collect[vod][psename]`, label: 'components.configFields.nameSynonymReplace', type: 'radio', options: collectOnOff },
      { key: `${prefix}.psernd`, name: `collect[vod][psernd]`, label: 'components.configFields.detailRandomWords', type: 'radio', options: collectOnOff },
      { key: `${prefix}.psesyn`, name: `collect[vod][psesyn]`, label: 'components.configFields.detailSynonymReplace', type: 'radio', options: collectOnOff },
      { key: `${prefix}.pseplayer`, name: `collect[vod][pseplayer]`, label: 'components.configFields.playerSynonym', type: 'radio', options: collectOnOff },
      { key: `${prefix}.psearea`, name: `collect[vod][psearea]`, label: 'components.configFields.areaSynonym', type: 'radio', options: collectOnOff },
      { key: `${prefix}.pselang`, name: `collect[vod][pselang]`, label: 'components.configFields.languageSynonym', type: 'radio', options: collectOnOff },
      {
        key: `${prefix}.urlrole`,
        name: `collect[vod][urlrole]`,
        label: 'components.configFields.addressSecondaryUpdateRule',
        type: 'radio',
        options: [
          { label: 'components.configFields.replace', value: '0' },
          { label: 'components.configFields.merge', value: '1' },
        ],
      },
    )
  } else if (module !== 'manga') {
    fields.push(
      { key: `${prefix}.psernd`, name: `collect[${module}][psernd]`, label: 'components.configFields.detailRandomWords', type: 'radio', options: collectOnOff },
      { key: `${prefix}.psesyn`, name: `collect[${module}][psesyn]`, label: 'components.configFields.detailSynonymReplace', type: 'radio', options: collectOnOff },
    )
  }

  if (rules.inrule.length) {
    fields.push({
      key: `${prefix}.inrule`,
      name: `collect[${module}][inrule][]`,
      label: 'components.configFields.storeDuplicateRule',
      type: 'checkbox-group',
      options: rules.inrule,
      tip: module === 'comment' ? 'components.configFields.relatedNameFixedRuleTip' : undefined,
    })
  }
  if (rules.uprule.length) {
    fields.push({
      key: `${prefix}.uprule`,
      name: `collect[${module}][uprule][]`,
      label: 'components.configFields.secondaryUpdateRule',
      type: 'checkbox-group',
      options: rules.uprule,
    })
  }

  fields.push({ key: `${prefix}.filter`, name: `collect[${module}][filter]`, label: 'components.configFields.dataFilter', type: 'textarea', tip: 'components.configFields.multiUseCommaOrNewlineSeparatorTip' })
  return fields
}

export const INTERFACE_FIELDS: ConfigField[] = [
  { key: 'interface.status', name: 'interface[status]', label: 'components.configFields.status', type: 'radio', options: [{ label: 'components.configFields.close', value: '0' }, { label: 'components.configFields.open', value: '1' }] },
  { key: 'interface.pass', name: 'interface[pass]', label: 'components.configFields.storePassword', type: 'text' },
  { key: 'interface.vodtype', name: 'interface[vodtype]', label: 'components.configFields.vodCategoryBind', type: 'textarea', rows: 8 },
  { key: 'interface.arttype', name: 'interface[arttype]', label: 'components.configFields.artCategoryBind', type: 'textarea', rows: 8 },
  { key: 'interface.actortype', name: 'interface[actortype]', label: 'components.configFields.actorCategoryBind', type: 'textarea', rows: 8 },
  { key: 'interface.websitetype', name: 'interface[websitetype]', label: 'components.configFields.urlCategoryBind', type: 'textarea', rows: 8 },
  { key: 'interface.mangatype', name: 'interface[mangatype]', label: 'components.configFields.mangaCategoryBind', type: 'textarea', rows: 8 },
]

export const API_MODULES = ['vod', 'art', 'actor', 'role', 'website', 'manga', 'publicapi'] as const

export function apiModuleFields(module: string): ConfigField[] {
  const prefix = `api.${module}`
  if (module === 'publicapi') {
    return [
      { key: `${prefix}.status`, name: `api[${module}][status]`, label: 'components.configFields.apiStatus', type: 'radio', options: [{ label: 'components.configFields.close', value: '0' }, { label: 'components.configFields.open', value: '1' }] },
      { key: `${prefix}.charge`, name: `api[${module}][charge]`, label: 'components.configFields.chargeVerify', type: 'radio', options: [{ label: 'components.configFields.close', value: '0' }, { label: 'components.configFields.open', value: '1' }] },
      { key: `${prefix}.auth`, name: `api[${module}][auth]`, label: 'components.configFields.authorizeDomain', type: 'textarea', rows: 6, tip: 'components.configFields.authDomainsTip' },
    ]
  }
  const fields: ConfigField[] = [
    { key: `${prefix}.status`, name: `api[${module}][status]`, label: 'components.configFields.apiStatus', type: 'radio', options: [{ label: 'components.configFields.close', value: '0' }, { label: 'components.configFields.open', value: '1' }] },
    { key: `${prefix}.charge`, name: `api[${module}][charge]`, label: 'components.configFields.chargeVerify', type: 'radio', options: [{ label: 'components.configFields.close', value: '0' }, { label: 'components.configFields.open', value: '1' }] },
    { key: `${prefix}.detail_inc_hits`, name: `api[${module}][detail_inc_hits]`, label: 'components.configFields.detailPlusHits', type: 'radio', options: [{ label: 'components.configFields.close', value: '0' }, { label: 'components.configFields.open', value: '1' }] },
    { key: `${prefix}.pagesize`, name: `api[${module}][pagesize]`, label: 'components.configFields.perPageCount', type: 'text' },
    { key: `${prefix}.imgurl`, name: `api[${module}][imgurl]`, label: 'components.configFields.imageDomain', type: 'text', tip: 'components.configFields.imgPrefixTip' },
    { key: `${prefix}.typefilter`, name: `api[${module}][typefilter]`, label: 'components.configFields.categoryFilter', type: 'text', tip: 'components.configFields.allowCategoryIdMultiUseCommaSeparatorTip' },
    { key: `${prefix}.datafilter`, name: `api[${module}][datafilter]`, label: 'components.configFields.dataFilter', type: 'text', tip: 'components.configFields.sqlConditionFragmentCautiousFillTip' },
    { key: `${prefix}.cachetime`, name: `api[${module}][cachetime]`, label: 'components.configFields.cacheTimeSecond', type: 'text' },
  ]
  if (module === 'vod') {
    fields.push({ key: `${prefix}.from`, name: `api[vod][from]`, label: 'components.configFields.playGroupFilter', type: 'text', tip: 'components.configFields.allowPlayerFromTip' })
  }
  fields.push({ key: `${prefix}.auth`, name: `api[${module}][auth]`, label: 'components.configFields.authorizeDomain', type: 'textarea', rows: 6, tip: 'components.configFields.authDomainsTip' })
  return fields
}

export function collectExtendTabs() {
  return COLLECT_MODULES.map((mod) => ({
    key: mod.key,
    label: mod.label,
    fields: collectModuleFields(mod.key),
  }))
}

export function apiExtendTabs() {
  /** tab label 存 i18n key，由 SystemExtendTabs 渲染边界经 t() 解析 */
  const labels: Record<string, string> = {
    vod: 'components.configFields.vod',
    art: 'components.configFields.art',
    actor: 'components.configFields.actor',
    role: 'components.configFields.role',
    website: 'components.configFields.url',
    manga: 'components.configFields.manga',
    publicapi: 'components.configFields.publicModule',
  }
  return API_MODULES.map((key) => ({
    key,
    label: labels[key] || key,
    fields: apiModuleFields(key),
  }))
}

const onOff = [
  { label: 'components.configFields.close', value: '0' },
  { label: 'components.configFields.open', value: '1' },
]

const mobStatusOptions = [
  { label: 'components.configFields.close', value: '0' },
  { label: 'components.configFields.multiDomain', value: '1' },
  { label: 'components.configFields.singleDomain', value: '2' },
]

const mainlandIpOptions = [
  { label: 'components.configFields.close', value: '0' },
  { label: 'components.configFields.onlyAllowMainlandIp', value: '1' },
  { label: 'components.configFields.disallowMainlandIp', value: '2' },
]

const pathinfoDeprOptions = [
  { label: 'components.configFields.slash', value: '/' },
  { label: 'components.configFields.dash', value: '-' },
  { label: 'components.configFields.underscore', value: '_' },
]

const wallFilterOptions = [
  { label: 'components.configFields.close', value: '0' },
  { label: 'components.configFields.unicode', value: '1' },
  { label: 'components.configFields.blank', value: '2' },
]

const copyrightStatusOptions = [
  { label: 'components.configFields.close', value: '0' },
  { label: 'components.configFields.tipInfo', value: '1' },
  { label: 'components.configFields.redirectDetail', value: '2' },
  { label: 'components.configFields.redirectPlay', value: '3' },
  { label: 'components.configFields.iframeRedirect', value: '4' },
]

const encryptOptions = [
  { label: 'components.configFields.notEncrypt', value: '0' },
  { label: 'escape', value: '1' },
  { label: 'base64', value: '2' },
]

const playerSortOptions = [
  { label: 'components.configFields.addOrder', value: '0' },
  { label: 'components.configFields.globalConfig', value: '1' },
]

export const CONTENT_LANG_OPTIONS = [
  { label: '简体中文', value: 'zh-cn' }, // i18n-ignore：语言自称
  { label: '繁體中文', value: 'zh-tw' }, // i18n-ignore：语言自称
  { label: 'English', value: 'en-us' },
  { label: '日本語', value: 'ja-jp' }, // i18n-ignore：语言自称
  { label: '한국어', value: 'ko-kr' },
  { label: 'Deutsch', value: 'de-de' },
  { label: 'Français', value: 'fr-fr' },
  { label: 'Español', value: 'es-es' },
  { label: 'Português', value: 'pt-pt' },
]

const searchVodRuleOptions = [
  { label: 'components.configFields.englishName', value: 'vod_en' },
  { label: 'components.configFields.subtitle', value: 'vod_sub' },
  { label: 'TAG', value: 'vod_tag' },
  { label: 'components.configFields.actor', value: 'vod_actor' },
  { label: 'components.configFields.director', value: 'vod_director' },
]

const searchArtRuleOptions = [
  { label: 'components.configFields.englishName', value: 'art_en' },
  { label: 'components.configFields.subtitle', value: 'art_sub' },
  { label: 'TAG', value: 'art_tag' },
]

const vodSearchOptimiseOptions = [
  { label: 'components.configFields.frontend', value: 'frontend' },
  { label: 'components.configFields.collect', value: 'collect' },
]

/** 解析字段选项（静态 options 或 meta 动态列表） */
export function resolveFieldOptions(
  field: ConfigField,
  meta?: Record<string, unknown>,
): { label: string; value: string }[] {
  if (field.options?.length) return field.options
  if (!field.optionsMetaKey || !meta) return []
  const raw = meta[field.optionsMetaKey]
  if (Array.isArray(raw)) {
    return raw.map((item) =>
      typeof item === 'string'
        ? { label: item, value: item }
        : {
            label: String((item as { label?: string }).label ?? (item as { value: string }).value),
            value: String((item as { value: string }).value),
          },
    )
  }
  if (raw && typeof raw === 'object') {
    return Object.entries(raw as Record<string, string>).map(([value, label]) => ({
      label: String(label),
      value,
    }))
  }
  return []
}

/** v11 `GET/PUT /admin/config/meili`（无 index_uid / api_key，凭据走部署环境） */
export const V11_MEILISEARCH_FIELDS: ConfigField[] = [
  { key: 'meilisearch.enabled', name: 'meilisearch[enabled]', label: 'components.configFields.enable', type: 'switch' },
  { key: 'meilisearch.host', name: 'meilisearch[host]', label: 'components.configFields.meilisearchHost', type: 'text' },
  { key: 'meilisearch.timeout', name: 'meilisearch[timeout]', label: 'components.configFields.meilisearchTimeout', type: 'text' },
  {
    key: 'meilisearch.ssl_verify',
    name: 'meilisearch[ssl_verify]',
    label: 'components.configFields.meilisearchSslVerify',
    type: 'radio',
    options: onOff,
    tip: 'components.configFields.meilisearchSslVerifyTip',
  },
  { key: 'meilisearch.sync_on_save', name: 'meilisearch[sync_on_save]', label: 'components.configFields.meilisearchSyncOnSave', type: 'radio', options: onOff },
  { key: 'meilisearch.search_only_wd', name: 'meilisearch[search_only_wd]', label: 'components.configFields.onlyWdSearch', type: 'radio', options: onOff },
  { key: 'meilisearch.breaker_threshold', name: 'meilisearch[breaker_threshold]', label: 'components.configFields.breakerThreshold', type: 'text' },
  { key: 'meilisearch.breaker_cooldown', name: 'meilisearch[breaker_cooldown]', label: 'components.configFields.breakerCooldownSecond', type: 'text' },
  {
    key: 'meilisearch.index_prefix',
    name: 'meilisearch[index_prefix]',
    label: 'components.configFields.indexPrefixPrefix',
    type: 'text',
    tip: 'components.configFields.meilisearchIndexPrefixTip',
  },
  // ：v10 可直接指定索引名、后台填密钥（留空保留原值）。
  { key: 'meilisearch.index_uid', name: 'meilisearch[index_uid]', label: 'components.configFields.indexPrefixUid', type: 'text' },
  { key: 'meilisearch.api_key', name: 'meilisearch[api_key]', label: 'API Key', type: 'text', secret: true, tip: 'components.configFields.meilisearchApiKeyTip' },
]

export const MEILISEARCH_FIELDS: ConfigField[] = [
  { key: 'meilisearch.enabled', name: 'meilisearch[enabled]', label: 'components.configFields.enable', type: 'switch' },
  { key: 'meilisearch.host', name: 'meilisearch[host]', label: 'components.configFields.meilisearchHost2', type: 'text' },
  { key: 'meilisearch.index_uid', name: 'meilisearch[index_uid]', label: 'components.configFields.indexPrefixUid', type: 'text' },
  { key: 'meilisearch.api_key', name: 'meilisearch[api_key]', label: 'API Key', type: 'text', secret: true, tip: 'components.configFields.meilisearchApiKeyTip' },
  { key: 'meilisearch.timeout', name: 'meilisearch[timeout]', label: 'components.configFields.meilisearchTimeout', type: 'text' },
  { key: 'meilisearch.ssl_verify', name: 'meilisearch[ssl_verify]', label: 'components.configFields.sslVerify', type: 'radio', options: onOff },
  { key: 'meilisearch.sync_on_save', name: 'meilisearch[sync_on_save]', label: 'components.configFields.saveWhenSync', type: 'radio', options: onOff },
  { key: 'meilisearch.search_only_wd', name: 'meilisearch[search_only_wd]', label: 'components.configFields.onlyWdSearch', type: 'radio', options: onOff },
]

export const SMS_BASE_FIELDS: ConfigField[] = [
  { key: 'sms.sign', name: 'sms[sign]', label: 'components.configFields.smsSign', type: 'text' },
  { key: 'sms.tpl_code_reg', name: 'sms[tpl_code_reg]', label: 'components.configFields.smsTplCodeReg', type: 'text', tip: 'components.configFields.smsTplCodeRegTip' },
  { key: 'sms.tpl_code_bind', name: 'sms[tpl_code_bind]', label: 'components.configFields.bindTemplateCode', type: 'text', tip: 'components.configFields.smsTplCodeRegTip' },
  { key: 'sms.tpl_code_findpass', name: 'sms[tpl_code_findpass]', label: 'components.configFields.findPassTemplate', type: 'text', tip: 'components.configFields.smsTplCodeRegTip' },
]

export function smsTypeField(options: { label: string; value: string }[]): ConfigField {
  return { key: 'sms.type', name: 'sms[type]', label: 'components.configFields.provider', type: 'select', options: [{ label: 'components.configFields.pleaseSelect', value: '' }, ...options] }
}

export const EMAIL_BASE_FIELDS: ConfigField[] = [
  { key: 'email.time', name: 'email[time]', label: 'components.configFields.emailTime', type: 'text', tip: 'components.configFields.emailCaptchaHowManyMinuteAfterExpireTip' },
  { key: 'email.nick', name: 'email[nick]', label: 'components.configFields.emailNick', type: 'text' },
  { key: 'email.test', name: 'email[test]', label: 'components.configFields.testAddress', type: 'text' },
]

export function emailTypeField(options: { label: string; value: string }[]): ConfigField {
  return { key: 'email.type', name: 'email[type]', label: 'components.configFields.emailType', type: 'select', options: [{ label: 'components.configFields.pleaseSelect', value: '' }, ...options] }
}

export const EMAIL_TEMPLATE_TABS = [
  {
    id: 'tpl_test',
    label: 'components.configFields.testEmail',
    fields: [
      { key: 'email.tpl.test_title', name: 'email[tpl][test_title]', label: 'components.configFields.testTitle', type: 'text' },
      { key: 'email.tpl.test_body', name: 'email[tpl][test_body]', label: 'components.configFields.testBody', type: 'textarea' },
    ],
  },
  {
    id: 'tpl_reg',
    label: 'components.configFields.tplReg',
    fields: [
      { key: 'email.tpl.user_reg_title', name: 'email[tpl][user_reg_title]', label: 'components.configFields.emailTplUserRegTitle', type: 'text' },
      { key: 'email.tpl.user_reg_body', name: 'email[tpl][user_reg_body]', label: 'components.configFields.emailTplUserRegBody', type: 'textarea' },
    ],
  },
  {
    id: 'tpl_bind',
    label: 'components.configFields.userBind',
    fields: [
      { key: 'email.tpl.user_bind_title', name: 'email[tpl][user_bind_title]', label: 'components.configFields.bindTitle', type: 'text' },
      { key: 'email.tpl.user_bind_body', name: 'email[tpl][user_bind_body]', label: 'components.configFields.bindBody', type: 'textarea' },
    ],
  },
  {
    id: 'tpl_findpass',
    label: 'components.configFields.findPass',
    fields: [
      { key: 'email.tpl.user_findpass_title', name: 'email[tpl][user_findpass_title]', label: 'components.configFields.emailTplUserFindpassTitle', type: 'text' },
      { key: 'email.tpl.user_findpass_body', name: 'email[tpl][user_findpass_body]', label: 'components.configFields.emailTplUserFindpassBody', type: 'textarea' },
    ],
  },
] as { id: string; label: string; fields: ConfigField[] }[]

/** 整合登录：后端 `oauth` scope 的 QQ 互联 / 微信开放平台三项，Secret 读回掩码、只写不读 */
export const OAUTH_QQ_FIELDS: ConfigField[] = [
  { key: 'oauth.qq_status', name: 'oauth[qq_status]', label: 'components.configFields.status', type: 'radio', options: onOff, testid: 'oauth-qq-status' },
  { key: 'oauth.qq_client_id', name: 'oauth[qq_client_id]', label: 'views.system.configconnect.oauthAppId', type: 'text', testid: 'oauth-qq-client-id' },
  { key: 'oauth.qq_client_secret', name: 'oauth[qq_client_secret]', label: 'views.system.configconnect.oauthSecret', type: 'text', secret: true, testid: 'oauth-qq-client-secret' },
]

export const OAUTH_WX_FIELDS: ConfigField[] = [
  { key: 'oauth.weixin_status', name: 'oauth[weixin_status]', label: 'components.configFields.status', type: 'radio', options: onOff, testid: 'oauth-weixin-status' },
  { key: 'oauth.weixin_client_id', name: 'oauth[weixin_client_id]', label: 'views.system.configconnect.oauthAppId', type: 'text', testid: 'oauth-weixin-client-id' },
  { key: 'oauth.weixin_client_secret', name: 'oauth[weixin_client_secret]', label: 'views.system.configconnect.oauthSecret', type: 'text', secret: true, testid: 'oauth-weixin-client-secret' },
]

export const WEIXIN_FIELDS: ConfigField[] = [
  {
    key: 'weixin.timestamp_tolerance_seconds',
    name: 'weixin[timestamp_tolerance_seconds]',
    label: 'components.configFields.weixinTsTolerance',
    type: 'text',
    testid: 'weixin-ts-tolerance',
    tip: 'components.configFields.weixinTsToleranceTip',
  },
  {
    key: 'weixin.rate_limit_max',
    name: 'weixin[rate_limit_max]',
    label: 'components.configFields.weixinRateLimitMax',
    type: 'text',
    testid: 'weixin-rate-limit-max',
    tip: 'components.configFields.weixinRateLimitMaxTip',
  },
  {
    key: 'weixin.rate_limit_window_seconds',
    name: 'weixin[rate_limit_window_seconds]',
    label: 'components.configFields.weixinRateLimitWindow',
    type: 'text',
    testid: 'weixin-rate-limit-window',
    tip: 'components.configFields.weixinRateLimitWindowTip',
  },
  { key: 'weixin.status', name: 'weixin[status]', label: 'components.configFields.status', type: 'radio', options: onOff , testid: 'weixin-status' },
  { key: 'weixin.duijie', name: 'weixin[duijie]', label: 'components.configFields.weixinDuijie', type: 'text' , disabled: true , testid: 'weixin-duijie' },
  { key: 'weixin.sousuo', name: 'weixin[sousuo]', label: 'components.configFields.searchDomain', type: 'text' , testid: 'weixin-sousuo' },
  { key: 'weixin.token', name: 'weixin[token]', label: 'Token', type: 'text' , testid: 'weixin-token' },
  { key: 'weixin.guanzhu', name: 'weixin[guanzhu]', label: 'components.configFields.weixinGuanzhu', type: 'textarea' , testid: 'weixin-guanzhu' },
  { key: 'weixin.wuziyuan', name: 'weixin[wuziyuan]', label: 'components.configFields.weixinWuziyuan', type: 'textarea' , testid: 'weixin-wuziyuan' },
  { key: 'weixin.wuziyuanlink', name: 'weixin[wuziyuanlink]', label: 'components.configFields.resourceLink', type: 'text' , testid: 'weixin-wuziyuanlink' },
  { key: 'weixin.bofang', name: 'weixin[bofang]', label: 'components.configFields.playPageLink', type: 'radio', testid: 'weixin-bofang', options: [{ label: 'components.configFields.detail', value: '0' }, { label: 'components.configFields.play', value: '1' }, { label: 'components.configFields.search', value: '2' }] },
  { key: 'weixin.msgtype', name: 'weixin[msgtype]', label: 'components.configFields.messageType', type: 'radio', testid: 'weixin-msgtype', options: [{ label: 'components.configFields.imageText', value: '0' }, { label: 'components.configFields.text', value: '1' }] },
  {
    key: 'weixin._keywords_ui',
    name: '',
    label: 'components.configFields.weixinCustomKeywords',
    type: 'weixin-keywords',
    testid: 'weixin-keywords-block',
  },
]

/** v11 PayConfig 扁平键（仅 alipay/weixin；codepay 等见 R6 不进 SPA） */
export const PAY_BASE_FIELDS: ConfigField[] = [
  {
    key: 'pay.enabled',
    name: 'pay[enabled]',
    label: 'components.configFields.payEnabled',
    type: 'switch',
    tip: 'components.configFields.payEnabledTip',
  },
  {
    key: 'pay.driver',
    name: 'pay[driver]',
    label: 'components.configFields.payDriver',
    type: 'select',
    options: [
      { label: 'components.configFields.alipay', value: 'alipay' },
      { label: 'components.configFields.wechat', value: 'weixin' },
      { label: 'components.configFields.codepay', value: 'codepay' },
      { label: 'components.configFields.zhapay', value: 'zhapay' },
      { label: 'components.configFields.epay', value: 'epay' },
      { label: 'PGpay', value: 'jeepay' },
    ],
  },
  { key: 'pay.min', name: 'pay[min]', label: 'components.configFields.payMin', type: 'text', tip: 'components.configFields.payMinTip' },
  { key: 'pay.scale', name: 'pay[scale]', label: 'components.configFields.payScale', type: 'text', tip: 'components.configFields.payScaleTip' },
  { key: 'pay.notify_rate_max', name: 'pay[notify_rate_max]', label: 'components.configFields.payNotifyRateMax', type: 'text', tip: 'components.configFields.payNotifyRateMaxTip' },
  { key: 'pay.notify_rate_window', name: 'pay[notify_rate_window]', label: 'components.configFields.payNotifyRateWindow', type: 'text', tip: 'components.configFields.payNotifyRateWindowTip' },
]

export const PAY_CARD_FIELDS: ConfigField[] = [
  { key: 'pay.card_url', name: 'pay[card_url]', label: 'components.configFields.payCardUrl', type: 'text', tip: 'components.configFields.payCardUrlTip' },
  { key: 'pay.card_redeem_rate_max', name: 'pay[card_redeem_rate_max]', label: 'components.configFields.payCardRedeemRateMax', type: 'text', tip: 'components.configFields.payCardRedeemRateMaxTip' },
  { key: 'pay.card_redeem_rate_window', name: 'pay[card_redeem_rate_window]', label: 'components.configFields.payCardRedeemRateWindow', type: 'text', tip: 'components.configFields.payCardRedeemRateWindowTip' },
]

const thumbTypeOptions = [
  { label: 'components.configFields.scale', value: '1' },
  { label: 'components.configFields.scaleAndCrop', value: '2' },
  { label: 'components.configFields.scaleAndFill', value: '3' },
  { label: 'components.configFields.adaptive', value: '4' },
  { label: 'components.configFields.crop', value: '5' },
  { label: 'components.configFields.fill', value: '6' },
]

/** 水印九宫格位置：label 存 i18n key（watermarkPosition1…9），渲染边界经 t() 解析 */
const watermarkLocationOptions = Array.from({ length: 9 }, (_, i) => ({
  label: `components.configFields.watermarkPosition${i + 1}`,
  value: String(i + 1),
}))

/**
 * 附件参数页：`upload` scope 的缩略图、外链图代理、协议，`watermark` scope 的文字水印
 * （存储方式 `mode`/`remoteurl`/`keep_local` 在同页「存储」分组，）。
 * 字段名带 scope 前缀（`upload.*` / `watermark.*`），由页面按前缀分别 PUT。
 */
export const UPLOAD_V10_FIELDS: ConfigField[] = [
  { key: 'upload.thumb', name: 'upload[thumb]', testid: 'upload-thumb', label: 'components.configFields.thumb', type: 'radio', options: onOff, tip: 'components.configFields.uploadThumbTip' },
  { key: 'upload.thumb_size', name: 'upload[thumb_size]', testid: 'upload-thumb-size', label: 'components.configFields.uploadThumbSize', type: 'text', tip: 'components.configFields.uploadThumbSizeTip' },
  { key: 'upload.thumb_type', name: 'upload[thumb_type]', testid: 'upload-thumb-type', label: 'components.configFields.cropMethod', type: 'select', options: thumbTypeOptions },
  { key: 'upload.img_key', name: 'upload[img_key]', testid: 'upload-img-key', label: 'components.configFields.uploadImgKey', type: 'text', tip: 'components.configFields.uploadImgKeyTip' },
  { key: 'upload.img_api', name: 'upload[img_api]', testid: 'upload-img-api', label: 'components.configFields.uploadImgApi', type: 'text', tip: 'components.configFields.uploadImgApiTip' },
  {
    key: 'upload.protocol',
    name: 'upload[protocol]',
    testid: 'upload-protocol',
    label: 'components.configFields.uploadProtocol',
    type: 'select',
    options: [{ label: 'http', value: 'http' }, { label: 'https', value: 'https' }],
    tip: 'components.configFields.uploadProtocolTip',
  },
  { key: 'watermark.enabled', name: 'watermark[enabled]', testid: 'watermark-enabled', label: 'components.configFields.textWatermark', type: 'radio', options: onOff },
  {
    key: 'watermark.mode',
    name: 'watermark[mode]',
    testid: 'watermark-mode',
    label: 'components.configFields.watermarkMode',
    type: 'radio',
    options: [
      { label: 'components.configFields.watermarkModeText', value: 'text' },
      { label: 'components.configFields.watermarkModeImage', value: 'image' },
    ],
    tip: 'components.configFields.watermarkModeTip',
  },
  { key: 'watermark.location', name: 'watermark[location]', testid: 'watermark-location', label: 'components.configFields.watermarkPosition', type: 'select', options: watermarkLocationOptions },
  { key: 'watermark.content', name: 'watermark[content]', testid: 'watermark-content', label: 'components.configFields.watermarkContent', type: 'text' },
  { key: 'watermark.size', name: 'watermark[size]', testid: 'watermark-size', label: 'components.configFields.uploadWatermarkSize', type: 'text' },
  { key: 'watermark.color', name: 'watermark[color]', testid: 'watermark-color', label: 'components.configFields.watermarkColor', type: 'text' },
]

export const AI_SEO_FIELDS: ConfigField[] = [
  { key: 'ai_seo.enabled', name: 'ai_seo[enabled]', testid: 'cfg-ai-seo-enabled', label: 'components.configFields.enable', type: 'radio', options: onOff },
  { key: 'ai_seo.auto_generate', name: 'ai_seo[auto_generate]', testid: 'cfg-ai-seo-auto', label: 'components.configFields.autoGenerate', type: 'radio', options: onOff },
  { key: 'ai_seo.template_inject', name: 'ai_seo[template_inject]', testid: 'cfg-ai-seo-inject', label: 'components.configFields.templateInject', type: 'radio', options: onOff },
  { key: 'ai_seo.provider', name: 'ai_seo[provider]', testid: 'cfg-ai-seo-provider', label: 'components.configFields.provider', type: 'text' },
  { key: 'ai_seo.model', name: 'ai_seo[model]', testid: 'cfg-ai-seo-model', label: 'components.configFields.aiSeoModel', type: 'text' },
  { key: 'ai_seo.api_base', name: 'ai_seo[api_base]', testid: 'cfg-ai-seo-api-base', label: 'components.configFields.apiAddress', type: 'text' },
  { key: 'ai_seo.api_key', name: 'ai_seo[api_key]', testid: 'cfg-ai-seo-api-key', label: 'API Key', type: 'text', secret: true },
  { key: 'ai_seo.timeout', name: 'ai_seo[timeout]', testid: 'cfg-ai-seo-timeout', label: 'components.configFields.aiSeoTimeout', type: 'text' },
]

/** v11 `ai_cover` 无 provider 键（固定 openai）；size/quality 用契约枚举 */
export const AI_COVER_FIELDS: ConfigField[] = [
  { key: 'ai_cover.enabled', name: 'ai_cover[enabled]', label: 'components.configFields.enable', type: 'radio', options: onOff },
  { key: 'ai_cover.prompt_suffix', name: 'ai_cover[prompt_suffix]', label: 'components.configFields.aiCoverPromptSuffix', type: 'textarea', rows: 3 },
  { key: 'ai_cover.model', name: 'ai_cover[model]', label: 'components.configFields.aiSeoModel', type: 'text' },
  { key: 'ai_cover.api_base', name: 'ai_cover[api_base]', label: 'components.configFields.apiAddress', type: 'text' },
  { key: 'ai_cover.api_key', name: 'ai_cover[api_key]', label: 'API Key', type: 'text', secret: true },
  { key: 'ai_cover.timeout', name: 'ai_cover[timeout]', label: 'components.configFields.aiSeoTimeout', type: 'text' },
  {
    key: 'ai_cover.size',
    name: 'ai_cover[size]',
    label: 'components.configFields.aiCoverSize',
    type: 'select',
    options: [
      { label: '1024x1024', value: '1024x1024' },
      { label: '1024x1536', value: '1024x1536' },
      { label: '1536x1024', value: '1536x1024' },
      { label: '512x512', value: '512x512' },
      { label: '256x256', value: '256x256' },
      { label: 'auto', value: 'auto' },
    ],
  },
  {
    key: 'ai_cover.quality',
    name: 'ai_cover[quality]',
    label: 'components.configFields.aiCoverQuality',
    type: 'select',
    options: [
      { label: 'components.configFields.low', value: 'low' },
      { label: 'components.configFields.middle', value: 'medium' },
      { label: 'components.configFields.high', value: 'high' },
      { label: 'components.configFields.auto', value: 'auto' },
    ],
  },
]

/**
 * URL 规则（阶段 14 任务包 14E）：八个内容类型各一个伪静态模板。
 * 占位符白名单（{id}/{en}/{type_id}/{type_en}/{year}/{month}/{day}/{page}）
 * 与结构性规则由服务端校验（违反 422），前端不重复实现，仅给占位提示。
 */
export const URL_RULE_PLACEHOLDERS = '{id} {en} {type_id} {type_en} {year} {month} {day} {page}'

/** 页面缓存（阶段 14 任务包 14B）。布尔用单选、时效用短文本，数值范围写入提示。 */
export const PAGE_CACHE_FIELDS: ConfigField[] = [
  {
    key: 'page_cache.enabled',
    name: 'page_cache[enabled]',
    label: 'components.configFields.pageCache',
    type: 'radio',
    options: onOff,
    testid: 'page-cache-enabled',
    tip: 'components.configFields.pageCacheEnabledTip',
  },
  {
    key: 'page_cache.disable_for_authenticated',
    name: 'page_cache[disable_for_authenticated]',
    label: 'components.configFields.pageCacheDisableForAuthenticated',
    type: 'radio',
    options: onOff,
    testid: 'page-cache-disable-authed',
    tip: 'components.configFields.pageCacheDisableForAuthenticatedTip',
  },
  {
    key: 'page_cache.ttl_home',
    name: 'page_cache[ttl_home]',
    label: 'components.configFields.pageCacheTtlHome',
    type: 'text',
    testid: 'page-cache-ttl-home',
    tip: 'components.configFields.pageCacheTtlHomeTip',
  },
  {
    key: 'page_cache.ttl_detail',
    name: 'page_cache[ttl_detail]',
    label: 'components.configFields.pageCacheTtlDetail',
    type: 'text',
    testid: 'page-cache-ttl-detail',
    tip: 'components.configFields.pageCacheTtlHomeTip',
  },
  {
    key: 'page_cache.ttl_category',
    name: 'page_cache[ttl_category]',
    label: 'components.configFields.pageCacheTtlCategory',
    type: 'text',
    testid: 'page-cache-ttl-category',
    tip: 'components.configFields.pageCacheTtlHomeTip',
  },
  // ：数据缓存（v10 `app.cache_core` / `app.cache_time`），与上面的页面缓存同一个 scope
  {
    key: 'page_cache.core_enabled',
    name: 'page_cache[core_enabled]',
    label: 'components.configFields.dataCache',
    type: 'radio',
    options: onOff,
    testid: 'page-cache-core-enabled',
    tip: 'components.configFields.dataCacheEnabledTip',
  },
  {
    key: 'page_cache.data_ttl_seconds',
    name: 'page_cache[data_ttl_seconds]',
    label: 'components.configFields.dataCacheTime',
    type: 'text',
    testid: 'page-cache-data-ttl',
    tip: 'components.configFields.dataCacheTtlTip',
  },
]

/** 阶段 18U：`static` scope 里与预热相关的四个键 */
export const STATIC_WARM_FIELDS: ConfigField[] = [
  {
    key: 'static.enabled',
    name: 'static[enabled]',
    label: 'components.configFields.staticEnabled',
    type: 'radio',
    testid: 'static-enabled',
    options: [
      { label: 'components.configFields.close', value: '0' },
      { label: 'components.configFields.open', value: '1' },
    ],
    tip: 'components.configFields.staticEnabledTip',
  },
  {
    key: 'static.page_types',
    name: 'static[page_types]',
    label: 'components.configFields.staticPageTypes',
    type: 'checkbox-group',
    testid: 'static-page-types',
    options: PAGE_CACHE_WARM_TYPES.map((v) => ({ label: `components.pageCacheWarm.types_.${v}`, value: v })),
    tip: 'components.configFields.staticPageTypesTip',
  },
  {
    key: 'static.force_refresh_default',
    name: 'static[force_refresh_default]',
    label: 'components.configFields.staticForceRefresh',
    type: 'radio',
    testid: 'static-force-refresh',
    options: [
      { label: 'components.configFields.close', value: '0' },
      { label: 'components.configFields.open', value: '1' },
    ],
    tip: 'components.configFields.staticForceRefreshTip',
  },
  {
    key: 'static.warm_all_langs',
    name: 'static[warm_all_langs]',
    label: 'components.configFields.staticWarmAllLangs',
    type: 'radio',
    testid: 'static-warm-all-langs',
    options: [
      { label: 'components.configFields.close', value: '0' },
      { label: 'components.configFields.open', value: '1' },
    ],
    tip: 'components.configFields.staticWarmAllLangsTip',
  },
  {
    key: 'static.default_limit_detail',
    name: 'static[default_limit_detail]',
    label: 'components.configFields.staticLimitDetail',
    type: 'text',
    testid: 'static-limit-detail',
    tip: 'components.configFields.staticLimitDetailTip',
  },
]

/** 页面缓存 tab：缓存开关 / 时效 / 静态生成 / 预热面板 */
export const PAGE_CACHE_SECTIONS: ConfigSectionDef[] = [
  {
    id: 'cache_switch',
    label: 'views.system.config.pageCacheSections.switch',
    keys: ['page_cache.enabled', 'page_cache.disable_for_authenticated'],
  },
  {
    id: 'cache_ttl',
    label: 'views.system.config.pageCacheSections.ttl',
    keys: ['page_cache.ttl_home', 'page_cache.ttl_detail', 'page_cache.ttl_category'],
  },
  {
    id: 'static_gen',
    label: 'views.system.config.pageCacheSections.staticGen',
    keys: [
      'static.enabled',
      'static.page_types',
      'static.force_refresh_default',
      'static.warm_all_langs',
      'static.default_limit_detail',
    ],
  },
  {
    id: 'warm_panel',
    label: 'views.system.config.pageCacheSections.warm',
    keys: ['static.warm_panel'],
  },
]

/**
 * URL 规则行标题：中文原文在 @/api/urlRule（后端契约层，不进语包），此处按内容类型映射为 i18n key；
 * 未登记的类型回落原 label，保证不出现空标题。
 */
const URL_RULE_LABEL_KEYS: Record<string, string> = {
  type: 'components.configFields.typePage',
  play: 'components.configFields.playPage',
  down: 'components.configFields.downPage',
  manga_chapter: 'components.configFields.mangaChapter',
  vod: 'components.configFields.vodDetail',
  art: 'components.configFields.artDetail',
  manga: 'components.configFields.mangaDetail',
  actor: 'components.configFields.actorDetail',
  role: 'components.configFields.roleDetail',
  topic: 'components.configFields.topicDetail',
  website: 'components.configFields.urlDetail',
  live: 'components.configFields.liveDetail',
}

/** URL 规则 tab 字段（8 个内容类型各一行）。 */
export const URL_RULE_FIELDS: ConfigField[] = URL_RULE_TYPES.map((item) => ({
  key: `url_rule.${item.key}`,
  name: `url_rule[${item.key}]`,
  label: URL_RULE_LABEL_KEYS[item.key] || item.label,
  type: 'text',
  testid: `url-rule-${item.key}`,
  placeholder: item.example,
  tip: 'components.configFields.urlRulePlaceholdersTip',
}))

/**
 * 阶段 19 伪静态路由 RW-1 新增：各页型的 ID 编码方式（三态枚举）与 ID 混淆参数。
 * 与模板字段同在 `url_rule` scope，局部更新语义（只提交改动键）。
 */
const URL_RULE_ID_MODE_LABELS: Record<string, string> = {
  vod: 'components.configFields.urlRule_vod_id_mode',
  art: 'components.configFields.urlRule_art_id_mode',
  manga: 'components.configFields.urlRule_manga_id_mode',
  actor: 'components.configFields.urlRule_actor_id_mode',
  role: 'components.configFields.urlRule_role_id_mode',
  topic: 'components.configFields.urlRule_topic_id_mode',
  website: 'components.configFields.urlRule_website_id_mode',
  live: 'components.configFields.urlRule_live_id_mode',
  type: 'components.configFields.urlRule_type_id_mode',
}

export const URL_RULE_ID_MODE_FIELDS: ConfigField[] = URL_RULE_ID_MODE_KEYS.map((key) => ({
  key: `url_rule.${key}_id_mode`,
  name: `url_rule[${key}_id_mode]`,
  label: URL_RULE_ID_MODE_LABELS[key],
  type: 'radio',
  testid: `url-rule-${key}-id-mode`,
  options: [
    { label: 'components.configFields.urlRuleIdMode0', value: '0' },
    { label: 'components.configFields.urlRuleIdMode1', value: '1' },
    { label: 'components.configFields.urlRuleIdMode2', value: '2' },
  ],
  tip: 'components.configFields.urlRuleIdModeTip',
}))

export const URL_RULE_ENCODE_FIELDS: ConfigField[] = [
  {
    key: 'url_rule.encode_key',
    name: 'url_rule[encode_key]',
    label: 'components.configFields.urlRuleEncodeKey',
    type: 'text',
    testid: 'url-rule-encode-key',
    tip: 'components.configFields.urlRuleEncodeKeyTip',
  },
  {
    key: 'url_rule.encode_len',
    name: 'url_rule[encode_len]',
    label: 'components.configFields.urlRuleEncodeLen',
    type: 'text',
    testid: 'url-rule-encode-len',
    tip: 'components.configFields.urlRuleEncodeLenTip',
  },
]

/**
 * ：v10 伪静态规则与静态生成路径（`legacy` scope，与 `url_rule` 分开保存）。开关与规则改动后服务端重新派生
 * `url_rule` 模板；静态路径由升级迁移写入，这里只读展示。
 */
const ON_OFF = [
  { label: 'components.configFields.close', value: '0' },
  { label: 'components.configFields.open', value: '1' },
]

export const URL_RULE_LEGACY_FIELDS: ConfigField[] = [
  {
    key: 'legacy.rewrite_route_status',
    name: 'legacy[rewrite_route_status]',
    label: 'components.configFields.urlRuleRouteStatus',
    type: 'radio',
    testid: 'url-rule-route-status',
    options: ON_OFF,
    tip: 'components.configFields.urlRuleRouteStatusTip',
  },
  {
    key: 'legacy.rewrite_suffix_hide',
    name: 'legacy[rewrite_suffix_hide]',
    label: 'components.configFields.urlRuleSuffixHide',
    type: 'radio',
    testid: 'url-rule-suffix-hide',
    options: ON_OFF,
    tip: 'components.configFields.urlRuleSuffixHideTip',
  },
  {
    key: 'legacy.rewrite_routes',
    name: 'legacy[rewrite_routes]',
    label: 'components.configFields.urlRuleRewriteRoutes',
    type: 'textarea',
    rows: 12,
    testid: 'url-rule-rewrite-routes',
    tip: 'components.configFields.urlRuleRewriteRoutesTip',
  },
  {
    key: 'legacy.static_paths',
    name: 'legacy[static_paths]',
    label: 'components.configFields.urlRuleStaticPaths',
    type: 'textarea',
    rows: 6,
    disabled: true,
    testid: 'url-rule-static-paths',
    tip: 'components.configFields.urlRuleStaticPathsTip',
  },
  {
    key: 'legacy.static_page_sp',
    name: 'legacy[static_page_sp]',
    label: 'components.configFields.urlRuleStaticPageSp',
    type: 'text',
    disabled: true,
    testid: 'url-rule-static-page-sp',
  },
  {
    key: 'legacy.static_suffix',
    name: 'legacy[static_suffix]',
    label: 'components.configFields.urlRuleStaticSuffix',
    type: 'text',
    disabled: true,
    testid: 'url-rule-static-suffix',
  },
]

/** URL 规则 tab 的 layui-field 分组（与会员互动 / 主题配置同款） */
export const URL_RULE_SECTIONS: ConfigSectionDef[] = [
  {
    id: 'routes_detail',
    label: 'views.system.config.urlRuleSections.routesDetail',
    keys: [
      'url_rule.vod',
      'url_rule.art',
      'url_rule.manga',
      'url_rule.actor',
      'url_rule.role',
      'url_rule.topic',
      'url_rule.website',
      'url_rule.live',
    ],
  },
  {
    id: 'routes_extra',
    label: 'views.system.config.urlRuleSections.routesExtra',
    keys: ['url_rule.type', 'url_rule.play', 'url_rule.down', 'url_rule.manga_chapter'],
  },
  {
    id: 'id_mode',
    label: 'views.system.config.urlRuleSections.idMode',
    keys: URL_RULE_ID_MODE_KEYS.map((k) => `url_rule.${k}_id_mode`),
  },
  {
    id: 'encode',
    label: 'views.system.config.urlRuleSections.encode',
    keys: ['url_rule.encode_key', 'url_rule.encode_len'],
  },
  {
    id: 'legacy_rewrite',
    label: 'views.system.config.urlRuleSections.legacyRewrite',
    keys: ['legacy.rewrite_route_status', 'legacy.rewrite_suffix_hide', 'legacy.rewrite_routes'],
  },
  {
    id: 'legacy_static',
    label: 'views.system.config.urlRuleSections.legacyStatic',
    keys: ['legacy.static_paths', 'legacy.static_page_sp', 'legacy.static_suffix'],
  },
]

/** 预留参数 tab（config_3） */
export const CONFIG3_SECTIONS: ConfigSectionDef[] = [
  {
    id: 'play_search',
    label: 'views.system.config.config3Sections.playSearch',
    keys: ['app.player_sort', 'app.encrypt', 'app.search_hot'],
  },
  {
    id: 'extend_class',
    label: 'views.system.config.config3Sections.extendClass',
    keys: ['app.art_extend_class', 'app.vod_extend_class'],
  },
  {
    id: 'vod_filters',
    label: 'views.system.config.config3Sections.vodFilters',
    keys: [
      'app.vod_extend_state',
      'app.vod_extend_version',
      'app.vod_extend_area',
      'app.vod_extend_lang',
      'app.vod_extend_year',
      'app.vod_extend_weekday',
    ],
  },
  {
    id: 'other',
    label: 'views.system.config.config3Sections.other',
    keys: ['app.actor_extend_area', 'app.filter_words', 'app.extra_var'],
  },
]

/** 阶段 14C 并入 SEO 组的标题模板（首页/分类页/详情页 × 标题/描述/关键词）。 */
export const SEO_TEMPLATE_FIELDS: ConfigField[] = [
  { key: 'seo.title_template_home', name: 'seo[title_template_home]', label: 'components.configFields.indexTitleTemplate', type: 'text', testid: 'seo-tpl-title-home', placeholder: '{site_name}', tip: 'components.configFields.seoTitleTemplateHomeTip' },
  { key: 'seo.description_template_home', name: 'seo[description_template_home]', label: 'components.configFields.indexDescTemplate', type: 'textarea', rows: 2, testid: 'seo-tpl-desc-home', placeholder: '{site_name}', tip: 'components.configFields.seoDescriptionTemplateHomeTip' },
  { key: 'seo.keywords_template_home', name: 'seo[keywords_template_home]', label: 'components.configFields.indexKeywordTemplate', type: 'text', testid: 'seo-tpl-kw-home', placeholder: '{site_name}', tip: 'components.configFields.seoTitleTemplateHomeTip' },
  { key: 'seo.title_template_type', name: 'seo[title_template_type]', label: 'components.configFields.categoryPageTitleTemplate', type: 'text', testid: 'seo-tpl-title-type', placeholder: '{type_name} - {site_name}', tip: 'components.configFields.seoTitleTemplateTypeTip' },
  { key: 'seo.description_template_type', name: 'seo[description_template_type]', label: 'components.configFields.categoryPageDescTemplate', type: 'textarea', rows: 2, testid: 'seo-tpl-desc-type', placeholder: '{type_name} - {site_name}', tip: 'components.configFields.seoTitleTemplateTypeTip' },
  { key: 'seo.keywords_template_type', name: 'seo[keywords_template_type]', label: 'components.configFields.categoryPageKeywordTemplate', type: 'text', testid: 'seo-tpl-kw-type', placeholder: '{type_name} - {site_name}', tip: 'components.configFields.seoTitleTemplateTypeTip' },
  { key: 'seo.title_template_detail', name: 'seo[title_template_detail]', label: 'components.configFields.detailPageTitleTemplate', type: 'text', testid: 'seo-tpl-title-detail', placeholder: '{name} - {site_name}', tip: 'components.configFields.seoTitleTemplateDetailTip' },
  { key: 'seo.description_template_detail', name: 'seo[description_template_detail]', label: 'components.configFields.detailPageDescTemplate', type: 'textarea', rows: 2, testid: 'seo-tpl-desc-detail', placeholder: '{name} - {site_name}', tip: 'components.configFields.seoDescriptionTemplateDetailTip' },
  { key: 'seo.keywords_template_detail', name: 'seo[keywords_template_detail]', label: 'components.configFields.detailPageKeywordTemplate', type: 'text', testid: 'seo-tpl-kw-detail', placeholder: '{name} - {site_name}', tip: 'components.configFields.seoDescriptionTemplateDetailTip' },
]

/** 阶段 14C 并入 SEO 组的分片上限（配合 sitemap 生成切分）。 */
export const SEO_SITEMAP_FIELDS: ConfigField[] = [
  { key: 'seo.sitemap_chunk_url_limit', name: 'seo[sitemap_chunk_url_limit]', label: 'components.configFields.seoSitemapChunkUrlLimit', type: 'text', testid: 'seo-sitemap-url-limit', tip: 'components.configFields.seoSitemapChunkUrlLimitTip' },
  { key: 'seo.sitemap_chunk_byte_limit', name: 'seo[sitemap_chunk_byte_limit]', label: 'components.configFields.seoSitemapChunkByteLimit', type: 'text', testid: 'seo-sitemap-byte-limit', tip: 'components.configFields.seoSitemapChunkByteLimitTip' },
]

/** SEO 扩展键（标题模板 + 分片上限），经 `saveSeoExtFromUi` 写入 `config.seo`。 */
export function seoExtFields(): ConfigField[] {
  return [...SEO_TEMPLATE_FIELDS, ...SEO_SITEMAP_FIELDS]
}

export type ConfigPageTabDef = {
  id: string
  label: string
  postPath: string
  fields: ConfigField[]
}

export const CONFIG_BASIC_SECTIONS: ConfigSectionDef[] = [
  {
    id: 'site_core',
    label: 'components.configFields.websiteInfo',
    keys: [
      'site.site_name',
      'site.site_url',
      'site.install_dir',
      'site.site_status',
      'app.admin_login_verify',
      'site.site_close_tip',
    ],
  },
  {
    id: 'brand',
    label: 'components.configFields.brand',
    keys: ['site.site_images'],
  },
  {
    id: 'template',
    label: 'components.configFields.siteTemplateSection',
    keys: ['site.template_dir', 'site.mob_status', 'site.mob_template_dir', 'site.html_dir', 'site.mob_html_dir', 'site.mob_ads_dir'],
  },
  {
    id: 'site_meta',
    label: 'components.configFields.siteMetaSection',
    keys: ['site.site_keywords', 'site.site_description'],
  },
  {
    id: 'contact',
    label: 'components.configFields.contact',
    keys: ['site.site_icp', 'site.site_qq', 'site.site_email'],
  },
  {
    id: 'site_other',
    label: 'components.configFields.siteOtherSection',
    keys: ['site.site_tj', 'site.mainland_ip_limit', 'site.site_polyfill', 'site.plugin_domain_deploy'],
  },
]

/** 性能优化 tab（config_2） */
export const CONFIG2_SECTIONS: ConfigSectionDef[] = [
  {
    id: 'url_compat',
    label: 'views.system.config.config2Sections.urlCompat',
    keys: ['legacy.pathinfo_depr', 'legacy.url_html_suffix'],
  },
  {
    id: 'request',
    label: 'views.system.config.config2Sections.request',
    keys: [
      'app.popedom_filter',
      'app.ajax_page',
      'app.wall_filter',
    ],
  },
  {
    id: 'search_filter',
    label: 'views.system.config.config2Sections.searchFilter',
    keys: [
      'app.show',
      'app.show_verify',
      'app.search',
      'app.search_verify',
      'app.search_len',
      'app.search_timespan',
      'app.search_vod_rule',
      'app.search_art_rule',
      'app.vod_search_optimise',
      'app.vod_search_optimise_cache_minutes',
    ],
  },
  {
    id: 'security',
    label: 'views.system.config.config2Sections.security',
    keys: [
      'app.anti_scrape_api_enabled',
      'app.anti_scrape_api_window_sec',
      'app.anti_scrape_api_max',
      'app.anti_scrape_api_search_window_sec',
      'app.anti_scrape_api_search_max',
      'app.anti_scrape_api_exempt',
      'app.anti_scrape_index_enabled',
      'app.anti_scrape_index_window_sec',
      'app.anti_scrape_index_max',
    ],
  },
  {
    id: 'audit_jwt',
    label: 'views.system.config.config2Sections.auditJwt',
    keys: [
      'app.admin_audit_enabled',
      'app.admin_audit_get',
      'app.admin_audit_encrypt',
      'app.admin_audit_crypto_secret',
      'app.admin_audit_extra_redact',
      'app.api_jwt_enabled',
      'app.api_jwt_secret',
      'app.api_jwt_ttl',
      'app.api_jwt_iss',
    ],
  },
  {
    id: 'lang_copyright',
    label: 'views.system.config.config2Sections.langCopyright',
    keys: [
      'app.content_lang_list',
      'app.content_lang_default',
      'app.copyright_status',
      'app.copyright_notice',
      'app.browser_junmp',
      'app.page_404',
    ],
  },
]

export function fieldsForSection(fields: ConfigField[], sectionId: string, sections = CONFIG_BASIC_SECTIONS) {
  const section = sections.find((item) => item.id === sectionId)
  if (!section) return fields
  const keySet = new Set(section.keys)
  return fields.filter((field) => keySet.has(field.key))
}

/** 已接 v11 scope 的字段；清单见 `api/websiteParamBindings.ts` */
const SITE_TAB_WIRED_KEYS = WEBSITE_PARAM_WIRED_KEYS

/** 未对接的字段统一禁用（区块类字段原样保留，由各自组件决定） */
function withWiredGuard(fields: ConfigField[], wired: Set<string>): ConfigField[] {
  return fields.map((f) => (wired.has(f.key) ? f : { ...f, disabled: true }))
}

export const CONFIG_PAGE_TABS: ConfigPageTabDef[] = [
  {
    id: 'config_1',
    label: 'components.configFields.config1',
    postPath: 'system/config',
    fields: withWiredGuard([
      {
        key: 'site.site_name',
        name: 'site[site_name]',
        label: 'components.configFields.websiteName',
        type: 'text',
        tip: 'components.configFields.siteSiteNameTip',
      },
      {
        key: 'site.site_url',
        name: 'site[site_url]',
        label: 'components.configFields.websiteDomain',
        type: 'text',
        tip: 'components.configFields.siteSiteUrlTip',
      },
      {
        key: 'site.install_dir',
        name: 'site[install_dir]',
        label: 'components.configFields.installDir',
        type: 'text',
        tip: 'components.configFields.installDirTip',
      },
      {
        key: 'site.site_status',
        name: 'site[site_status]',
        label: 'components.configFields.siteStatus',
        type: 'radio',
        options: onOff,
        newRow: true,
      },
      {
        key: 'app.admin_login_verify',
        name: 'app[admin_login_verify]',
        label: 'components.configFields.appAdminLoginVerify',
        type: 'radio',
        options: onOff,
      },
      {
        key: 'site.site_close_tip',
        name: 'site[site_close_tip]',
        label: 'components.configFields.closeTip',
        type: 'textarea',
        newRow: true,
      },
      {
        key: 'site.site_images',
        name: 'site[site_images]',
        label: 'components.configFields.siteImages',
        type: 'site-brand',
      },
      {
        key: 'site.template_dir',
        name: 'site[template_dir]',
        label: 'components.configFields.siteTemplateDefault',
        type: 'select',
        optionsMetaKey: 'templates',
        newRow: true,
        tip: 'components.configFields.siteTemplateSettingsTip',
      },
      {
        key: 'site.mob_status',
        name: 'site[mob_status]',
        label: 'components.configFields.mobSite',
        type: 'radio',
        options: mobStatusOptions,
        tip: 'components.configFields.mobStatusTip',
        testid: 'site-mob-status',
      },
      {
        key: 'site.mob_template_dir',
        name: 'site[mob_template_dir]',
        label: 'components.configFields.mobTemplateOptional',
        type: 'select',
        optionsMetaKey: 'templates',
        allowClear: true,
        tip: 'components.configFields.mobTemplateOptionalTip',
      },
      {
        key: 'site.html_dir',
        name: 'site[html_dir]',
        label: 'components.configFields.htmlDirectory',
        type: 'text',
        placeholder: 'html',
        tip: 'components.configFields.templateSharedHtmlDirTip',
        testid: 'site-template-shared-html-dir',
        newRow: true,
      },
      {
        key: 'site.mob_html_dir',
        name: 'site[mob_html_dir]',
        label: 'components.configFields.mobHtmlDirectory',
        type: 'text',
        placeholder: 'html',
        tip: 'components.configFields.mobHtmlDirectoryTip',
        testid: 'site-template-mob-html-dir',
      },
      {
        key: 'site.mob_ads_dir',
        name: 'site[mob_ads_dir]',
        label: 'components.configFields.mobAdsDirectory',
        type: 'text',
        placeholder: 'ads',
        tip: 'components.configFields.mobAdsDirectoryTip',
        testid: 'site-template-mob-ads-dir',
      },
      {
        key: 'site.site_keywords',
        name: 'site[site_keywords]',
        label: 'components.configFields.keyword',
        type: 'text',
        tip: 'components.configFields.siteSiteKeywordsTip',
        newRow: true,
      },
      {
        key: 'site.site_description',
        name: 'site[site_description]',
        label: 'components.configFields.descInfo',
        type: 'text',
        tip: 'components.configFields.siteSiteDescriptionTip',
      },
      {
        key: 'site.site_icp',
        name: 'site[site_icp]',
        label: 'components.configFields.siteSiteIcp',
        type: 'text',
        tip: 'components.configFields.siteSiteIcpTip',
        newRow: true,
      },
      {
        key: 'site.site_qq',
        name: 'site[site_qq]',
        label: 'components.configFields.siteSiteQq',
        type: 'text',
        tip: 'components.configFields.siteSiteQqTip',
      },
      {
        key: 'site.site_email',
        name: 'site[site_email]',
        label: 'components.configFields.siteSiteEmail',
        type: 'text',
        tip: 'components.configFields.siteSiteQqTip',
      },
      {
        key: 'site.site_tj',
        name: 'site[site_tj]',
        label: 'components.configFields.siteSiteTj',
        type: 'textarea',
        newRow: true,
      },
      {
        key: 'site.mainland_ip_limit',
        name: 'site[mainland_ip_limit]',
        label: 'components.configFields.mainlandAreaLimit',
        type: 'radio',
        options: mainlandIpOptions,
        tip: 'components.configFields.siteMainlandIpLimitTip',
      },
      {
        key: 'site.site_polyfill',
        name: 'site[site_polyfill]',
        label: 'components.configFields.sitePolyfill',
        type: 'radio',
        options: onOff,
        tip: 'components.configFields.sitePolyfillTip',
      },
      {
        key: 'site.plugin_domain_deploy',
        name: 'site[plugin_domain_deploy]',
        label: 'components.configFields.sitePluginDomainDeploy',
        type: 'radio',
        options: onOff,
        tip: 'components.configFields.sitePluginDomainDeployTip',
      },
    ],
    SITE_TAB_WIRED_KEYS),
  },
  {
    id: 'config_publish',
    label: 'components.configFields.addressPublishPage',
    postPath: 'system/config',
    fields: [
      {
        key: 'site.publish_status',
        name: 'site[publish_status]',
        label: 'components.configFields.addressPublishPageSwitch',
        type: 'radio',
        options: onOff,
        tip: 'components.configFields.siteSitePublishStatusTip',
        testid: 'publish-status',
      },
      {
        key: 'site.publish_permanent',
        name: 'site[publish_permanent_text]',
        label: 'components.configFields.siteSitePublishPermanent',
        type: 'publish-permanent',
        textKey: 'site.publish_permanent_text',
        urlKey: 'site.publish_permanent_url',
        tip: 'components.configFields.siteSitePublishPermanentTip',
      },
      {
        key: 'site.publish_groups_ui',
        name: 'site[publish_groups]',
        label: 'components.configFields.domainGroup',
        type: 'publish-groups',
        groupsKey: 'site.publish_groups_ui',
        tip: 'components.configFields.sitePublishGroupsUiTip',
      },
      {
        key: 'site.publish_links',
        name: 'site[publish_links]',
        label: 'components.configFields.sitePublishLinks',
        type: 'textarea',
        rows: 3,
        tip: 'components.configFields.sitePublishLinksTip',
        testid: 'publish-links',
      },
    ],
  },
  {
    id: 'config_2',
    label: 'components.configFields.config2',
    postPath: 'system/config',
    fields: withWiredGuard([
      { key: 'legacy.pathinfo_depr', name: 'legacy[pathinfo_depr]', label: 'components.configFields.appPathinfoDepr', type: 'select', options: pathinfoDeprOptions, tip: 'components.configFields.appPathinfoDeprLegacyTip', testid: 'legacy-pathinfo-depr' },
      { key: 'legacy.url_html_suffix', name: 'legacy[url_html_suffix]', label: 'components.configFields.legacyUrlHtmlSuffix', type: 'text', tip: 'components.configFields.legacyUrlHtmlSuffixTip', testid: 'legacy-url-html-suffix' },
      { key: 'app.popedom_filter', name: 'app[popedom_filter]', label: 'components.configFields.dataPermissionFilter', type: 'radio', options: onOff, tip: 'components.configFields.appPopedomFilterTip' },
      { key: 'app.ajax_page', name: 'app[ajax_page]', label: 'components.configFields.appAjaxPage', type: 'radio', options: onOff, tip: 'components.configFields.appAjaxPageTip' },
      { key: 'app.wall_filter', name: 'app[wall_filter]', label: 'components.configFields.appWallFilter', type: 'radio', options: wallFilterOptions, tip: 'components.configFields.appWallFilterTip' },
      { key: 'app.show', name: 'app[show]', label: 'components.configFields.filterPageSwitch', type: 'radio', options: onOff },
      { key: 'app.show_verify', name: 'app[show_verify]', label: 'components.configFields.filterCaptcha', type: 'radio', options: onOff },
      { key: 'app.search', name: 'app[search]', label: 'components.configFields.searchSwitch', type: 'radio', options: onOff },
      { key: 'app.search_verify', name: 'app[search_verify]', label: 'components.configFields.searchCaptcha', type: 'radio', options: onOff },
      { key: 'app.search_len', name: 'app[search_len]', label: 'components.configFields.searchParamLength', type: 'text', tip: 'components.configFields.appSearchLenTip' },
      { key: 'app.search_timespan', name: 'app[search_timespan]', label: 'components.configFields.searchInterval', type: 'text', tip: 'components.configFields.appSearchTimespanTip' },
      { key: 'app.anti_scrape_api_enabled', name: 'app[anti_scrape_api_enabled]', label: 'components.configFields.appAntiScrapeApiEnabled', type: 'radio', options: onOff, tip: 'components.configFields.appAntiScrapeApiEnabledTip' },
      { key: 'app.anti_scrape_api_window_sec', name: 'app[anti_scrape_api_window_sec]', label: 'components.configFields.apiGlobalRateLimitWindowSecond', type: 'text' },
      { key: 'app.anti_scrape_api_max', name: 'app[anti_scrape_api_max]', label: 'components.configFields.apiGlobalRateLimitTimes', type: 'text' },
      { key: 'app.anti_scrape_api_search_window_sec', name: 'app[anti_scrape_api_search_window_sec]', label: 'components.configFields.appAntiScrapeApiSearchWindowSec', type: 'text' },
      { key: 'app.anti_scrape_api_search_max', name: 'app[anti_scrape_api_search_max]', label: 'components.configFields.appAntiScrapeApiSearchMax', type: 'text' },
      { key: 'app.anti_scrape_api_exempt', name: 'app[anti_scrape_api_exempt]', label: 'components.configFields.appAntiScrapeApiExempt', type: 'text', tip: 'components.configFields.appAntiScrapeApiExemptTip' },
      { key: 'app.anti_scrape_index_enabled', name: 'app[anti_scrape_index_enabled]', label: 'components.configFields.frontendAjaxRateLimit', type: 'radio', options: onOff, tip: 'components.configFields.appAntiScrapeIndexEnabledTip' },
      { key: 'app.anti_scrape_index_window_sec', name: 'app[anti_scrape_index_window_sec]', label: 'components.configFields.frontendAjaxWindowSecond', type: 'text' },
      { key: 'app.anti_scrape_index_max', name: 'app[anti_scrape_index_max]', label: 'components.configFields.frontendAjaxRateLimitTimes', type: 'text' },
      { key: 'app.admin_audit_enabled', name: 'app[admin_audit_enabled]', label: 'components.configFields.appAdminAuditEnabled', type: 'radio', options: onOff, tip: 'components.configFields.appAdminAuditEnabledTip' },
      { key: 'app.admin_audit_get', name: 'app[admin_audit_get]', label: 'components.configFields.appAdminAuditGet', type: 'radio', options: onOff, tip: 'components.configFields.appAdminAuditGetTip' },
      { key: 'app.admin_audit_encrypt', name: 'app[admin_audit_encrypt]', label: 'components.configFields.appAdminAuditEncrypt', type: 'radio', options: onOff, tip: 'components.configFields.appAdminAuditEncryptTip' },
      { key: 'app.admin_audit_crypto_secret', name: 'app[admin_audit_crypto_secret]', label: 'components.configFields.appAdminAuditCryptoSecret', type: 'text', secret: true, tip: 'components.configFields.appAdminAuditCryptoSecretTip' },
      { key: 'app.admin_audit_extra_redact', name: 'app[admin_audit_extra_redact]', label: 'components.configFields.appAdminAuditExtraRedact', type: 'textarea', tip: 'components.configFields.appAdminAuditExtraRedactTip' },
      { key: 'app.api_jwt_enabled', name: 'app[api_jwt_enabled]', label: 'components.configFields.appApiJwtEnabled', type: 'radio', options: onOff, tip: 'components.configFields.appApiJwtEnabledTip' },
      { key: 'app.api_jwt_secret', name: 'app[api_jwt_secret]', label: 'components.configFields.appApiJwtSecret', type: 'text', secret: true, tip: 'components.configFields.appApiJwtSecretTip' },
      { key: 'app.api_jwt_ttl', name: 'app[api_jwt_ttl]', label: 'components.configFields.ttlSecond', type: 'text' },
      { key: 'app.api_jwt_iss', name: 'app[api_jwt_iss]', label: 'components.configFields.appApiJwtIss', type: 'text' },
      { key: 'app.search_vod_rule', name: 'app[search_vod_rule][]', label: 'components.configFields.vodSearchRule', type: 'checkbox-group', options: searchVodRuleOptions, tip: 'components.configFields.appSearchVodRuleTip' },
      { key: 'app.content_lang_list', name: 'app[content_lang_list][]', label: 'components.configFields.frontendContentLanguage', type: 'select', multiple: true, options: CONTENT_LANG_OPTIONS, tip: 'components.configFields.appContentLangListTip' },
      { key: 'app.content_lang_default', name: 'app[content_lang_default]', label: 'components.configFields.defaultContentLanguage', type: 'select', options: CONTENT_LANG_OPTIONS, tip: 'components.configFields.appContentLangDefaultTip' },
      { key: 'app.search_art_rule', name: 'app[search_art_rule][]', label: 'components.configFields.artSearchRule', type: 'checkbox-group', options: searchArtRuleOptions, tip: 'components.configFields.appSearchVodRuleTip' },
      { key: 'app.vod_search_optimise', name: 'app[vod_search_optimise][]', label: 'components.configFields.vodSearchOptimize', type: 'checkbox-group', options: vodSearchOptimiseOptions, tip: 'components.configFields.appVodSearchOptimiseTip' },
      { key: 'app.vod_search_optimise_cache_minutes', name: 'app[vod_search_optimise_cache_minutes]', label: 'components.configFields.searchCacheMinute', type: 'text', tip: 'components.configFields.appVodSearchOptimiseCacheMinutesTip' },
      { key: 'app.copyright_status', name: 'app[copyright_status]', label: 'components.configFields.appCopyrightStatus', type: 'radio', options: copyrightStatusOptions },
      { key: 'app.copyright_notice', name: 'app[copyright_notice]', label: 'components.configFields.appCopyrightNotice', type: 'text' },
      { key: 'app.browser_junmp', name: 'app[browser_junmp]', label: 'components.configFields.appBrowserJunmp', type: 'radio', options: onOff, tip: 'components.configFields.appBrowserJunmpTip' },
      { key: 'app.page_404', name: 'app[page_404]', label: 'components.configFields.appPage404', type: 'text', tip: 'components.configFields.appPage404Tip' },
    ],
    SITE_TAB_WIRED_KEYS),
  },
  {
    id: 'config_3',
    label: 'components.configFields.config3',
    postPath: 'system/config',
    fields: withWiredGuard([
      { key: 'app.player_sort', name: 'app[player_sort]', label: 'components.configFields.playerOrder', type: 'radio', options: playerSortOptions, tip: 'components.configFields.appPlayerSortTip' },
      { key: 'app.encrypt', name: 'app[encrypt]', label: 'components.configFields.encryptAddress', type: 'select', options: encryptOptions },
      {
        key: 'app.search_hot',
        name: 'app[search_hot]',
        label: 'components.configFields.appSearchHot',
        type: 'text',
        tip: 'components.configFields.appSearchHotTip',
        testid: 'config-app-search-hot',
      },
      {
        key: 'app.art_extend_class',
        name: 'app[art_extend_class]',
        label: 'components.configFields.artExtendCategory',
        type: 'text',
        tip: 'components.configFields.appArtExtendClassTip',
      },
      {
        key: 'app.vod_extend_class',
        name: 'app[vod_extend_class]',
        label: 'components.configFields.vodExtendCategory',
        type: 'text',
        tip: 'components.configFields.appArtExtendClassTip',
      },
      {
        key: 'app.vod_extend_state',
        name: 'app[vod_extend_state]',
        label: 'components.configFields.vodResource',
        type: 'textarea',
        tip: 'components.configFields.appVodExtendStateTip',
      },
      {
        key: 'app.vod_extend_version',
        name: 'app[vod_extend_version]',
        label: 'components.configFields.vodVersion',
        type: 'text',
        tip: 'components.configFields.appVodExtendVersionTip',
      },
      {
        key: 'app.vod_extend_area',
        name: 'app[vod_extend_area]',
        label: 'components.configFields.vodArea',
        type: 'text',
        tip: 'components.configFields.appVodExtendAreaTip',
      },
      {
        key: 'app.vod_extend_lang',
        name: 'app[vod_extend_lang]',
        label: 'components.configFields.vodLanguage',
        type: 'text',
        tip: 'components.configFields.appVodExtendLangTip',
      },
      {
        key: 'app.vod_extend_year',
        name: 'app[vod_extend_year]',
        label: 'components.configFields.appVodExtendYear',
        type: 'text',
        tip: 'components.configFields.appVodExtendYearTip',
      },
      {
        key: 'app.vod_extend_weekday',
        name: 'app[vod_extend_weekday]',
        label: 'components.configFields.vodCycle',
        type: 'text',
        tip: 'components.configFields.appVodExtendWeekdayTip',
      },
      {
        key: 'app.actor_extend_area',
        name: 'app[actor_extend_area]',
        label: 'components.configFields.actorArea',
        type: 'text',
        tip: 'components.configFields.appActorExtendAreaTip',
      },
      {
        key: 'app.filter_words',
        name: 'app[filter_words]',
        label: 'components.configFields.appFilterWords',
        type: 'textarea',
        tip: 'components.configFields.appFilterWordsTip',
      },
      {
        key: 'app.extra_var',
        name: 'app[extra_var]',
        label: 'components.configFields.customParam',
        type: 'textarea',
        tip: 'components.configFields.appExtraVarTip',
      },
    ],
    SITE_TAB_WIRED_KEYS),
  },
  {
    id: 'config_aiseo',
    label: 'components.configFields.aiSeoConfig',
    postPath: 'system/configaiseo',
    fields: AI_SEO_FIELDS,
  },
  {
    id: 'config_aicover',
    label: 'components.configFields.aiVodCover',
    postPath: 'system/configaicover',
    fields: AI_COVER_FIELDS,
  },
  {
    id: 'config_pagecache',
    label: 'components.configFields.pageCache',
    // `page_cache` scope 走页面里的 save()（直接调 scope 接口）；`static` scope 的
    // 预热相关键（18U）与预热块同在这个 tab 里
    postPath: 'v11:page_cache',
    fields: [...PAGE_CACHE_FIELDS, ...STATIC_WARM_FIELDS, { key: 'static.warm_panel', name: 'static[warm_panel]', label: 'components.pageCacheWarm.title', type: 'page-cache-warm' }],
  },
  {
    id: 'config_urlrule',
    label: 'components.configFields.urlRule',
    // 走 `url_rule` scope（页面的 save() 直接调 api/urlRule），不再经 v11: 通道
    postPath: 'v11:url_rule',
    fields: [...URL_RULE_FIELDS, ...URL_RULE_ID_MODE_FIELDS, ...URL_RULE_ENCODE_FIELDS, ...URL_RULE_LEGACY_FIELDS],
  },
]

export function seoTabFields(): ConfigField[] {
  return SEO_MODULES.flatMap((mod) => [
    { key: `seo.${mod.key}.name`, name: `seo[${mod.key}][name]`, label: 'components.configFields.title', type: 'text' },
    { key: `seo.${mod.key}.key`, name: `seo[${mod.key}][key]`, label: 'components.configFields.keyword', type: 'text' },
    { key: `seo.${mod.key}.des`, name: `seo[${mod.key}][des]`, label: 'components.configFields.desc', type: 'text' },
  ])
}

export function configTabById(id: string) {
  return CONFIG_PAGE_TABS.find((tab) => tab.id === id)
}

/** 会员参数配置（对齐 v10 view_new/system/configuser） */
export const USER_CONFIG_FIELDS: ConfigField[] = [
  { key: 'user.status', name: 'user[status]', label: 'components.configFields.memberModule', type: 'radio', options: onOff, newRow: true },
  { key: 'user.reg_open', name: 'user[reg_open]', label: 'components.configFields.userRegOpen', type: 'radio', options: onOff, newRow: true },
  {
    key: 'user.reg_status',
    name: 'user[reg_status]',
    label: 'components.configFields.userRegStatus',
    type: 'radio',
    options: [
      { label: 'components.configFields.unAudit', value: '0' },
      { label: 'components.configFields.doneAudit', value: '1' },
    ],
    newRow: true,
  },
  {
    key: 'user.auth_external_url',
    name: 'user[auth_external_url]',
    label: 'components.configFields.userAuthExternalUrl',
    type: 'text',
    tip: 'components.configFields.userAuthExternalUrlTip',
    newRow: true,
  },
  { key: 'user.reg_phone_sms', name: 'user[reg_phone_sms]', label: 'components.configFields.userRegPhoneSms', type: 'radio', options: onOff, newRow: true },
  { key: 'user.reg_email_sms', name: 'user[reg_email_sms]', label: 'components.configFields.userRegEmailSms', type: 'radio', options: onOff, newRow: true },
  {
    key: 'user.email_white_hosts',
    name: 'user[email_white_hosts]',
    label: 'components.configFields.userEmailWhiteHosts',
    type: 'textarea',
    tip: 'components.configFields.userEmailWhiteHostsTip',
    newRow: true,
  },
  {
    key: 'user.email_black_hosts',
    name: 'user[email_black_hosts]',
    label: 'components.configFields.userEmailBlackHosts',
    type: 'textarea',
    tip: 'components.configFields.userEmailBlackHostsTip',
    newRow: true,
  },
  { key: 'user.reg_verify', name: 'user[reg_verify]', label: 'components.configFields.userRegVerify', type: 'radio', options: onOff, newRow: true },
  { key: 'user.login_verify', name: 'user[login_verify]', label: 'components.configFields.userLoginVerify', type: 'radio', options: onOff, newRow: true },
  { key: 'user.reg_points', name: 'user[reg_points]', label: 'components.configFields.userRegPoints', type: 'text', tip: 'components.configFields.userRegPointsTip', newRow: true },
  { key: 'user.reg_num', name: 'user[reg_num]', label: 'components.configFields.perIpLimit', type: 'text', tip: 'components.configFields.userRegNumTip', newRow: true },
  { key: 'user.cash_status', name: 'user[cash_status]', label: 'components.configFields.withdrawStatus', type: 'radio', options: onOff, newRow: true },
  { key: 'user.cash_ratio', name: 'user[cash_ratio]', label: 'components.configFields.payScale', type: 'text', tip: 'components.configFields.userCashRatioTip', newRow: true },
  { key: 'user.cash_min', name: 'user[cash_min]', label: 'components.configFields.userCashMin', type: 'text', tip: 'components.configFields.userCashMinTip' },
  {
    key: 'user.trysee',
    name: 'user[trysee]',
    label: 'components.configFields.trySeeDuration',
    type: 'text',
    tip: 'components.configFields.userTryseeTip',
    newRow: true,
  },
  {
    key: 'user.vod_points_type',
    name: 'user[vod_points_type]',
    label: 'components.configFields.vodChargeMethod',
    type: 'radio',
    options: [
      { label: 'components.configFields.perEpisode', value: '0' },
      { label: 'components.configFields.perData', value: '1' },
    ],
    newRow: true,
  },
  {
    key: 'user.art_points_type',
    name: 'user[art_points_type]',
    label: 'components.configFields.artChargeMethod',
    type: 'radio',
    options: [
      { label: 'components.configFields.perPage', value: '0' },
      { label: 'components.configFields.perData', value: '1' },
    ],
    newRow: true,
  },
  {
    key: 'user.manga_points_type',
    name: 'user[manga_points_type]',
    label: 'components.configFields.mangaPointsDeduct',
    type: 'radio',
    options: [
      { label: 'components.configFields.byChapterDeduct', value: '0' },
      { label: 'components.configFields.byVolumeDeduct', value: '1' },
    ],
    newRow: true,
  },
  { key: 'user.portrait_status', name: 'user[portrait_status]', label: 'components.configFields.avatarUpload', type: 'radio', options: onOff, newRow: true },
  { key: 'user.portrait_size', name: 'user[portrait_size]', label: 'components.configFields.userPortraitSize', type: 'text', tip: 'components.configFields.userPortraitSizeTip', newRow: true },
  { key: 'user.filter_words', name: 'user[filter_words]', label: 'components.configFields.usernameFilter', type: 'textarea', newRow: true },
]

/** 评论留言配置（configuser 第二 Tab，对齐 configcomment） */
export const USER_COMMENT_CONFIG_FIELDS: ConfigField[] = [
  { key: 'gbook.status', name: 'gbook[status]', label: 'components.configFields.gbookStatus', type: 'radio', options: onOff, tip: 'components.configFields.gbookStatusTip' },
  { key: 'gbook.audit', name: 'gbook[audit]', label: 'components.configFields.gbookWhetherAudit', type: 'radio', options: onOff },
  { key: 'gbook.login', name: 'gbook[login]', label: 'components.configFields.gbookLogin', type: 'radio', options: onOff },
  { key: 'gbook.verify', name: 'gbook[verify]', label: 'components.configFields.gbookCaptcha', type: 'radio', options: onOff },
  { key: 'gbook.pagesize', name: 'gbook[pagesize]', label: 'components.configFields.gbookPagesize', type: 'text' },
  { key: 'gbook.timespan', name: 'gbook[timespan]', label: 'components.configFields.gbookTimeInterval', type: 'text', tip: 'components.configFields.unitSecondTip' },
  { key: 'comment.status', name: 'comment[status]', label: 'components.configFields.commentStatus', type: 'radio', options: onOff, tip: 'components.configFields.whetherOpenCommentTip' },
  { key: 'comment.audit', name: 'comment[audit]', label: 'components.configFields.commentWhetherAudit', type: 'radio', options: onOff },
  { key: 'comment.login', name: 'comment[login]', label: 'components.configFields.commentLogin', type: 'radio', options: onOff },
  { key: 'comment.verify', name: 'comment[verify]', label: 'components.configFields.commentCaptcha', type: 'radio', options: onOff },
  { key: 'comment.pagesize', name: 'comment[pagesize]', label: 'components.configFields.commentPagesize', type: 'text' },
  { key: 'comment.timespan', name: 'comment[timespan]', label: 'components.configFields.commentTimeInterval', type: 'text', tip: 'components.configFields.unitSecondTip' },
]

/**
 * 纠正自动生成页里把开关写成 text/textarea 的偏差。
 * 仅在字段未声明 options 的 select、或明显开关键类键时生效。
 */
export function coerceSystemConfigFields(fields: ConfigField[]): ConfigField[] {
  const langOptions = [
    { label: 'components.configFields.auto', value: 'auto' },
    { label: '中文', value: 'zh' }, // i18n-ignore：语言自称
    { label: 'English', value: 'en' },
    { label: '日本語', value: 'ja' }, // i18n-ignore：语言自称
    { label: '한국어', value: 'ko' },
    { label: 'Français', value: 'fr' },
    { label: 'Español', value: 'es' },
    { label: 'Deutsch', value: 'de' },
    { label: 'Português', value: 'pt' },
  ]
  return fields.map((field) => {
    const key = field.key
    const leaf = key.split('.').pop() || key
    if (leaf === 'response_language') {
      return { ...field, type: 'select', options: field.options?.length ? field.options : langOptions }
    }
    if (/(^|\.)(api_key|password)$/.test(key) || leaf.endsWith('_api_key')) {
      return { ...field, type: 'text', secret: true }
    }
    const onOffLeaf =
      /^(status|enabled|verify|login|audit|open|debug_log)$/.test(leaf) ||
      leaf.endsWith('_enabled') ||
      leaf.endsWith('_status') ||
      leaf.endsWith('_open') ||
      leaf.endsWith('_sms') ||
      leaf === 'require_login' ||
      leaf === 'auto_adopt_empty' ||
      leaf === 'use_ai_search_credentials' ||
      leaf === 'reg_open' ||
      leaf === 'reg_verify' ||
      leaf === 'login_verify'
    if (onOffLeaf && (field.type === 'text' || field.type === 'textarea' || field.type === 'switch')) {
      return { ...field, type: 'radio', options: field.options?.length ? field.options : onOff }
    }
    if (field.type === 'select' && (!field.options || field.options.length === 0) && !field.optionsMetaKey) {
      return { ...field, type: 'text' }
    }
    if (field.type === 'textarea' && !/hosts|words|domains|filter|route|seed|query|content|des|tip/.test(leaf)) {
      // 短配置误标成 textarea（如 rate_limit_window）→ 改回单行
      if (!/(status|enabled)$/.test(leaf)) {
        return { ...field, type: 'text' }
      }
    }
    return field
  })
}
