/**
 * 漫画编辑页「备注」的回填与保存。
 *
 * v10 漫画的 `manga_remarks`（备注，如「更新至20话」）与 `manga_serial`（连载状态）是两列，后台编辑页只有备注一个输入框
 * （`admin/view_new/manga/info.html:203-205,286`），`manga_serial`、`manga_total` 不在表单里，保存时不变。v11 原来把备注框
 * 回填成 `serial || remarks`、保存时同一个值写进 `remarks` 与 `serial` 两列，不改直接保存备注就被覆盖成连载状态。
 *
 * 这里备注框只读写 `remarks`；`serial` 不提交，`total` 只在表单带了 `manga_total` 时提交——后端
 * `MangaService` 对请求体没有的键保留原值。
 */

/** 详情 → 备注框的值 */
export function mangaRemarksForForm(detail: { remarks?: string | null }): string {
  return String(detail.remarks || '')
}

/** 表单 → 写入体里与备注相关的字段（`remarks`，以及表单带了才有的 `total`） */
export function mangaRemarksWriteFields(payload: Record<string, unknown>): Record<string, unknown> {
  const out: Record<string, unknown> = { remarks: String(payload.manga_remarks || '').slice(0, 100) }
  if (payload.manga_total !== undefined) out.total = Number(payload.manga_total ?? 0)
  return out
}
