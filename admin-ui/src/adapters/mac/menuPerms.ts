/**
 * 侧栏按权限隐藏与快捷菜单。
 *
 * - 菜单可见性：`data/mac-menu-perms.json`（菜单 id → 权限点列表），持有其中任一个或 `*` 即可见；空数组为所有管理员可见
 *   （欢迎页）；分组下没有可见项时整组隐藏（同 v10）。权限表由 `tests/Unit/Admin/MacMenuPermsIssue832Test.php` 校验。
 * - 快捷菜单：`quickmenu` 每行「名称,地址」，解析规则照 v10。
 */
import type { RouteRecordRaw } from 'vue-router'
import menuPerms from '@/data/mac-menu-perms.json'
import type { MacMenuModule } from '@/data/mac-menu.types'
import { macRouteName } from './macMenuToRoutes'

const PERMS = menuPerms as Record<string, string[]>

export function isMenuLeafVisible(leafId: string, auth: string[]): boolean {
  if (auth.includes('*')) return true
  const need = PERMS[leafId]
  if (!need) return false
  return need.length === 0 || need.some((p) => auth.includes(p))
}

/** 只过滤 mac 菜单模块（带 moduleKey）；其它路由原样保留 */
export function filterMenusByAuth(menus: RouteRecordRaw[], auth: string[]): RouteRecordRaw[] {
  return menus
    .map((mod) => {
      if (!mod.meta?.moduleKey) return mod
      const children = (mod.children ?? []).filter((c) => isMenuLeafVisible(String(c.meta?.macLeafId ?? ''), auth))
      return { ...mod, children, redirect: children[0] ? `/mac/${mod.meta.moduleKey}/${children[0].path}` : mod.redirect } as RouteRecordRaw
    })
    .filter((mod) => !mod.meta?.moduleKey || (mod.children?.length ?? 0) > 0)
}

export type QuickMenuEntry =
  | { name: string; kind: 'external'; url: string }
  | { name: string; kind: 'route'; routeName: string }
  | { name: string; kind: 'text' }
  | { name: string; kind: 'unmapped'; target: string }

/**
 * v10：`http`/`//` 开头为外链；`/` 开头为站内路径（新窗口打开）；含 `###` 或 `javascript:` 原样输出（点了无效果，作分隔）；
 * 其余按后台路由 `控制器/动作[?参数]` 解析，这里映射到 mac-menu.json 里控制器、动作（与参数）都相同的叶子的 SPA 路由，
 * 找不到则标为未对应。
 */
export function resolveQuickMenu(lines: string[], modules: MacMenuModule[]): QuickMenuEntry[] {
  const out: QuickMenuEntry[] = []
  for (const raw of lines) {
    const line = raw.trim()
    if (!line) continue
    const comma = line.indexOf(',')
    const name = (comma >= 0 ? line.slice(0, comma) : line).trim()
    const target = (comma >= 0 ? line.slice(comma + 1) : '').trim()
    if (!target || target.includes('###') || target.includes('javascript:')) {
      out.push({ name, kind: 'text' })
    } else if (/^https?:/i.test(target) || target.startsWith('//') || target.startsWith('/')) {
      out.push({ name, kind: 'external', url: target })
    } else {
      const routeName = findLeafRoute(target, modules)
      out.push(routeName ? { name, kind: 'route', routeName } : { name, kind: 'unmapped', target })
    }
  }
  return out
}

function findLeafRoute(target: string, modules: MacMenuModule[]): string | undefined {
  const [path, query = ''] = target.replace(/^admin\//, '').split('?')
  const [controller, action = 'index'] = path.split('/').filter(Boolean)
  const param = new URLSearchParams(query).toString()
  for (const mod of modules) {
    for (const leaf of mod.items) {
      if (leaf.controller !== controller || leaf.action !== action) continue
      if ((new URLSearchParams(leaf.param || '').toString()) === param) return macRouteName(mod.id, leaf)
    }
  }
  return undefined
}
