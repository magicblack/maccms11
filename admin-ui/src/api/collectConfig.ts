/**
 * v11 采集全局配置 `GET/PUT /admin/config/collect`，以及照 v10「采集参数配置」放在同一页签里的
 * `provide.ingest_inrule_<t>`/`ingest_uprule_<t>`（v10 全站一份的入库重复/二次更新规则）与
 * `provide.ingest_status_<t>`（v10 `collect.<t>.status` 迁移时拆出的站外入库审核状态）。
 *
 * ：表单字段照 v10 `configcollect.html` 七个类型页签 + 采集词库页签全量补齐。页面状态是按 v11 键平铺的
 * `values`（列表类键在表单里是逗号串），这里负责读写换算；取值范围由后端校验（越界 422），前端不钳制。
 */
import { http } from '@/adapters/http'
import type { CollectConfig } from '@/api/generated/models/collectConfig'

export const V11_SECRET_MASK = '********'

/** v10 采集参数页的七个类型页签（顺序照 v10） */
export const COLLECT_TABS = ['vod', 'art', 'actor', 'role', 'website', 'comment', 'manga'] as const
export type CollectTab = (typeof COLLECT_TABS)[number]

/** 每个类型页签有哪些字段（照 v10 `configcollect.html`） */
export const COLLECT_TAB_FIELDS: Record<CollectTab, { hits: boolean; updown: boolean; score: boolean; pic: boolean; tag: boolean; pse: boolean }> = {
  vod: { hits: true, updown: true, score: true, pic: true, tag: true, pse: true },
  art: { hits: true, updown: true, score: true, pic: true, tag: true, pse: true },
  actor: { hits: true, updown: true, score: true, pic: true, tag: false, pse: true },
  role: { hits: true, updown: true, score: true, pic: true, tag: false, pse: true },
  website: { hits: true, updown: true, score: true, pic: true, tag: false, pse: true },
  comment: { hits: false, updown: true, score: false, pic: false, tag: false, pse: true },
  manga: { hits: false, updown: false, score: false, pic: true, tag: false, pse: false },
}

/** v10 中审核状态与站外入库共用一个键的类型：v11 迁移拆成 `collect.status_<t>` + `provide.ingest_status_<t>`，表单一个单选同时写两处 */
export const COLLECT_STATUS_MIRRORED: readonly CollectTab[] = ['actor', 'role', 'website']

/** inrule/uprule 复选项：字母 → v10 文案键（`views.system.configcollect.v10.letter.*`，多个键拼接）；`fixed` = v10 恒勾选且禁用 */
export type CollectRuleOption = { value: string; labels: string[]; fixed?: boolean }

const opt = (value: string, labels: string[], fixed = false): CollectRuleOption => ({ value, labels, fixed })

export const COLLECT_INRULE: Record<CollectTab, CollectRuleOption[]> = {
  vod: [
    opt('a', ['name']), opt('b', ['type']), opt('c', ['years']), opt('d', ['area']),
    opt('e', ['lang']), opt('f', ['actor']), opt('g', ['director']), opt('h', ['douban_id']),
  ],
  art: [opt('a', ['name'], true), opt('b', ['type'])],
  actor: [opt('a', ['actor_name'], true), opt('c', ['type']), opt('b', ['sex'])],
  role: [opt('a', ['role_name'], true), opt('b', ['vod_name', 'or', 'douban_id'], true), opt('c', ['actor_name']), opt('d', ['director'])],
  website: [opt('a', ['name'], true), opt('b', ['type']), opt('c', ['jumpurl'])],
  comment: [opt('a', ['rel_name', 'or', 'douban_id'], true), opt('b', ['comment_content']), opt('c', ['comment_name'])],
  manga: [opt('a', ['name']), opt('b', ['type'])],
}

export const COLLECT_UPRULE: Record<CollectTab, CollectRuleOption[]> = {
  vod: [
    opt('a', ['playurl']), opt('b', ['downurl']), opt('c', ['serial']), opt('d', ['remarks']), opt('e', ['director']),
    opt('f', ['actor']), opt('g', ['years']), opt('h', ['area']), opt('i', ['lang']), opt('j', ['pic']), opt('k', ['content']),
    opt('l', ['TAG']), opt('m', ['sub']), opt('n', ['class']), opt('o', ['writer']), opt('p', ['version']), opt('q', ['state']),
    opt('r', ['blurb']), opt('s', ['tv']), opt('t', ['weekday']), opt('u', ['total']), opt('v', ['isend']), opt('w', ['plot']),
  ],
  art: [opt('a', ['content']), opt('b', ['author']), opt('c', ['from']), opt('d', ['pic']), opt('e', ['TAG']), opt('f', ['blurb'])],
  actor: [opt('a', ['content']), opt('b', ['blurb']), opt('c', ['remarks']), opt('d', ['works']), opt('e', ['pic'])],
  role: [opt('a', ['content']), opt('b', ['remarks']), opt('c', ['pic'])],
  website: [opt('a', ['content']), opt('b', ['blurb']), opt('c', ['remarks']), opt('d', ['jumpurl']), opt('e', ['pic'])],
  // v10 表单这一栏是空的，但 `Collect.php:2772` 读 `a`（更新时间），v11 的 `CollectRuleLetters` 照代码收了这个字母
  comment: [opt('a', ['update_time'])],
  manga: [opt('a', ['playurl'])],
}

/** 采集词库页签（v10 `configcollect_7`，顺序照 v10） */
export const COLLECT_WORDS_KEYS = [
  'namewords_vod', 'thesaurus_vod', 'playerwords_vod', 'areawords_vod', 'langwords_vod', 'words_vod',
  'thesaurus_art', 'words_art', 'thesaurus_actor', 'words_actor', 'thesaurus_role', 'words_role',
  'thesaurus_website', 'words_website', 'thesaurus_comment', 'words_comment',
] as const

type FieldKind = 'int' | 'bool' | 'list' | 'text'

/** 本页读写的全部 `collect` 键及其类型（`list` = string_list，表单里是逗号串） */
export const COLLECT_FIELD_KINDS: Record<string, FieldKind> = (() => {
  const kinds: Record<string, FieldKind> = { page_interval_seconds: 'int', urlrole: 'int' }
  for (const t of COLLECT_TABS) {
    const f = COLLECT_TAB_FIELDS[t]
    kinds[`status_${t}`] = 'int'
    kinds[`filter_${t}`] = 'list'
    if (f.hits) Object.assign(kinds, { [`hits_start_${t}`]: 'int', [`hits_end_${t}`]: 'int' })
    if (f.updown) Object.assign(kinds, { [`updown_start_${t}`]: 'int', [`updown_end_${t}`]: 'int' })
    if (f.score) kinds[`score_${t}`] = 'bool'
    if (f.pic) kinds[`sync_pic_${t}`] = 'bool'
    if (f.tag) kinds[`tag_${t}`] = 'bool'
    if (f.pse) Object.assign(kinds, { [`psernd_${t}`]: 'bool', [`psesyn_${t}`]: 'bool' })
  }
  for (const k of ['class_filter_vod', 'psename_vod', 'pseplayer_vod', 'psearea_vod', 'pselang_vod']) kinds[k] = 'bool'
  for (const k of COLLECT_WORDS_KEYS) kinds[k] = 'text'
  return kinds
})()

export type CollectFormValue = number | boolean | string | null
export type CollectRulesUi = Record<CollectTab, { inrule: string[]; uprule: string[] }>

export type CollectConfigUi = {
  values: Record<string, CollectFormValue>
  rules: CollectRulesUi
}

/** v10 过滤词「多个用,号分隔」；也接受换行与全角逗号 */
function textToList(text: string): string[] {
  return text
    .split(/[,，\r\n]+/)
    .map((s) => s.trim())
    .filter(Boolean)
}

export function v11CollectToUi(collect: CollectConfig, provide: Record<string, unknown>): CollectConfigUi {
  const raw = collect as unknown as Record<string, unknown>
  const values: Record<string, CollectFormValue> = {}
  for (const [key, kind] of Object.entries(COLLECT_FIELD_KINDS)) {
    const v = raw[key]
    if (kind === 'bool') values[key] = Boolean(v)
    else if (kind === 'int') values[key] = v === null || v === undefined ? null : Number(v)
    else if (kind === 'list') values[key] = (Array.isArray(v) ? (v as string[]) : []).join(',')
    else values[key] = String(v ?? '')
  }
  const rules = {} as CollectRulesUi
  for (const t of COLLECT_TABS) {
    const list = (k: string) => (Array.isArray(provide[k]) ? (provide[k] as string[]).map(String) : [])
    // v10 恒勾选的字母显示为勾选（库里即使缺了也补上，提交时同样带上）
    const withFixed = (opts: CollectRuleOption[], picked: string[]) => [...new Set([...opts.filter((o) => o.fixed).map((o) => o.value), ...picked])]
    rules[t] = {
      inrule: withFixed(COLLECT_INRULE[t], list(`ingest_inrule_${t}`)),
      uprule: withFixed(COLLECT_UPRULE[t], list(`ingest_uprule_${t}`)),
    }
  }
  return { values, rules }
}

export function uiCollectToV11Update(ui: CollectConfigUi): { collect: Record<string, unknown>; provide: Record<string, unknown> } {
  const collect: Record<string, unknown> = {}
  for (const [key, kind] of Object.entries(COLLECT_FIELD_KINDS)) {
    const v = ui.values[key]
    if (kind === 'bool') collect[key] = Boolean(v)
    // ：数字框清空时提交 0（后端这些键都不接受 null）。等同 v10：表单留空存 ''，`Collect.php` 判
    // `hits_start>0 && hits_end>0` 不成立即不随机；v11 消费方同样「起止任一为 0 不写」。
    else if (kind === 'int') collect[key] = v === null || v === '' ? 0 : Number(v)
    else if (kind === 'list') collect[key] = textToList(String(v ?? ''))
    else collect[key] = String(v ?? '')
  }
  const provide: Record<string, unknown> = {}
  for (const t of COLLECT_TABS) {
    // v10 恒勾选（disabled）的字母照样提交，与 v10 表单提交值一致
    const withFixed = (opts: CollectRuleOption[], picked: string[]) =>
      opts.filter((o) => o.fixed || picked.includes(o.value)).map((o) => o.value)
    provide[`ingest_inrule_${t}`] = withFixed(COLLECT_INRULE[t], ui.rules[t].inrule)
    provide[`ingest_uprule_${t}`] = withFixed(COLLECT_UPRULE[t], ui.rules[t].uprule)
  }
  for (const t of COLLECT_STATUS_MIRRORED) provide[`ingest_status_${t}`] = collect[`status_${t}`]
  return { collect, provide }
}

export async function fetchCollectConfig(): Promise<CollectConfigUi> {
  const [collect, provide] = await Promise.all([
    http.get<CollectConfig>('/admin/config/collect'),
    http.get<Record<string, unknown>>('/admin/config/provide'),
  ])
  return v11CollectToUi(collect, provide)
}

/** 先写 collect（越界值在这里 422，provide 就不写），再写 provide 的入库规则与镜像的审核状态 */
export async function saveCollectConfig(ui: CollectConfigUi): Promise<void> {
  const body = uiCollectToV11Update(ui)
  await http.put('/admin/config/collect', body.collect)
  await http.put('/admin/config/provide', body.provide)
}
