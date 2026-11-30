import { i18n } from '@/locales'

/**
 * api 层的展示文案（选项标签、状态映射、错误提示）走语言包。
 *
 * 这些文案大多定义在模块级常量里，模块求值时语言还没定、之后也可能切换，所以
 * 常量里写成 getter（`get label() { return tr('api.xxx') }`），读取时才取当前语言的译文。
 */
export function tr(key: string, named?: Record<string, unknown>): string {
  return String(named ? i18n.global.t(key, named) : i18n.global.t(key))
}

/** 批量改字段的结果提示：「匹配 N 条，更新 M 条」，有跳过时再接「，跳过 K 条」。 */
export function batchUpdateMessage(res: { matched: number; updated: number; skipped?: number }): string {
  const head = tr('api.common.batch.matchedUpdated', { matched: res.matched, updated: res.updated })
  return res.skipped ? head + tr('api.common.batch.skipped', { skipped: res.skipped }) : head
}
