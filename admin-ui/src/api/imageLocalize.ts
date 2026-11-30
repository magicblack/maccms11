/**
 * 图片本地化（v11 `admin-images` 标签，阶段 18T）：把内容里的外链图片抓到本站存储。
 *
 * 三条口径：
 * 1. **异步任务**：`POST /admin/images/localize` 只登记任务，要轮询
 *    `GET /admin/images/localize/{id}` 看 `status`（queued/running/done/failed）；
 * 2. `mid` 只接受 v10 模块清单（vod=1/art=2/topic=3/actor=8/role=9/website=11），
 *    **`manga`(12) 不在其内**——漫画列表页不要挂这个入口；
 * 3. `field=content` 时单条正文命中图片数超过 50 的部分会被跳过，累计在
 *    `skipped_images`（不是失败，是上限保护）。
 *
 * 本模块只放枚举、取值与数据获取，**不放展示文案**。
 */
import type { ImageLocalizeTask } from '@/api/generated/models/imageLocalizeTask'
import type { Pagination } from '@/api/generated/models/pagination'
import type { V11Data } from '@/api/generated/helpers'
import {
  adminImagesLocalize,
  adminImagesLocalizeList,
  adminImagesLocalizeShow,
} from '@/api/generated/endpoints/admin-images'

export type { ImageLocalizeTask }

/** 可本地化的模块（`mid`）：manga 不在其中 */
export const IMAGE_LOCALIZE_MIDS = [1, 2, 3, 8, 9, 11] as const

/** 处理对象：封面图 / 正文内图片 */
export const IMAGE_LOCALIZE_FIELDS = ['pic', 'content'] as const
/** 范围：全部 / 指定日期 */
export const IMAGE_LOCALIZE_SCOPES = ['all', 'date'] as const
/** 失败记录处理方式 */
export const IMAGE_LOCALIZE_MODES = ['skip_failed', 'skip_today_failed', 'retry_failed', 'all'] as const

export const IMAGE_LOCALIZE_MAX_CONTENT_IMAGES = 50

export function isImageLocalizeBusy(status: string | undefined | null): boolean {
  return status === 'queued' || status === 'running'
}

/** 是否允许重复触发：已有任务在跑时服务端会 422 `image_localize_already_running` */
export function canStartImageLocalize(latest: ImageLocalizeTask | null | undefined): boolean {
  return !isImageLocalizeBusy(latest?.status)
}

export async function startImageLocalize(payload: {
  mid: number
  field: (typeof IMAGE_LOCALIZE_FIELDS)[number]
  scope: (typeof IMAGE_LOCALIZE_SCOPES)[number]
  /** `scope=date` 时必填（YYYY-MM-DD） */
  date?: string
  mode: (typeof IMAGE_LOCALIZE_MODES)[number]
}): Promise<ImageLocalizeTask> {
  return (await adminImagesLocalize({
    mid: payload.mid,
    field: payload.field,
    scope: payload.scope,
    ...(payload.date ? { date: payload.date } : {}),
    mode: payload.mode,
  })) as unknown as ImageLocalizeTask
}

export async function fetchImageLocalizeTask(id: number): Promise<ImageLocalizeTask> {
  return (await adminImagesLocalizeShow(id)) as unknown as ImageLocalizeTask
}

export async function fetchImageLocalizeList(params?: {
  page?: number
  per_page?: number
}): Promise<{ items: ImageLocalizeTask[]; pagination: Pagination }> {
  const data = (await adminImagesLocalizeList(params)) as unknown as V11Data<{
    items?: ImageLocalizeTask[]
    pagination?: Pagination
  }>
  return {
    items: Array.isArray(data?.items) ? data.items : [],
    pagination: data?.pagination ?? { page: 1, per_page: 20, total: 0, total_pages: 1 },
  }
}
