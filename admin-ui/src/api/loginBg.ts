/**
 * 后台登录背景图台账（v11 `admin-adminloginbg` 标签，阶段 18B）。
 *
 * 两点与 v10 同名插件的差异，实现时必须守住：
 * 1. **图片先经 `POST /admin/uploads`（type=image）落对象存储，再来这里登记 `annex_id`**——
 *    本组端点不收 `multipart/form-data`（v11 取舍 10）；
 * 2. 排序与启用/停用**不单独开端点**，走 `PUT` 局部字段更新（同 `admin-link` 口径）。
 *
 * 本模块只放枚举/类型转换与数据获取，**不放展示文案**。
 */
import type { AdminLoginBgImage } from '@/api/generated/models/adminLoginBgImage'
import type { AdminLoginBgImageWriteRequest } from '@/api/generated/models/adminLoginBgImageWriteRequest'
import type { V11Data } from '@/api/generated/helpers'
import { apiAdminLoginBgShow } from '@/api/generated/endpoints/api-adminloginbg'
import {
  adminAdminLoginBgImageCreate,
  adminAdminLoginBgImageDelete,
  adminAdminLoginBgImageList,
  adminAdminLoginBgImageUpdate,
} from '@/api/generated/endpoints/admin-adminloginbg'

export type { AdminLoginBgImage, AdminLoginBgImageWriteRequest }

export type LoginBgImagePage = {
  list: AdminLoginBgImage[]
  total: number
  page: number
  limit: number
}

/** 可登记的图片格式（契约：其它格式 422 `upload_mime_mismatch`） */
export const LOGIN_BG_ACCEPT_EXTS = ['jpg', 'jpeg', 'png', 'gif', 'webp'] as const

/** 版权文案上限（契约 maxLength 255） */
export const LOGIN_BG_COPYRIGHT_MAX = 255

export async function fetchLoginBgImageList(query: { page?: number; limit?: number } = {}): Promise<LoginBgImagePage> {
  const data = (await adminAdminLoginBgImageList({
    page: query.page ?? 1,
    per_page: query.limit ?? 50,
  })) as unknown as V11Data<{
    items?: AdminLoginBgImage[]
    pagination?: { total?: number; page?: number; per_page?: number }
  }>
  return {
    list: data.items || [],
    total: data.pagination?.total ?? 0,
    page: data.pagination?.page ?? query.page ?? 1,
    limit: data.pagination?.per_page ?? query.limit ?? 50,
  }
}

/** 登记一张已上传的图片；同一附件不能重复登记（重复 422 `validation_failed`） */
export async function createLoginBgImage(body: AdminLoginBgImageWriteRequest): Promise<AdminLoginBgImage> {
  return (await adminAdminLoginBgImageCreate(body)) as unknown as AdminLoginBgImage
}

export async function updateLoginBgImage(
  id: number,
  body: AdminLoginBgImageWriteRequest,
): Promise<AdminLoginBgImage> {
  return (await adminAdminLoginBgImageUpdate(id, body)) as unknown as AdminLoginBgImage
}

export async function deleteLoginBgImage(id: number): Promise<void> {
  await adminAdminLoginBgImageDelete(id)
}

/** 登录页展示用的一张背景图（公开端点只给 url 与版权文案） */
export type LoginBgImage = { url: string; copyright: string }

/**
 * 免鉴权公开端点 `GET /api/admin-login-bg`：`mode=random` 时恰好 1 项、
 * `carousel` 时是全部已启用图片按 `sort ASC, id ASC` 的完整列表（由前端轮播）；
 * 插件未启用/没有图时是空数组。
 *
 * **轮播间隔不在响应里**（契约刻意不吐 `mode`/`interval_seconds`），
 * 所以前端用固定间隔，见 `LOGIN_BG_INTERVAL_MS`。
 */
export async function fetchAdminLoginBg(): Promise<LoginBgImage[]> {
  const data = (await apiAdminLoginBgShow()) as unknown as V11Data<{ images?: LoginBgImage[] }>
  return Array.isArray(data?.images) ? data.images : []
}

/** 轮播间隔（毫秒）：后端不吐该配置，前端按插件默认值 5s 走 */
export const LOGIN_BG_INTERVAL_MS = 5000
