import type { RouteRecordRaw } from 'vue-router'
import type { MacMenuLeaf, MacMenuModule } from '@/data/mac-menu.types'
import { resolveLeafIcon, resolveModuleIcon } from './menuIcons'

/** 已实现 SPA 页面的 controller/action（param 变体由 applySpaRouteExtensions 覆盖 path） */
const SPA_PAGES: Record<string, { component: string; path?: string }> = {
  'index/welcome': { component: 'dashboard/welcome/index', path: 'welcome' },
  'index/quickmenu': { component: 'index/quickmenu/index' },
  // 基础
  'link/index': { component: 'link/index' },
  'type/index': { component: 'type/index' },
  'tag/index': { component: 'tag/index' },
  'class/index': { component: 'class/index' },
  'topic/data': { component: 'topic/index' },
  'gbook/data': { component: 'gbook/index' },
  'comment/data': { component: 'comment/index' },
  'chatroom/data': { component: 'chatroom/index' },
  'danmaku/data': { component: 'danmaku/index' },
  'annex/data': { component: 'annex/index' },
  'task/data': { component: 'task/index' },
  'task/log': { component: 'task/log' },
  'sign_milestone/data': { component: 'sign_milestone/index' },
  // 文章 / 漫画 / 网址
  'art/data': { component: 'art/index' },
  'art/info': { component: 'art/index' },
  'art/batch': { component: 'art/batch' },
  'manga/data': { component: 'manga/index' },
  'manga/info': { component: 'manga/info' },
  'manga/batch': { component: 'manga/batch' },
  'website/data': { component: 'website/index' },
  'website/info': { component: 'website/index' },
  'website/batch': { component: 'website/batch' },
  // 视频
  'vod/data': { component: 'vod/index' },
  'vod/info': { component: 'vod/index' },
  'vod/batch': { component: 'vod/batch' },
  'vod_audit_rule/index': { component: 'vod_audit_rule/index' },
  'actor/data': { component: 'actor/index' },
  'role/data': { component: 'role/index' },
  'vodplayfail/index': { component: 'vodplayfail/index' },
  'vodserver/index': { component: 'vodserver/index' },
  'vodplayer/index': { component: 'vodplayer/index' },
  'voddowner/index': { component: 'voddowner/index' },
  // 用户
  'admin/index': { component: 'admin/index' },
  'group/index': { component: 'group/index' },
  'user/data': { component: 'user/data' },
  'card/index': { component: 'card/index' },
  'mall_goods/index': { component: 'mall_goods/index' },
  'order/index': { component: 'order/index' },
  'ulog/index': { component: 'ulog/index' },
  'stat_pv/index': { component: 'stat_pv/index' },
  'user_access_log/index': { component: 'user_access_log/index' },
  'plog/index': { component: 'plog/index' },
  'analytics/index': { component: 'analytics/index' },
  'notify/index': { component: 'notify/index' },
  'adminaudit/index': { component: 'adminaudit/index' },
  'ai_annotation/index': { component: 'ai_annotation/index' },
  'ai_task/index': { component: 'ai_task/index' },
  'content_quality/index': { component: 'content_quality/index' },
  'cash/index': { component: 'cash/index' },
  'coupon/index': { component: 'coupon/index' },
  'seckill/index': { component: 'seckill/index' },
  // 直播 / 采集 / 监控
  'live/index': { component: 'live/index' },
  'live/category': { component: 'live/category' },
  'collect/index': { component: 'collect/index' },
  'cj/index': { component: 'cj/index' },
  'resource_hub/index': { component: 'resource_hub/index' },
  'resource_check/index': { component: 'resource_check/index' },
  'monitor/index': { component: 'monitor/index' },
  'monitor/realtime': { component: 'monitor/realtime' },
  'monitor/setting': { component: 'monitor/setting' },
  'monitor/rule': { component: 'monitor/rule' },
  'monitor/event': { component: 'monitor/event' },
  'monitor/access': { component: 'monitor/access' },
  // 模版 / 生成 / 数据库 / 应用
  'template/index': { component: 'template/index/index' },
  'template/ads': { component: 'template/ads/index' },
  'template/wizard': { component: 'template/wizard/index' },
  'tpl_config/theme': { component: 'tpl_config/theme/index' },
  'theme_design/design': { component: 'theme_design/design/index' },
  'theme_design/page_builder': { component: 'theme_design/page_builder/index' },
  'template_market/index': { component: 'template_market/index/index' },
  'theme_gen/index': { component: 'theme_gen/index/index' },
  'make/opt': { component: 'make/opt/index' },
  'make/index': { component: 'make/index/index' },
  'make/index?ac2=wap': { component: 'make/index/index' },
  'make/map': { component: 'make/map/index' },
  'database/index': { component: 'database/index/index' },
  'database/sql': { component: 'database/sql/index' },
  'database/rep': { component: 'database/rep/index' },
  'addon/index': { component: 'addon/index/index' },
  'urlsend/index': { component: 'urlsend/index/index' },
  'safety/file': { component: 'safety/file/index' },
  'safety/checkup': { component: 'safety/checkup/index' },
  'safety/data': { component: 'safety/data/index' },
  // 系统模块（各页独立 Vue 表单）
  'system/config': { component: 'system/config/index' },
  'system/configuser': { component: 'system/configuser/index' },
  'system/configuseraccess': { component: 'system/configuseraccess/index' },
  'system/configupload': { component: 'system/configupload/index' },
  'system/configaisearch': { component: 'system/configaisearch/index' },
  'meilisearch/index': { component: 'system/meilisearch/index' },
  'system/searchconfig': { component: 'system/searchconfig/index', path: 'system/searchconfig' },
  'system/bufferconfig': { component: 'system/bufferconfig/index', path: 'system/bufferconfig' },
  'system/configassistant': { component: 'system/configassistant/index' },
  'system/configthemeai': { component: 'system/configthemeai/index' },
  'system/configaicontent': { component: 'system/configaicontent/index' },
  'system/configcollect': { component: 'system/configcollect/index' },
  'system/configconnect': { component: 'system/configconnect/index' },
  'system/configemail': { component: 'system/configemail/index' },
  'system/configsms': { component: 'system/configsms/index' },
  'system/configpush': { component: 'system/configpush/index' },
  'system/configanalytics': { component: 'system/configanalytics/index' },
  'timming/index': { component: 'system/timming/index' },
  'domain/index': { component: 'system/domain/index' },
  'api_doc/index': { component: 'system/apidoc/index' },
}

/** 菜单已注册但尚未实现 SPA 时的兜底页（正常迁移完成后不应命中） */
const PENDING_COMPONENT = 'mac/pending/index'

/** 菜单叶子 → SPA 路由 path 段（相对 /mac/{moduleId}/） */
export function macLeafPath(leaf: MacMenuLeaf): string {
  const key = `${leaf.controller}/${leaf.action}`
  const override = SPA_PAGES[key]?.path
  if (override) return override

  const segments = [leaf.controller, leaf.action].filter(Boolean)
  if (leaf.param) {
    const slug = leaf.param
      .split('&')
      .map((part) => part.replace(/=/g, '-'))
      .join('_')
      .replace(/[^a-zA-Z0-9_-]/g, '')
    if (slug) segments.push(slug)
  }
  return segments.join('/')
}

export function macRouteName(moduleId: string, leaf: MacMenuLeaf): string {
  return `mac-${moduleId}-${leaf.id}`
}

function leafComponent(leaf: MacMenuLeaf): string {
  const key = `${leaf.controller}/${leaf.action}`
  return SPA_PAGES[key]?.component || PENDING_COMPONENT
}

/** info 入口若与 data 列表共用同一 SPA 组件（抽屉编辑），不在侧栏展示 */
function shouldHideInMenu(leaf: MacMenuLeaf): boolean {
  if (leaf.action !== 'info') return false
  const infoKey = `${leaf.controller}/${leaf.action}`
  const dataKey = `${leaf.controller}/data`
  const infoPage = SPA_PAGES[infoKey]
  const dataPage = SPA_PAGES[dataKey]
  if (!infoPage || !dataPage) return false
  return infoPage.component === dataPage.component
}

function resolveActiveMenuForHiddenLeaf(
  leaf: MacMenuLeaf,
  moduleId: string,
  items: MacMenuLeaf[],
): string | undefined {
  const dataLeaf = items.find(
    (item) => item.controller === leaf.controller && item.action === 'data' && !item.param,
  )
  return dataLeaf ? macRouteName(moduleId, dataLeaf) : undefined
}

function leafMeta(
  leaf: MacMenuLeaf,
  moduleId: string,
  orderNo: number,
  items: MacMenuLeaf[],
) {
  const hideInMenu = shouldHideInMenu(leaf)
  return {
    title: leaf.title,
    type: 1 as const,
    show: hideInMenu ? (0 as const) : (1 as const),
    hideInMenu,
    activeMenu: hideInMenu ? resolveActiveMenuForHiddenLeaf(leaf, moduleId, items) : undefined,
    orderNo,
    moduleKey: moduleId,
    macLeafId: leaf.id,
    macController: leaf.controller,
    macAction: leaf.action,
    macParam: leaf.param || undefined,
    icon: resolveLeafIcon(leaf, moduleId),
  }
}

/**
 * 将 MacCMS 菜单模块转为 vue-router 路由树。
 * 所有叶子均为 SPA 路由；未实现页面使用占位组件，后续按模块替换。
 */
export function macModulesToRoutes(modules: MacMenuModule[]): RouteRecordRaw[] {
  return modules.map((mod, modIndex) => {
    const children: RouteRecordRaw[] = mod.items.map((leaf, leafIndex) => {
      const name = macRouteName(mod.id, leaf)
      return {
        path: macLeafPath(leaf),
        name,
        meta: leafMeta(leaf, mod.id, leafIndex, mod.items),
        component: leafComponent(leaf),
        // component 此阶段是页面键（字符串），挂载前才解析成真实组件
      } as unknown as RouteRecordRaw
    })

    const firstChild = children[0]
    const redirect = firstChild
      ? `/mac/${mod.id}/${firstChild.path}`
      : undefined

    return {
      path: `/mac/${mod.id}`,
      name: `mac-module-${mod.id}`,
      redirect,
      meta: {
        title: mod.title,
        type: 0,
        show: 1,
        orderNo: modIndex,
        moduleKey: mod.id,
        hideChildrenInMenu: true,
        icon: resolveModuleIcon(mod.id),
      },
      children,
    } as RouteRecordRaw
  })
}

export function resolveModuleKeyFromRouteName(
  modules: MacMenuModule[],
  routeName?: string | null,
): string | undefined {
  if (!routeName) return undefined
  for (const mod of modules) {
    if (routeName === `mac-module-${mod.id}`) return mod.id
    for (const leaf of mod.items) {
      if (routeName === macRouteName(mod.id, leaf)) return mod.id
    }
  }
  return undefined
}
