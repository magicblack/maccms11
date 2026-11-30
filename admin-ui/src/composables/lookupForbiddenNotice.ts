import { message } from 'ant-design-vue'
import { ApiError, HttpError } from '@/adapters/http'
import { i18n } from '@/locales'

/**
 * 编辑页查找数据（分类、扩展字段选项、标签、播放器等）读取被拒时的提示。
 *
 * 这些下拉读不到时页面照常可用、选项置空，但不能静默显示「暂无数据」——管理员会以为是
 * 数据本身为空。一页往往同时发十来个查找请求，同一时刻只提示一次。
 */
const NOTICE_INTERVAL_MS = 3000
let lastNoticeAt = 0

export function isForbiddenError(e: unknown): boolean {
  return (e instanceof ApiError && e.error === 'forbidden') || (e instanceof HttpError && e.status === 403)
}

export function noticeLookupForbidden(e: unknown): void {
  if (!isForbiddenError(e)) return
  const now = Date.now()
  if (now - lastNoticeAt < NOTICE_INTERVAL_MS) return
  lastNoticeAt = now
  message.warning(i18n.global.t('views.common.lookupForbidden'))
}

/** 查找请求失败时返回 `fallback`；被拒（403）时另给提示。 */
export async function lookupOrFallback<T>(request: Promise<T>, fallback: T): Promise<T> {
  try {
    return await request
  } catch (e) {
    noticeLookupForbidden(e)
    return fallback
  }
}
