import type { RouteRecordRaw } from 'vue-router'

/**
 * 扩展 SPA 页面映射（避免直接改 macMenuToRoutes.ts 时的并行合并冲突）。
 * key: 路由 path 段（如 task/data），value: views 下组件路径。
 */
export const SPA_ROUTE_EXTENSIONS: Record<string, string> = {
  'task/data': 'task/index',
  'task/log': 'task/log',
  'sign_milestone/data': 'sign_milestone/index',
  'index/quickmenu': 'index/quickmenu/index',
  'tag/index': 'tag/index',
  'class/index': 'class/index',
  // 分类 / 专题：菜单里只有列表叶子，详情页与 cj 子流程同样以隐藏子路由注入
  'type/info': 'type/info/index',
  'topic/info': 'topic/info/index',
  'vodserver/index': 'vodserver/index',
  'vodplayer/index': 'vodplayer/index',
  'voddowner/index': 'voddowner/index',
  // 视频
  'vod/data': 'vod/index',
  'vod/data/lock-1': 'vod/index',
  'vod/data/status-0': 'vod/index',
  'vod/data/status-2': 'vod/index',
  'vod/data/status-3': 'vod/index',
  'vod/data/status-4': 'vod/index',
  'vod/data/url-1': 'vod/index',
  'vod/data/points-1': 'vod/index',
  'vod/data/plot-1': 'vod/index',
  'vod/data/repeat-1': 'vod/index',
  'vod/data/recycle-1': 'vod/index',
  'vod/info': 'vod/info/index',
  'vod/batch': 'vod/batch',
  'vod_audit_rule/index': 'vod_audit_rule/index',
  'actor/data': 'actor/index',
  'role/data': 'role/index',
  'vodplayfail/index': 'vodplayfail/index',
  'aifeedback/index': 'aifeedback/index',
  'admin/index': 'admin/index',
  'group/index': 'group/index',
  'user/data': 'user/data',
  'user/info': 'user/info/index',
  'art/data': 'art/index',
  'art/data/lock-1': 'art/index',
  'art/data/status-0': 'art/index',
  'art/data/repeat-1': 'art/index',
  'art/info': 'art/info/index',
  'art/batch': 'art/batch',
  'manga/data': 'manga/index',
  'manga/data/lock-1': 'manga/index',
  'manga/data/status-0': 'manga/index',
  'manga/data/repeat-1': 'manga/index',
  'manga/data/url-1': 'manga/index',
  'manga/data/points-1': 'manga/index',
  'manga/data/recycle-1': 'manga/index',
  'manga/info': 'manga/info/index',
  'manga/batch': 'manga/batch',
  // 网址
  'website/data': 'website/index',
  'website/info': 'website/info/index',
  'website/batch': 'website/batch',
  'website/data/lock-1': 'website/index',
  'website/data/status-0': 'website/index',
  'website/data/repeat-1': 'website/index',
  // 直播
  'live/index': 'live/index',
  'live/category': 'live/category',
  // 采集
  'collect/index': 'collect/index',
  'collect/binding': 'collect/binding/index',
  'collect/run': 'collect/run/index',
  'collect/browse': 'collect/browse/index',
  'cj/index': 'cj/index',
  'cj/info': 'cj/info/index',
  'cj/col_url': 'cj/col_url/index',
  'cj/col_content': 'cj/col_content/index',
  'cj/publish': 'cj/publish/index',
  'resource_hub/index': 'resource_hub/index',
  'resource_check/index': 'resource_check/index',
  'resource_hub/poster': 'resource_hub/poster/index',
  'resource_hub/multi': 'resource_hub/multi/index',
  // 监控告警
  'monitor/index': 'monitor/index',
  'monitor/realtime': 'monitor/realtime',
  'monitor/setting': 'monitor/setting',
  'monitor/rule': 'monitor/rule',
  'monitor/event': 'monitor/event',
  'monitor/access': 'monitor/access',
  // 用户模块剩余页
  'card/index': 'card/index',
  'mall_goods/index': 'mall_goods/index',
  'order/index': 'order/index',
  'ulog/index': 'ulog/index',
  'user_access_log/index': 'user_access_log/index',
  'plog/index': 'plog/index',
  'analytics/index': 'analytics/index',
  'notify/index': 'notify/index',
  'adminaudit/index': 'adminaudit/index',
  'ai_annotation/index': 'ai_annotation/index',
  'ai_task/index': 'ai_task/index',
  'content_quality/index': 'content_quality/index',
  'cash/index': 'cash/index',
  'coupon/index': 'coupon/index',
  'seckill/index': 'seckill/index',
  // 模版（module 7）
  'template/index': 'template/index/index',
  'template/ads': 'template/ads/index',
  'template/wizard': 'template/wizard/index',
  'tpl_config/theme': 'tpl_config/theme/index',
  'theme_design/design': 'theme_design/design/index',
  'theme_design/page_builder': 'theme_design/page_builder/index',
  'template_market/index': 'template_market/index/index',
  'theme_gen/index': 'theme_gen/index/index',
  // 生成（module 8）
  'make/opt': 'make/opt/index',
  'make/index': 'make/index/index',
  'make/index?ac2=wap': 'make/index/index',
  'make/map': 'make/map/index',
  // 数据库（module 10）
  'database/index': 'database/index/index',
  'database/sql': 'database/sql/index',
  'database/rep': 'database/rep/index',
  // 应用（module 11）
  'addon/index': 'addon/index/index',
  'urlsend/index': 'urlsend/index/index',
  // 安全巡检：体检 / 文件安全检测 / 数据挂马检测 合成一页三个 tab（菜单只留一项）
  'safety/index': 'safety/index',
  // 老路径继续可达（深链/旧标签页落到同一页，由页面按路径选 tab）
  'safety/checkup': 'safety/index',
  'safety/file': 'safety/index',
  'safety/data': 'safety/index',
}

/** macParam 变体路由前缀 → 组件（兜底未显式列出的 slug） */
const SPA_ROUTE_PREFIX_EXTENSIONS: Record<string, string> = {
  'manga/data': 'manga/index',
  'art/data': 'art/index',
  'website/data': 'website/index',
  'vod/data': 'vod/index',
}

/** 菜单未列出但需 SPA 内导航的隐藏子路由（如 cj 采集子流程、列表回收站） */
const SPA_INJECTED_CHILDREN: Array<{
  moduleId: string
  leafId: string
  path: string
  component: string
  macController: string
  macAction: string
  macParam?: string
  activeMenuFrom?: { macController: string; macAction: string }
}> = [
  {
    moduleId: '3',
    leafId: '3191',
    path: 'type/info',
    component: 'type/info/index',
    macController: 'type',
    macAction: 'info',
    activeMenuFrom: { macController: 'type', macAction: 'index' },
  },
  {
    moduleId: '3',
    leafId: '3291',
    path: 'topic/info',
    component: 'topic/info/index',
    macController: 'topic',
    macAction: 'info',
    activeMenuFrom: { macController: 'topic', macAction: 'data' },
  },
  {
    moduleId: '9',
    leafId: '9491',
    path: 'cj/info',
    component: 'cj/info/index',
    macController: 'cj',
    macAction: 'info',
    activeMenuFrom: { macController: 'cj', macAction: 'index' },
  },
  {
    moduleId: '9',
    leafId: '9501',
    path: 'resource_hub/poster',
    component: 'resource_hub/poster/index',
    macController: 'resource_hub',
    macAction: 'poster',
    activeMenuFrom: { macController: 'resource_hub', macAction: 'index' },
  },
  {
    moduleId: '9',
    leafId: '9502',
    path: 'resource_hub/multi',
    component: 'resource_hub/multi/index',
    macController: 'resource_hub',
    macAction: 'multi',
    activeMenuFrom: { macController: 'resource_hub', macAction: 'index' },
  },
  {
    moduleId: '9',
    leafId: '9301',
    path: 'collect/binding',
    component: 'collect/binding/index',
    macController: 'collect',
    macAction: 'binding',
    activeMenuFrom: { macController: 'collect', macAction: 'index' },
  },
  {
    moduleId: '9',
    leafId: '9303',
    path: 'collect/browse',
    component: 'collect/browse/index',
    macController: 'collect',
    macAction: 'browse',
    activeMenuFrom: { macController: 'collect', macAction: 'index' },
  },
  {
    moduleId: '9',
    leafId: '9302',
    path: 'collect/run',
    component: 'collect/run/index',
    macController: 'collect',
    macAction: 'run',
    activeMenuFrom: { macController: 'collect', macAction: 'index' },
  },
  {
    moduleId: '9',
    leafId: '9404',
    path: 'cj/col_url',
    component: 'cj/col_url/index',
    macController: 'cj',
    macAction: 'col_url',
  },
  {
    moduleId: '9',
    leafId: '9405',
    path: 'cj/col_content',
    component: 'cj/col_content/index',
    macController: 'cj',
    macAction: 'col_content',
  },
  {
    moduleId: '9',
    leafId: '9406',
    path: 'cj/publish',
    component: 'cj/publish/index',
    macController: 'cj',
    macAction: 'publish',
  },
  {
    moduleId: '7',
    leafId: '7099',
    path: 'theme_design/page_builder',
    component: 'theme_design/page_builder/index',
    macController: 'theme_design',
    macAction: 'page_builder',
    activeMenuFrom: { macController: 'theme_design', macAction: 'design' },
  },
  {
    moduleId: '11',
    leafId: '1191',
    path: 'addon/aivideo',
    component: 'addon/aivideo/index',
    macController: 'addon',
    macAction: 'aivideo',
    activeMenuFrom: { macController: 'addon', macAction: 'index' },
  },
  {
    moduleId: '6',
    leafId: '6391',
    path: 'user/info',
    component: 'user/info/index',
    macController: 'user',
    macAction: 'info',
    activeMenuFrom: { macController: 'user', macAction: 'data' },
  },
  {
    moduleId: '4',
    leafId: '4490',
    path: 'vod/data/recycle-1',
    component: 'vod/index',
    macController: 'vod',
    macAction: 'data',
    macParam: 'recycle=1',
    activeMenuFrom: { macController: 'vod', macAction: 'data' },
  },
  {
    moduleId: '13',
    leafId: '1390',
    path: 'manga/data/recycle-1',
    component: 'manga/index',
    macController: 'manga',
    macAction: 'data',
    macParam: 'recycle=1',
    activeMenuFrom: { macController: 'manga', macAction: 'data' },
  },
]

function findListRouteChild(
  children: RouteRecordRaw[],
  macController: string,
  macAction: string,
): RouteRecordRaw | undefined {
  return children.find(
    (child) =>
      child.meta?.macController === macController &&
      child.meta?.macAction === macAction &&
      !child.meta?.macParam,
  )
}

function resolveSpaComponent(path: string): string | undefined {
  if (SPA_ROUTE_EXTENSIONS[path]) return SPA_ROUTE_EXTENSIONS[path]
  for (const [prefix, component] of Object.entries(SPA_ROUTE_PREFIX_EXTENSIONS)) {
    if (path === prefix || path.startsWith(`${prefix}/`)) return component
  }
  return undefined
}

export function applySpaRouteExtensions(routes: RouteRecordRaw[]): RouteRecordRaw[] {
  return routes.map((modRoute) => {
    if (!modRoute.children?.length) return modRoute
    const moduleKey = String(modRoute.meta?.moduleKey || '')
    let children = modRoute.children.map((child) => {
      const path = String(child.path || '')
      const component = resolveSpaComponent(path)
      if (component) {
        // component 此阶段是页面键（字符串），挂载前才解析成真实组件，vue-router 没有这种中间形态的类型
        return { ...child, component } as unknown as RouteRecordRaw
      }
      return child
    })
    const injects = SPA_INJECTED_CHILDREN.filter((row) => row.moduleId === moduleKey)
    if (injects.length) {
      const existing = new Set(children.map((c) => String(c.path || '')))
      const extra = injects
        .filter((row) => !existing.has(row.path))
        .map((row) => {
          const activeMenu = row.activeMenuFrom
            ? findListRouteChild(children, row.activeMenuFrom.macController, row.activeMenuFrom.macAction)
                ?.name
            : undefined
          return {
            path: row.path,
            name: `mac-${row.moduleId}-${row.leafId}`,
            meta: {
              // 与菜单叶子同一套取值：`menu.<模块>.<叶子>`（locales/lang/*/menu.json），由 transformI18n 翻译
              title: `menu.${row.moduleId}.${row.leafId}`,
              type: 1,
              show: 0,
              hideInMenu: true,
              hideInTabs: true,
              hideProgressBar: true,
              pbFullscreen: row.macAction === 'page_builder',
              transitionName: false,
              orderNo: 9999,
              moduleKey: row.moduleId,
              macLeafId: row.leafId,
              macController: row.macController,
              macAction: row.macAction,
              macParam: row.macParam,
              activeMenu,
            },
            component: row.component,
          } as unknown as RouteRecordRaw
        })
      children = [...children, ...extra]
    }
    return { ...modRoute, children } as RouteRecordRaw
  })
}
