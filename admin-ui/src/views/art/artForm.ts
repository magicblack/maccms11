import type { ArtPageItem, ArtRow, ArtTypeTreeNode } from '@/api/art'

/**
 * 文章表单模型（字段与 `@/api/art.ts` 的写入字段一一对应）。
 * 数值字段统一用短文本承载，类型转换由 api 层完成。
 */
export type ArtEditModel = {
  art_id: number
  type_id: number | undefined
  art_name: string
  art_sub: string
  art_en: string
  art_letter: string
  art_status: number
  art_level: number
  art_lock: number
  art_color: string
  art_rel_vod: string
  art_rel_art: string
  art_pic: string
  art_pic_thumb: string
  art_pic_slide: string
  art_pic_screenshot: string
  art_tag: string
  art_remarks: string
  art_class: string
  art_blurb: string
  art_up: string
  art_down: string
  art_hits: string
  art_hits_month: string
  art_hits_week: string
  art_hits_day: string
  art_score: string
  art_score_all: string
  art_score_num: string
  art_points: string
  art_points_detail: string
  art_tpl: string
  art_author: string
  art_from: string
  art_jumpurl: string
  art_pwd: string
  art_pwd_url: string
  art_time: number
}

export function emptyArtModel(): ArtEditModel {
  return {
    art_id: 0,
    type_id: undefined,
    art_name: '',
    art_sub: '',
    art_en: '',
    art_letter: '',
    art_status: 1,
    art_level: 0,
    art_lock: 0,
    art_color: '',
    art_rel_vod: '',
    art_rel_art: '',
    art_pic: '',
    art_pic_thumb: '',
    art_pic_slide: '',
    art_pic_screenshot: '',
    art_tag: '',
    art_remarks: '',
    art_class: '',
    art_blurb: '',
    art_up: '0',
    art_down: '0',
    art_hits: '0',
    art_hits_month: '0',
    art_hits_week: '0',
    art_hits_day: '0',
    art_score: '0',
    art_score_all: '0',
    art_score_num: '0',
    art_points: '0',
    art_points_detail: '0',
    art_tpl: '',
    art_author: '',
    art_from: '',
    art_jumpurl: '',
    art_pwd: '',
    art_pwd_url: '',
    art_time: 0,
  }
}

function numText(value: unknown): string {
  return String(value ?? 0)
}

/** 详情回填：缺失字段回落为默认值，避免 undefined 进入受控输入 */
export function applyArtInfo(model: ArtEditModel, info: Partial<ArtRow>) {
  Object.assign(model, {
    art_id: Number(info.art_id || 0),
    type_id: info.type_id ? Number(info.type_id) : undefined,
    art_name: String(info.art_name || ''),
    art_sub: String(info.art_sub || ''),
    art_en: String(info.art_en || ''),
    art_letter: String(info.art_letter || ''),
    art_status: Number(info.art_status ?? 1),
    art_level: Number(info.art_level ?? 0),
    art_lock: Number(info.art_lock ?? 0),
    art_color: String(info.art_color || ''),
    art_rel_vod: String(info.art_rel_vod || ''),
    art_rel_art: String(info.art_rel_art || ''),
    art_pic: String(info.art_pic || ''),
    art_pic_thumb: String(info.art_pic_thumb || ''),
    art_pic_slide: String(info.art_pic_slide || ''),
    art_pic_screenshot: String(info.art_pic_screenshot || ''),
    art_tag: String(info.art_tag || ''),
    art_remarks: String(info.art_remarks || ''),
    art_class: String(info.art_class || ''),
    art_blurb: String(info.art_blurb || ''),
    art_up: numText(info.art_up),
    art_down: numText(info.art_down),
    art_hits: numText(info.art_hits),
    art_hits_month: numText(info.art_hits_month),
    art_hits_week: numText(info.art_hits_week),
    art_hits_day: numText(info.art_hits_day),
    art_score: numText(info.art_score),
    art_score_all: numText(info.art_score_all),
    art_score_num: numText(info.art_score_num),
    art_points: numText(info.art_points),
    art_points_detail: numText(info.art_points_detail),
    art_tpl: String(info.art_tpl || ''),
    art_author: String(info.art_author || ''),
    art_from: String(info.art_from || ''),
    art_jumpurl: String(info.art_jumpurl || ''),
    art_pwd: String(info.art_pwd || ''),
    art_pwd_url: String(info.art_pwd_url || ''),
    art_time: Number(info.art_time || 0),
  })
}

export function emptyArtPage(page: number): ArtPageItem {
  return { page, title: '', note: '', content: '' }
}

/** 分页正文回填：无分页时保留一个空白页，索引从 1 重排 */
export function artPagesFromApi(pages?: ArtPageItem[]): ArtPageItem[] {
  if (!pages?.length) return [emptyArtPage(1)]
  return pages.map((p, i) => ({
    page: i + 1,
    title: String(p.title || ''),
    note: String(p.note || ''),
    content: String(p.content || ''),
  }))
}

/** 文章分类下拉项（父级 + 二级，mid=2） */
export function artTypeOptions(tree: ArtTypeTreeNode[]) {
  const out: { label: string; value: number }[] = []
  for (const node of tree) {
    if (Number(node.type_mid) !== 2) continue
    out.push({ label: node.type_name, value: node.type_id })
    for (const ch of node.child || []) {
      out.push({ label: `　├ ${ch.type_name}`, value: ch.type_id })
    }
  }
  return out
}

/** 文章模块路由前缀（`/mac/<moduleKey>`），随菜单模块 id 走，不写死 */
export function artRouteBase(moduleKey: unknown) {
  return `/mac/${String(moduleKey || '5')}`
}

function rnd(min: number, max: number) {
  return Math.floor(Math.random() * (max - min + 1)) + min
}

/** 「随机生成」：只写回表单里的统计字段 */
export function randomizeArtStats(model: ArtEditModel) {
  model.art_hits = String(rnd(5000, 9999))
  model.art_hits_month = String(rnd(1000, 4999))
  model.art_hits_week = String(rnd(300, 999))
  model.art_hits_day = String(rnd(1, 299))
  model.art_up = String(rnd(1, 999))
  model.art_down = String(rnd(1, 999))
  model.art_score = String(rnd(1, 10))
  model.art_score_all = String(rnd(100, 1000))
  model.art_score_num = String(rnd(10, 100))
}
