/**
 * 内容质量分（v11 `admin-content-quality` 标签，阶段 16「AI 与数据分析」任务包 16E）。
 *
 * 两个端点都**只读预计算结果**（`php think quality:rebuild` 写入
 * `content_quality_score`），不做即席重算——所以没被重建过的内容压根不在列表里，
 * 页面空不代表内容有问题。
 *
 *  起总分照 v10：行为/互动/完整度/时效四项（`score_behavior` 等）按 `analytics.quality_weights`
 * 加权，两位小数，另有冷启动标记；v11 原有六项规则分保留为诊断项、不参与总分。「标为推荐」照 v10
 * 只确认、不写库。比 v10 多了漫画（mid=12）。`ai_score` 是预留字段，恒为 `null`，本模块不消费它。
 *
 * 本模块只放数值/枚举与取数，**不放展示文案**——文案走
 * `views.content_quality.*` 九语词条。
 */
import type { ContentQualityScore } from '@/api/generated/models/contentQualityScore'
import type { ContentQualityDistribution } from '@/api/generated/models/contentQualityDistribution'
import type { V11Data } from '@/api/generated/helpers'
import {
  adminContentQualityIndex,
  adminContentQualityRecommend,
  adminContentQualityShow,
} from '@/api/generated/endpoints/admin-content-quality'

export type { ContentQualityScore, ContentQualityDistribution }

/** 内容模块：1=视频 2=文章 12=漫画（v11 比 v10 多了漫画） */
export const CONTENT_QUALITY_MIDS = [1, 2, 12] as const
export type ContentQualityMid = (typeof CONTENT_QUALITY_MIDS)[number]

/** 排序：`asc`=低分优先（先处理最差的），`desc`=高分优先 */
export const CONTENT_QUALITY_SORTS = ['asc', 'desc'] as const
export type ContentQualitySort = (typeof CONTENT_QUALITY_SORTS)[number]

/** 分布直方图的 5 个档位键（契约固定存在，值为该档命中条数） */
export const CONTENT_QUALITY_BUCKETS = ['0-19', '20-39', '40-59', '60-79', '80-100'] as const

/** v10 四个分项（总分由它们加权得出），数组顺序即列表列顺序（同 v10 看板） */
export const CONTENT_QUALITY_V10_KEYS = ['score_behavior', 'score_interact', 'score_complete', 'score_fresh'] as const
export type ContentQualityV10Key = (typeof CONTENT_QUALITY_V10_KEYS)[number]

/** v11 原有六个诊断分项（不参与总分，只在明细里展示），数组顺序即展示顺序 */
export const CONTENT_QUALITY_SCORE_KEYS = [
  'score_completeness',
  'score_blurb',
  'score_cover',
  'score_resource',
  'score_duplicate',
  'score_audit',
] as const
export type ContentQualityScoreKey = (typeof CONTENT_QUALITY_SCORE_KEYS)[number]

export type ContentQualityQuery = {
  page?: number
  limit?: number
  mid?: number
  sort?: ContentQualitySort
  /** 总分闭区间，只作用于列表 */
  minScore?: number
  maxScore?: number
  /** 排除冷启动内容（两个建议侧栏用，照 v10） */
  excludeColdStart?: boolean
}

export type ContentQualityRank = {
  list: ContentQualityScore[]
  distribution: ContentQualityDistribution
  total: number
  page: number
  limit: number
}

const EMPTY_DISTRIBUTION: ContentQualityDistribution = {
  '0-19': 0,
  '20-39': 0,
  '40-59': 0,
  '60-79': 0,
  '80-100': 0,
}

export async function fetchContentQualityRank(params?: ContentQualityQuery): Promise<ContentQualityRank> {
  const page = params?.page ?? 1
  const limit = params?.limit ?? 20
  const query: Record<string, string | number> = { page, per_page: limit }
  if (params?.mid !== undefined) query.mid = params.mid
  if (params?.sort) query.sort = params.sort
  if (params?.minScore != null) query.min_score = params.minScore
  if (params?.maxScore != null) query.max_score = params.maxScore
  if (params?.excludeColdStart) query.exclude_cold_start = 1

  const data = (await adminContentQualityIndex(query)) as unknown as V11Data<{
    items: ContentQualityScore[]
    pagination: { page: number; per_page: number; total: number }
    distribution: ContentQualityDistribution
  }>
  const pg = data.pagination
  return {
    list: data.items || [],
    distribution: data.distribution || EMPTY_DISTRIBUTION,
    total: pg?.total ?? 0,
    page: pg?.page ?? page,
    limit: pg?.per_page ?? limit,
  }
}

export async function fetchContentQualityDetail(
  mid: ContentQualityMid,
  rid: number,
): Promise<ContentQualityScore> {
  const data = (await adminContentQualityShow(mid, rid)) as unknown as V11Data<ContentQualityScore>
  return data
}

/** 标为推荐：照 v10 只确认该内容有质量分记录，不写库（推荐位到内容编辑页手动确认） */
export async function markContentQualityRecommend(mid: ContentQualityMid, rid: number): Promise<void> {
  await adminContentQualityRecommend(mid, rid)
}
