/** 后台菜单结构（数据见 mac-menu.json） */
export interface MacMenuLeaf {
  id: string
  title: string
  controller: string
  action: string
  param: string
  icon: string
}

export interface MacMenuModule {
  id: string
  title: string
  icon: string
  items: MacMenuLeaf[]
}
