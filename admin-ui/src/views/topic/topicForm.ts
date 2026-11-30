import type { TopicRow } from '@/api/topic'

/**
 * 专题表单模型（字段与 `@/api/topic.ts` 的写入字段一一对应）。
 * 数值字段统一用短文本承载，类型转换由 api 层完成。
 * `topic_up`/`topic_down`/`topic_score*` 与 `topic_hits*` 为只读展示（后端不接受写入）。
 */
export type TopicEditModel = {
  topic_id: number
  topic_name: string
  topic_sub: string
  topic_en: string
  topic_letter: string
  topic_status: number
  topic_level: number
  topic_sort: string
  topic_color: string
  topic_tpl: string
  /** 专题涵盖的模块：1=影片 2=文章 */
  topic_type: string
  topic_tag: string
  topic_title: string
  topic_key: string
  topic_des: string
  topic_blurb: string
  topic_content: string
  topic_remarks: string
  topic_pic: string
  topic_pic_thumb: string
  topic_pic_slide: string
  topic_rel_vod: string
  topic_rel_art: string
  topic_hits: string
  topic_hits_month: string
  topic_hits_week: string
  topic_hits_day: string
  topic_up: string
  topic_down: string
  topic_score: string
  topic_score_all: string
  topic_score_num: string
}

export function emptyTopicModel(): TopicEditModel {
  return {
    topic_id: 0,
    topic_name: '',
    topic_sub: '',
    topic_en: '',
    topic_letter: '',
    topic_status: 1,
    topic_level: 0,
    topic_sort: '0',
    topic_color: '',
    topic_tpl: 'detail.html',
    topic_type: '',
    topic_tag: '',
    topic_title: '',
    topic_key: '',
    topic_des: '',
    topic_blurb: '',
    topic_content: '',
    topic_remarks: '',
    topic_pic: '',
    topic_pic_thumb: '',
    topic_pic_slide: '',
    topic_rel_vod: '',
    topic_rel_art: '',
    topic_hits: '0',
    topic_hits_month: '0',
    topic_hits_week: '0',
    topic_hits_day: '0',
    topic_up: '0',
    topic_down: '0',
    topic_score: '0',
    topic_score_all: '0',
    topic_score_num: '0',
  }
}

function numText(value: unknown): string {
  return String(value ?? 0)
}

/** 详情回填：缺失字段回落为默认值，避免 undefined 进入受控输入 */
export function applyTopicInfo(model: TopicEditModel, info: Partial<TopicRow>) {
  Object.assign(model, {
    topic_id: Number(info.topic_id || 0),
    topic_name: String(info.topic_name || ''),
    topic_sub: String(info.topic_sub || ''),
    topic_en: String(info.topic_en || ''),
    topic_letter: String(info.topic_letter || ''),
    topic_status: Number(info.topic_status ?? 1),
    topic_level: Number(info.topic_level ?? 0),
    topic_sort: numText(info.topic_sort),
    topic_color: String(info.topic_color || ''),
    // 模板为空时回落 detail.html（旧版表单对空值同样按 detail.html 提交）
    topic_tpl: String(info.topic_tpl || 'detail.html'),
    topic_type: String(info.topic_type || ''),
    topic_tag: String(info.topic_tag || ''),
    topic_title: String(info.topic_title || ''),
    topic_key: String(info.topic_key || ''),
    topic_des: String(info.topic_des || ''),
    topic_blurb: String(info.topic_blurb || ''),
    topic_content: String(info.topic_content || ''),
    topic_remarks: String(info.topic_remarks || ''),
    topic_pic: String(info.topic_pic || ''),
    topic_pic_thumb: String(info.topic_pic_thumb || ''),
    topic_pic_slide: String(info.topic_pic_slide || ''),
    topic_rel_vod: String(info.topic_rel_vod || ''),
    topic_rel_art: String(info.topic_rel_art || ''),
    topic_hits: numText(info.topic_hits),
    topic_hits_month: numText(info.topic_hits_month),
    topic_hits_week: numText(info.topic_hits_week),
    topic_hits_day: numText(info.topic_hits_day),
    topic_up: numText(info.topic_up),
    topic_down: numText(info.topic_down),
    topic_score: numText(info.topic_score),
    topic_score_all: numText(info.topic_score_all),
    topic_score_num: numText(info.topic_score_num),
  })
}

/** 专题模块路由前缀（`/mac/<moduleKey>`），随菜单模块 id 走，不写死 */
export function topicRouteBase(moduleKey: unknown) {
  return `/mac/${String(moduleKey || '3')}`
}
