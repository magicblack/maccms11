/**
 * ：标签向导「v10 标签」输出，照 v10 `view_new/template/wizard.html` 的 `labelcreate()`——
 * 12 类、每类参数顺序（`p` 数组）、字段行（`c` 数组）与输出格式逐字一致，生成的标签可直接放进 v10 兼容模板。
 * 与 v10 的差异只有一处：年份类另提供 `by` 与 `ids`（issue 验收要求；v11 渲染器对年份类只读 order/start/num，多出的属性忽略）。
 */

export const V10_WIZARD_CATEGORIES = [
  'link',
  'type',
  'topic',
  'art',
  'vod',
  'area',
  'lang',
  'year',
  'letter',
  'tag',
  'gbook',
  'comment',
] as const

export type V10WizardCategory = (typeof V10_WIZARD_CATEGORIES)[number]

/** 参数表单控件：select 的选项值照 v10；`custom` 选项表示改填下方文本框（v10 的「自定义ids」） */
export type V10ParamDef =
  | { name: string; kind: 'select'; options: { value: string; labelKeys: string[] }[]; custom?: boolean }
  | { name: string; kind: 'input'; defaultValue: string }

export const V10_CUSTOM = '__custom__'

const ORDER_DESC_FIRST = [
  { value: 'desc', labelKeys: ['admin_template_reverse_order'] },
  { value: 'asc', labelKeys: ['admin_template_positive_order'] },
]
const ORDER_ASC_FIRST = [ORDER_DESC_FIRST[1], ORDER_DESC_FIRST[0]]

const BY_CONTENT = [
  { value: 'time', labelKeys: ['update_time'] },
  { value: 'time_add', labelKeys: ['add_time'] },
  { value: 'id', labelKeys: ['id'] },
  { value: 'hits', labelKeys: ['hits'] },
  { value: 'hits_day', labelKeys: ['hits_day'] },
  { value: 'hits_week', labelKeys: ['hits_week'] },
  { value: 'hits_month', labelKeys: ['hits_month'] },
  { value: 'up', labelKeys: ['up'] },
  { value: 'down', labelKeys: ['hate'] },
  { value: 'level', labelKeys: ['level'] },
]
const BY_SORT_ID = [
  { value: 'sort', labelKeys: ['sort'] },
  { value: 'id', labelKeys: ['id'] },
]
const BY_TIME_ID = [
  { value: 'time', labelKeys: ['time'] },
  { value: 'id', labelKeys: ['id'] },
]
const LEVEL = [
  { value: 'all', labelKeys: ['all'] },
  ...[1, 2, 3, 4, 5].map((n) => ({ value: String(n), labelKeys: ['level', `#${n}`] })),
]
const IDS_ALL_CUSTOM = [
  { value: 'all', labelKeys: ['all'] },
  { value: V10_CUSTOM, labelKeys: ['diy_ids'] },
]
const PAGING = [
  { value: 'false', labelKeys: ['not'] },
  { value: 'true', labelKeys: ['yes'] },
]

function sel(name: string, options: { value: string; labelKeys: string[] }[], custom = false): V10ParamDef {
  return { name, kind: 'select', options, custom }
}

function input(name: string, defaultValue: string): V10ParamDef {
  return { name, kind: 'input', defaultValue }
}

/** 每类的表单控件（照 v10 页面上实际存在的控件；`p` 里有但页面没控件的参数 v10 也不输出） */
export function v10ParamDefs(category: V10WizardCategory, currentYear: number): V10ParamDef[] {
  switch (category) {
    case 'link':
      return [
        sel('order', ORDER_DESC_FIRST),
        sel('by', BY_SORT_ID),
        sel('type', [
          { value: 'all', labelKeys: ['all'] },
          { value: 'font', labelKeys: ['admin_link_text_link'] },
          { value: 'pic', labelKeys: ['admin_link_pic_link'] },
        ]),
      ]
    case 'tag':
      return [sel('order', ORDER_ASC_FIRST), input('tag', 'aa,bb,cc,dd')]
    case 'area':
    case 'lang':
    case 'letter':
      return [sel('order', ORDER_ASC_FIRST)]
    case 'year':
      return [
        sel('order', ORDER_DESC_FIRST),
        sel('by', [{ value: '', labelKeys: ['all'] }, { value: 'rnd', labelKeys: ['rnd_data'] }]),
        input('start', '2000'),
        input('end', String(currentYear)),
        input('ids', ''),
      ]
    case 'type':
      return [
        sel('order', ORDER_ASC_FIRST),
        sel('by', BY_SORT_ID),
        sel('mid', [
          { value: '', labelKeys: ['all'] },
          { value: '1', labelKeys: ['vod'] },
          { value: '2', labelKeys: ['art'] },
        ]),
        sel(
          'ids',
          [
            { value: 'all', labelKeys: ['all'] },
            { value: 'parent', labelKeys: ['typeParent'] },
            { value: 'child', labelKeys: ['typeChild'] },
            { value: V10_CUSTOM, labelKeys: ['diy_ids'] },
          ],
          true,
        ),
      ]
    case 'topic':
      return [sel('order', ORDER_DESC_FIRST), sel('by', BY_CONTENT), sel('ids', IDS_ALL_CUSTOM, true), input('num', '10'), sel('paging', PAGING)]
    case 'art':
      return [
        sel('order', ORDER_DESC_FIRST),
        sel('by', [...BY_CONTENT, { value: 'rnd', labelKeys: ['rnd_data'] }]),
        sel('level', LEVEL),
        sel('ids', IDS_ALL_CUSTOM, true),
        input('num', '10'),
        sel('paging', PAGING),
      ]
    case 'vod':
      return [
        sel('order', ORDER_DESC_FIRST),
        sel('by', [...BY_CONTENT, { value: 'rnd', labelKeys: ['rnd_data'] }]),
        sel('level', LEVEL),
        sel('type', IDS_ALL_CUSTOM, true),
        sel('ids', IDS_ALL_CUSTOM, true),
        input('num', '10'),
        sel('paging', PAGING),
      ]
    case 'gbook':
      return [sel('order', ORDER_DESC_FIRST), sel('by', BY_TIME_ID), input('num', '10'), sel('paging', PAGING)]
    case 'comment':
      return [sel('order', ORDER_DESC_FIRST), sel('by', BY_TIME_ID), input('num', '10'), sel('paging', PAGING)]
  }
}

/** v10 `labelcreate()` 的 `p`：属性输出顺序 */
const PARAM_ORDER: Record<V10WizardCategory, string[]> = {
  link: ['order', 'by', 'type'],
  gbook: ['order', 'by', 'num'],
  comment: ['order', 'by', 'num'],
  letter: ['order', 'by'],
  tag: ['order', 'by', 'tag', 'table'],
  area: ['order', 'by'],
  lang: ['order', 'by'],
  year: ['order', 'by', 'start', 'end', 'ids'],
  type: ['order', 'by', 'mid', 'ids'],
  topic: ['order', 'by', 'num', 'paging', 'ids'],
  art: ['order', 'by', 'num', 'paging', 'ids', 'type', 'level'],
  vod: ['order', 'by', 'num', 'paging', 'ids', 'type', 'level'],
}

/** v10 `labelcreate()` 的 `c`：[字段（`key`、`x` 表示 `$vo.x`、`:` 开头为函数调用）, 说明的语言键（多个拼接）] */
type FieldRow = [string, string[]]
const f = (field: string, ...keys: string[]): FieldRow => [field, keys]

const FIELDS: Record<V10WizardCategory, FieldRow[]> = {
  link: [f('key', 'serial_num'), f('link_id', 'id'), f('link_name', 'name'), f('link_type', 'genre'), f('link_logo', 'logo'), f('link_url', 'url')],
  gbook: [
    f('key', 'serial_num'),
    f('gbook_id', 'id'),
    f('gbook_name', 'nickname'),
    f('gbook_content', 'content'),
    f('gbook_ip', 'ip'),
    f('gbook_time', 'time'),
    f('gbook_reply', 'admin_template_reply_content'),
    f('gbook_reply_time', 'reply_time'),
  ],
  comment: [
    f('key', 'serial_num'),
    f('comment_id', 'id'),
    f('comment_name', 'nickname'),
    f('comment_content', 'content'),
    f('comment_ip', 'ip'),
    f('comment_time', 'time'),
  ],
  letter: [f('key', 'serial_num'), f('letter_name', 'name'), f(':mac_url_vod_search(["letter"=>$vo.letter_name])', 'admin_template_filter_search')],
  tag: [f('key', 'serial_num'), f('tag_name', 'name'), f(':mac_url_vod_search(["tag"=>$vo.tag_name])', 'admin_template_filter_search')],
  area: [f('key', 'serial_num'), f('area_name', 'name'), f(':mac_url_vod_search(["area"=>$vo.area_name])', 'admin_template_filter_search')],
  lang: [f('key', 'serial_num'), f('lang_name', 'name'), f(':mac_url_vod_search(["lang"=>$vo.lang_name])', 'admin_template_filter_search')],
  year: [f('key', 'serial_num'), f('year_name', 'name'), f(':mac_url_vod_search(["year"=>$vo.year_name])', 'admin_template_filter_search')],
  type: [
    f('key', 'serial_num'),
    f('type_id', 'id'),
    f('type_name', 'name'),
    f('type_en', 'en'),
    f('type_pid', 'parent_type_id'),
    f('type_sort', 'sort'),
    f('type_title', 'seo_title'),
    f('type_key', 'seo_key'),
    f('type_des', 'seo_des'),
    f(':mac_url_type($vo)', 'url'),
  ],
  topic: [
    f('key', 'serial_num'),
    f('topic_id', 'id'),
    f('topic_name', 'name'),
    f('topic_en', 'en'),
    f('topic_sort', 'sort'),
    f('topic_title', 'seo_title'),
    f('topic_key', 'seo_key'),
    f('topic_des', 'seo_des'),
    f('topic_link', 'url'),
    f('topic_count', 'admin_topic_count'),
    f('topic_pic', 'pic'),
    f('topic_pic_thumb', 'pic_thumb'),
    f('topic_pic_slide', 'slide'),
    f('topic_time_add', 'add_time'),
    f('topic_time', 'update_time'),
    f('topic_level', 'level'),
    f('topic_hits', 'hits'),
    f('topic_hits_day', 'hits_day'),
    f('topic_hits_week', 'hits_week'),
    f('topic_hits_month', 'hits_month'),
    f('topic_up', 'up'),
    f('topic_down', 'hate'),
    f('topic_score', 'score'),
    f('topic_score_all', 'score_all'),
    f('topic_score_num', 'score_num'),
    f('topic_content', 'content'),
    f('topic_remarks', 'remarks'),
    f('topic_tag', 'tag'),
    f(':mac_url_topic_detail($vo)', 'url'),
  ],
  art: [
    f('key', 'serial_num'),
    f('art_id', 'id'),
    f('art_name', 'name'),
    f('art_en', 'en'),
    f('art_sub', 'sub'),
    f('art_from', 'from'),
    f('art_content', 'content'),
    f('art_remarks', 'remarks'),
    f('art_author', 'author'),
    f('art_color', 'color'),
    f('art_hits', 'hits'),
    f('art_hits_day', 'hits_day'),
    f('art_hits_week', 'hits_week'),
    f('art_hits_month', 'hits_month'),
    f('art_up', 'up'),
    f('art_down', 'hate'),
    f('art_pic', 'pic'),
    f('art_pic_thumb', 'pic_thumb'),
    f('art_pic_slide', 'slide'),
    f('art_time_add', 'add_time'),
    f('art_time', 'update_time'),
    f('art_blurb', 'blurb'),
    f('art_jumpurl', 'jumpurl'),
    f('art_level', 'level'),
    f('art_letter', 'letter'),
    f('art_tag', 'tag'),
    f('art_class', 'class'),
    f(':mac_url_art_detail($vo)', 'url'),
    f('type.type_id', 'type_id'),
    f('type.type_id_1', 'parent_type_id'),
    f('type.type_name', 'type_name'),
    f('type.type_en', 'en'),
    f('type.type_key', 'seo_key'),
    f('type.type_des', 'seo_des'),
    f('type.type_title', 'seo_title'),
    f(':mac_url_type($vo.type)', 'type', 'url'),
  ],
  vod: [
    f('key', 'serial_num'),
    f('vod_id', 'id'),
    f('vod_name', 'name'),
    f('vod_en', 'en'),
    f('vod_sub', 'sub'),
    f('vod_content', 'content'),
    f('vod_remarks', 'remarks'),
    f('vod_blurb', 'blurb'),
    f('vod_letter', 'letter'),
    f('vod_total', 'admin_vod_total'),
    f('vod_serial', 'admin_vod_serial'),
    f('vod_tv', 'admin_vod_tv'),
    f('vod_weekday', 'admin_vod_weekday'),
    f('vod_version', 'admin_vod_version'),
    f('vod_isend', 'admin_vod_isend'),
    f('vod_author', 'author'),
    f('vod_jumpurl', 'jumpurl'),
    f('vod_color', 'color'),
    f('vod_hits', 'hits'),
    f('vod_hits_day', 'hits_day'),
    f('vod_hits_week', 'hits_week'),
    f('vod_hits_month', 'hits_month'),
    f('vod_up', 'up'),
    f('vod_down', 'hate'),
    f('vod_time_add', 'add_time'),
    f('vod_time', 'update_time'),
    f('vod_level', 'level'),
    f('vod_state', 'admin_vod_state'),
    f('vod_pic', 'pic'),
    f('vod_pic_thumb', 'pic_thumb'),
    f('vod_pic_slide', 'slide'),
    f('vod_tag', 'tag'),
    f('vod_actor', 'actor'),
    f('vod_director', 'director'),
    f('vod_area', 'area'),
    f('vod_year', 'years'),
    f('vod_stint_play', 'admin_vod_stint_play'),
    f('vod_stint_down', 'admin_vod_stint_down'),
    f('vod_score', 'score'),
    f('vod_score_all', 'score_all'),
    f('vod_score_num', 'score_num'),
    f('vod_duration', 'admin_vod_duration'),
    f('vod_play_from', 'playFrom'),
    f('vod_down_from', 'downFrom'),
    f(':mac_url_vod_detail($vo)', 'url'),
    f(':mac_url_vod_play($vo,1,1)', 'play', 'url'),
    f(':mac_url_vod_down($vo,1,1)', 'down', 'url'),
    f('type.type_id', 'type_id'),
    f('type.type_id_1', 'parent_type_id'),
    f('type.type_name', 'type_name'),
    f('type.type_en', 'type', 'en'),
    f('type.type_key', 'type', 'seo_key'),
    f('type.type_des', 'type', 'seo_des'),
    f('type.type_title', 'type', 'seo_title'),
    f(':mac_url_type($vo.type)', 'type', 'url'),
  ],
}

/**
 * 照 v10 `labelcreate()` 拼标签：属性按 `p` 顺序、只输出非空值；字段行 `\t{$vo.x}  说明`。
 *
 * @param values 参数名 => 生效值（自定义 ids 已由调用方换成文本框里的值）
 * @param label  语言键 => 说明文字
 * @param joiner 多个说明片段的连接符（中日文空串，其它语言空格）
 */
export function buildV10Label(
  category: V10WizardCategory,
  values: Record<string, string>,
  label: (key: string) => string,
  joiner = '',
): string {
  const attrs = PARAM_ORDER[category]
    .filter((name) => values[name] !== undefined && values[name] !== '')
    .map((name) => `${name}="${values[name]}"`)
    .join(' ')
  let s = `{maccms:${category} ${attrs}}\n`
  for (const [field, keys] of FIELDS[category]) {
    const text = keys.map(label).join(joiner)
    if (field === 'key') s += `\t{$key}  ${text}\n`
    else if (field.startsWith(':')) s += `\t{${field}}  ${text}\n`
    else s += `\t{$vo.${field}}  ${text}\n`
  }
  return `${s}{/maccms:${category}}`
}

/** 选项说明：语言键依次翻译后拼接，`#n` 原样输出 n */
export function v10OptionLabel(keys: string[], label: (key: string) => string, joiner = ''): string {
  return keys.map((k) => (k.startsWith('#') ? k.slice(1) : label(k))).join(joiner)
}
