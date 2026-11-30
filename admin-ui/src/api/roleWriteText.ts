/**
 * 角色编辑页保存时 `remarks`（简介）与 `en`（英文名）的取值。
 *
 * ：请求体里**有**这个键就用表单值，空串也照写，用户清空即保存为空；**没有**才回落详情缓存原值（同 #1331
 * `websiteWriteBody.ts`）。简介输入框绑定的是 `role_blurb`，所以它排在 `role_remarks` 前面。
 * `openEdit()` 用详情整份 `Object.assign` 进表单，`role_remarks` 一直是加载时的原值；原来写成
 * `role_remarks || role_blurb || 缓存`，原值排最前，改简介、清空简介都不生效。
 */
export function roleWriteText(
  payload: Record<string, unknown>,
  cached: { remarks: string, en: string } | undefined,
): { remarks: string, en: string } {
  const has = (key: string) => Object.prototype.hasOwnProperty.call(payload, key) && payload[key] !== undefined

  let remarks = cached?.remarks ?? ''
  if (has('role_blurb')) remarks = String(payload.role_blurb ?? '')
  else if (has('role_remarks')) remarks = String(payload.role_remarks ?? '')

  const en = has('role_en') ? String(payload.role_en ?? '') : cached?.en ?? ''

  return { remarks, en }
}
