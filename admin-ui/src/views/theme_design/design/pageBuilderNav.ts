/**
 * 主题设计器 ⇄ 可视化搭建 的跳转地址。
 *
 * 两边都必须带 `theme`：设计器 `resolveDefaultDir()` 优先读 `query.theme`，搭建页 `load()` 也读它；
 * 不带会回落到启用中的主题，编辑非启用主题时就跳错主题。
 */
export type MacLocation = { path: string; query: Record<string, string> }

export function pageBuilderLocation(moduleKey: string, dir: string, route = 'index/index'): MacLocation {
  return {
    path: `/mac/${moduleKey || '7'}/theme_design/page_builder`,
    query: { theme: dir, route },
  }
}

export function designerLocation(moduleKey: string, dir: string): MacLocation {
  return {
    path: `/mac/${moduleKey || '7'}/theme_design/design`,
    query: dir ? { theme: dir } : {},
  }
}
