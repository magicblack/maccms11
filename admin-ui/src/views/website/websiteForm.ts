import type { WebsiteRow, WebsiteTypeTreeNode } from '@/api/website'

/** 详情接口实际返回、但 `WebsiteRow` 未声明的补充字段 */
type WebsiteInfoFields = Partial<WebsiteRow> & {
  website_area?: string
  website_lang?: string
  website_tpl?: string
}

/** 网址表单模型（与 `@/api/website.ts` 的写入字段一一对应） */
export type WebsiteEditModel = {
  website_id: number
  type_id: number | undefined
  website_name: string
  website_sub: string
  website_en: string
  website_letter: string
  website_jumpurl: string
  website_status: number
  website_level: number
  website_lock: number
  website_color: string
  website_pic: string
  website_logo: string
  website_area: string
  website_lang: string
  website_tpl: string
  website_tag: string
  website_class: string
  website_remarks: string
  website_blurb: string
  website_content: string
}

export function emptyWebsiteModel(): WebsiteEditModel {
  return {
    website_id: 0,
    type_id: undefined,
    website_name: '',
    website_sub: '',
    website_en: '',
    website_letter: '',
    website_jumpurl: '',
    website_status: 1,
    website_level: 0,
    website_lock: 0,
    website_color: '',
    website_pic: '',
    website_logo: '',
    website_area: '',
    website_lang: '',
    website_tpl: '',
    website_tag: '',
    website_class: '',
    website_remarks: '',
    website_blurb: '',
    website_content: '',
  }
}

/** 详情回填：缺失字段回落为默认值，避免 undefined 进入受控输入 */
export function applyWebsiteInfo(model: WebsiteEditModel, info: WebsiteInfoFields) {
  Object.assign(model, {
    website_id: Number(info.website_id || 0),
    type_id: info.type_id ? Number(info.type_id) : undefined,
    website_name: String(info.website_name || ''),
    website_sub: String(info.website_sub || ''),
    website_en: String(info.website_en || ''),
    website_letter: String(info.website_letter || ''),
    website_jumpurl: String(info.website_jumpurl || ''),
    website_status: Number(info.website_status ?? 1),
    website_level: Number(info.website_level ?? 0),
    website_lock: Number(info.website_lock ?? 0),
    website_color: String(info.website_color || ''),
    website_pic: String(info.website_pic || ''),
    website_logo: String(info.website_logo || ''),
    website_area: String(info.website_area || ''),
    website_lang: String(info.website_lang || ''),
    website_tpl: String(info.website_tpl || ''),
    website_tag: String(info.website_tag || ''),
    website_class: String(info.website_class || ''),
    website_remarks: String(info.website_remarks || ''),
    website_blurb: String(info.website_blurb || ''),
    website_content: String(info.website_content || ''),
  })
}

/** 网址分类下拉项（父级 + 二级，mid=11） */
export function websiteTypeOptions(tree: WebsiteTypeTreeNode[]) {
  const out: { label: string; value: number }[] = []
  for (const node of tree) {
    if (node.type_mid !== 11) continue
    out.push({ label: node.type_name, value: node.type_id })
    for (const ch of node.child || []) {
      out.push({ label: `　├ ${ch.type_name}`, value: ch.type_id })
    }
  }
  return out
}

/** 网址模块路由前缀（`/mac/<moduleKey>`），随菜单模块 id 走，不写死 */
export function websiteRouteBase(moduleKey: unknown) {
  return `/mac/${String(moduleKey || '12')}`
}
