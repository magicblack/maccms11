/**
 * 属性面板字段可见性（对齐 v10 traitsFromCatalogContentFeed / traitsFromCatalogAuthPage）。
 */
export function contentFeedBind(props: Record<string, unknown>): string {
  return String(props.bind ?? 'vod')
}

export function listBindUsesLayout(bind: string): boolean {
  return ['vod', 'art', 'manga'].includes(bind)
}

export function listBindUsesCover(bind: string): boolean {
  return bind !== 'gbook'
}

export function listBindUsesCategory(bind: string): boolean {
  return ['vod', 'art', 'manga', 'website', 'actor'].includes(bind)
}

export function listBindUsesSort(bind: string): boolean {
  return ['vod', 'art', 'manga', 'topic', 'website', 'actor', 'role'].includes(bind)
}

export function listBindUsesRelation(bind: string): boolean {
  return bind === 'vod'
}

function isPagingEnabled(props: Record<string, unknown>): boolean {
  const v = props.paging
  return v === true || v === 1 || v === '1' || v === 'true'
}

function isRelationEnabled(props: Record<string, unknown>): boolean {
  const v = props.relation
  return v === true || v === 1 || v === '1' || v === 'true'
}

/**
 * @returns false 表示隐藏该字段
 */
export function isPbPropVisible(
  componentId: string | undefined,
  key: string,
  allProps: Record<string, unknown>,
  route = '',
): boolean {
  if (!componentId) return true

  if (componentId === 'content_feed') {
    const bind = contentFeedBind(allProps)
    const paging = isPagingEnabled(allProps)
    const relation = isRelationEnabled(allProps)

    // bind 始终显示
    if (key === 'bind') return true

    if (bind === 'gbook') {
      return ['title', 'num', 'paging', 'pageurl'].includes(key) && (key !== 'pageurl' || paging)
    }

    // 非 gbook：v10 不在 content_feed 专用 traits 里放 title / order
    if (key === 'title' || key === 'order') return false
    if (key === 'render') return listBindUsesLayout(bind)
    if (key === 'card' || key === 'ratio' || key === 'ratio_w' || key === 'ratio_h') return listBindUsesCover(bind)
    if (key === 'num') return true
    if (key === 'type') return listBindUsesCategory(bind)
    if (key === 'by') return listBindUsesSort(bind)
    if (key === 'paging') return true
    if (key === 'pageurl') return paging
    if (key === 'relation') return listBindUsesRelation(bind)
    if (key === 'refresh') return !paging && !relation
    return true
  }

  if (componentId === 'auth_page') {
    // v10 按路由收窄 panel 选项，字段本身都保留；hero 图在无 show_hero 时仍可编辑（v10 亦平铺）
    if (key === 'panel') return true
    if (key === 'expand_invite') return true
    if (key === 'show_hero') return true
    if (key.startsWith('hero_') && allProps.show_hero === false) {
      // 比 v10 略收：关闭英雄区时隐藏文案/图，减少噪音
      return false
    }
    return true
  }

  if (componentId === 'channel_strip') {
    // show_more 为右侧入口总开关；关闭后隐藏分项，避免运营误解
    if (key === 'show_live' || key === 'show_gbook' || key === 'show_map') {
      return allProps.show_more !== false && allProps.show_more !== 0 && allProps.show_more !== '0'
    }
    return true
  }

  void route
  return true
}

/** auth_page.panel 下拉选项按路由收窄（对齐 v10）。 */
export function authPanelOptionFilter(route: string, value: string): boolean {
  if (route === 'user/login') return value === 'login'
  if (route === 'user/findpass' || route === 'user/findpass_msg') return value === 'findpass'
  return value === 'login' || value === 'findpass'
}
