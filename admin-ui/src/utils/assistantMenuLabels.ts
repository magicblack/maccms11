/**
 * 后台助手的「当前语言侧栏菜单名」：
 * 由 mac-menu.json 与当前语言的菜单词条拼出「一级菜单 → 子菜单」，随聊天请求发给后端写进系统提示词，
 * 让回答里的菜单路径与侧栏一致。v10 列的是语言包里全部 `menu/*`，这里同样不按权限过滤。
 */
import macMenu from '@/data/mac-menu.json'
import type { MacMenuModule } from '@/data/mac-menu.types'

/** 与契约一致：每项 1–120 字、最多 400 项、不含换行与控制字符（后端整体 422） */
const MAX_LABELS = 400
const MAX_LABEL_LENGTH = 120
// eslint-disable-next-line no-control-regex
const CONTROL_CHARS = /[\u0000-\u001F\u007F\u2028\u2029]/g

function clean(text: string): string {
  return text.replace(CONTROL_CHARS, ' ').trim()
}

export function buildAssistantMenuLabels(t: (key: string) => string): string[] {
  const labels: string[] = []
  for (const group of macMenu as MacMenuModule[]) {
    const groupTitle = clean(t(group.title))
    for (const item of group.items) {
      const label = `${groupTitle} → ${clean(t(item.title))}`
      if (label.length <= MAX_LABEL_LENGTH && !labels.includes(label)) labels.push(label)
    }
  }
  return labels.slice(0, MAX_LABELS)
}
