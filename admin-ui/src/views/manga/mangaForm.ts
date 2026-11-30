import type { MangaChapterSourceV11, MangaRow } from '@/api/manga'
import type { TypeRow } from '@/api/type'

/** 详情接口返回、但 `MangaRow` 未声明的补充字段 */
export type MangaInfoFields = Partial<MangaRow> & {
  manga_jumpurl?: string
  manga_points_detail?: number | string
  manga_pwd?: string
  manga_pwd_url?: string
  manga_tpl?: string
}

/**
 * 漫画表单模型（字段与 `@/api/manga.ts` 的写入字段一一对应）。
 * 数值字段统一用短文本承载，类型转换由 api 层完成。
 */
export type MangaEditModel = {
  manga_id: number
  type_id: number | undefined
  manga_name: string
  manga_sub: string
  manga_en: string
  manga_letter: string
  manga_status: number
  manga_level: number
  manga_lock: number
  manga_color: string
  manga_rel_vod: string
  manga_rel_manga: string
  manga_author: string
  manga_from: string
  manga_pic: string
  manga_pic_thumb: string
  manga_pic_slide: string
  manga_pic_screenshot: string
  manga_jumpurl: string
  manga_tag: string
  manga_remarks: string
  manga_class: string
  manga_blurb: string
  manga_content: string
  manga_chapter_from: string
  manga_chapter_url: string
  /** 详情带回的章节来源结构，保存时按来源/章节下标保留 sid/nid/分页图 */
  manga_chapter_sources_v11: MangaChapterSourceV11[] | null
  manga_points: string
  manga_points_detail: string
  manga_pwd: string
  manga_pwd_url: string
  manga_tpl: string
}

export function emptyMangaModel(): MangaEditModel {
  return {
    manga_id: 0,
    type_id: undefined,
    manga_name: '',
    manga_sub: '',
    manga_en: '',
    manga_letter: '',
    manga_status: 1,
    manga_level: 0,
    manga_lock: 0,
    manga_color: '',
    manga_rel_vod: '',
    manga_rel_manga: '',
    manga_author: '',
    manga_from: '',
    manga_pic: '',
    manga_pic_thumb: '',
    manga_pic_slide: '',
    manga_pic_screenshot: '',
    manga_jumpurl: '',
    manga_tag: '',
    manga_remarks: '',
    manga_class: '',
    manga_blurb: '',
    manga_content: '',
    manga_chapter_from: '',
    manga_chapter_url: '',
    manga_chapter_sources_v11: null,
    manga_points: '0',
    manga_points_detail: '0',
    manga_pwd: '',
    manga_pwd_url: '',
    manga_tpl: '',
  }
}

function numText(value: unknown): string {
  return String(value ?? 0)
}

/** 详情回填：缺失字段回落为默认值，避免 undefined 进入受控输入 */
export function applyMangaInfo(model: MangaEditModel, info: MangaInfoFields) {
  const sources = (info as Record<string, unknown>).manga_chapter_sources_v11
  Object.assign(model, {
    manga_id: Number(info.manga_id || 0),
    type_id: info.type_id ? Number(info.type_id) : undefined,
    manga_name: String(info.manga_name || ''),
    manga_sub: String(info.manga_sub || ''),
    manga_en: String(info.manga_en || ''),
    manga_letter: String(info.manga_letter || ''),
    manga_status: Number(info.manga_status ?? 1),
    manga_level: Number(info.manga_level ?? 0),
    manga_lock: Number(info.manga_lock ?? 0),
    manga_color: String(info.manga_color || ''),
    manga_rel_vod: String(info.manga_rel_vod || ''),
    manga_rel_manga: String(info.manga_rel_manga || ''),
    manga_author: String(info.manga_author || ''),
    manga_from: String(info.manga_from || ''),
    manga_pic: String(info.manga_pic || ''),
    manga_pic_thumb: String(info.manga_pic_thumb || ''),
    manga_pic_slide: String(info.manga_pic_slide || ''),
    manga_pic_screenshot: String(info.manga_pic_screenshot || ''),
    manga_jumpurl: String(info.manga_jumpurl || ''),
    manga_tag: String(info.manga_tag || ''),
    manga_remarks: String(info.manga_remarks || ''),
    manga_class: String(info.manga_class || ''),
    manga_blurb: String(info.manga_blurb || ''),
    manga_content: String(info.manga_content || ''),
    manga_chapter_from: String(info.manga_chapter_from || ''),
    manga_chapter_url: String(info.manga_chapter_url || ''),
    manga_chapter_sources_v11: Array.isArray(sources) ? (sources as MangaChapterSourceV11[]) : null,
    manga_points: numText(info.manga_points),
    manga_points_detail: numText(info.manga_points_detail),
    manga_pwd: String(info.manga_pwd || ''),
    manga_pwd_url: String(info.manga_pwd_url || ''),
    manga_tpl: String(info.manga_tpl || ''),
  })
}

/** 漫画分类下拉项（`mid=12`，父级 + 二级） */
export function mangaTypeOptions(rows: TypeRow[]) {
  const out: { label: string; value: number }[] = []
  const walk = (nodes: TypeRow[], prefix = '') => {
    for (const node of nodes) {
      if (Number(node.type_mid) !== 12) continue
      out.push({ label: `${prefix}${node.type_name}`, value: node.type_id })
      if (node.children?.length) walk(node.children, `${prefix}　├ `)
    }
  }
  walk(rows)
  return out
}

/** 漫画模块路由前缀（`/mac/<moduleKey>`），随菜单模块 id 走，不写死 */
export function mangaRouteBase(moduleKey: unknown) {
  return `/mac/${String(moduleKey || '13')}`
}
