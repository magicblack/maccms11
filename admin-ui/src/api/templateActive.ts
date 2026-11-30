/**
 * 模板清单与生效模板（v11，阶段 12G）。
 *
 * 只做两件事：列可用模板、切换当前生效模板。
 * 切换**不走独立端点**，而是复用配置组：`PUT /admin/config/template` `{active}`；
 * 清单里的 `is_active` 已经标出当前生效项，不需要再读一次配置做比对。
 * 提交的模板名由服务端校验，不可用时 422 `template_invalid`（清单可能已经变了，
 * 此时提示用户并重新拉一次清单）。
 */
import { http } from '@/adapters/http'

export type TemplateItem = {
  name: string
  is_active: boolean
  /** ：`theme/` 内建模板，不能删除 */
  builtin: boolean
  /** ：默认站点或站群站点正在使用，不能删除 */
  in_use: boolean
  /** ：内建模板上站点改过的文件；没有改动为 null */
  site_changes: TemplateSiteChanges | null
}

/** ：`overlay` 只存改动过的文件（其余跟随代码更新）；`copy` 早期的整包副本（不随代码更新） */
export type TemplateSiteChanges = {
  mode: 'overlay' | 'copy'
  files: { path: string; change: 'modified' | 'added' | 'removed' }[]
}

export type RestoreBuiltinResult = {
  dir: string
  deleted_objects: number
}

export async function fetchTemplates(): Promise<TemplateItem[]> {
  const data = (await http.get<{ items?: TemplateItem[] }>('/admin/templates')) as unknown as {
    items?: TemplateItem[]
  }
  return data?.items || []
}

/** ：删除整个模板包（`DELETE /admin/templates/{dir}`，权限点 `template.delete`）；内建 / 在用的服务端 409 拒绝 */
export async function deleteTemplate(dir: string) {
  return http.delete<unknown>(`/admin/templates/${encodeURIComponent(dir)}`)
}

/**  / #1964：内建模板恢复为内建版本（清空对象存储站点数据，`POST …/restore-builtin`） */
export async function restoreBuiltinTemplate(dir: string): Promise<RestoreBuiltinResult> {
  return (await http.post<RestoreBuiltinResult>(
    `/admin/templates/${encodeURIComponent(dir)}/restore-builtin`,
    {},
  )) as unknown as RestoreBuiltinResult
}

/** 切换生效模板；提交空串表示取消选择 */
export async function setActiveTemplate(name: string) {
  return http.put<unknown>('/admin/config/template', { active: name })
}
