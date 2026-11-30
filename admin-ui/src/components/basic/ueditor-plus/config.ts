import { withDeployPrefix } from '@/utils/deployPath'

/** 静态资源根路径：开发为 /，构建产物为 /admin/，统一补足结尾斜杠 */
export function ueditorPlusHomeUrl(): string {
  const base = import.meta.env.BASE_URL || '/'
  return withDeployPrefix(`${base.replace(/\/+$/, '')}/static/UEditorPlus/`)
}

let seq = 0

/** 每个实例一个 id：同一页面可同时存在多个编辑器（文章多分页、视频多分集），计数器必须模块级 */
export function nextEditorId(): string {
  seq += 1
  return `ueditor-plus-${seq}`
}
