import type { MacMenuLeaf } from '@/data/mac-menu.types'

/** 顶栏主模块 → Ant Design Iconify */
const MODULE_ICONS: Record<string, string> = {
  '1': 'ant-design:home-outlined',
  '2': 'ant-design:setting-outlined',
  '3': 'ant-design:appstore-outlined',
  '4': 'ant-design:play-square-outlined',
  '5': 'ant-design:file-text-outlined',
  '6': 'ant-design:team-outlined',
  '7': 'ant-design:layout-outlined',
  '8': 'ant-design:tool-outlined',
  '9': 'ant-design:cloud-download-outlined',
  '10': 'ant-design:database-outlined',
  '11': 'ant-design:appstore-add-outlined',
  '12': 'ant-design:global-outlined',
  '13': 'ant-design:read-outlined',
  '14': 'ant-design:video-camera-outlined',
  '15': 'ant-design:dashboard-outlined',
}

/** 侧栏叶子菜单 → Iconify 图标（按菜单 id，与 mac-menu.json 对应） */
const LEAF_ICONS: Record<string, string> = {
  // 首页
  '11': 'ant-design:smile-outlined',
  '12': 'ant-design:menu-outlined',
  // 系统
  '21': 'ant-design:global-outlined',
  '211': 'ant-design:user-switch-outlined',
  '2111': 'ant-design:safety-certificate-outlined',
  '213': 'ant-design:cloud-upload-outlined',
  '215': 'ant-design:search-outlined',
  '216': 'ant-design:filter-outlined',
  '217': 'ant-design:robot-outlined',
  '218': 'ant-design:bg-colors-outlined',
  '219': 'ant-design:tags-outlined',
  '24': 'ant-design:import-outlined',
  '27': 'ant-design:api-outlined',
  '291': 'ant-design:mail-outlined',
  '292': 'ant-design:message-outlined',
  '293': 'ant-design:notification-outlined',
  '2910': 'ant-design:clock-circle-outlined',
  '2920': 'ant-design:cluster-outlined',
  '295': 'ant-design:book-outlined',
  // 分类 / 互动
  '31': 'ant-design:folder-outlined',
  '32': 'ant-design:flag-outlined',
  '33': 'ant-design:link-outlined',
  '34': 'ant-design:form-outlined',
  '35': 'ant-design:comment-outlined',
  '36': 'ant-design:wechat-outlined',
  '37': 'ant-design:font-colors-outlined',
  '38': 'ant-design:paper-clip-outlined',
  '39': 'ant-design:check-square-outlined',
  '3904': 'ant-design:file-search-outlined',
  '3910': 'ant-design:calendar-outlined',
  // 文章
  '51': 'ant-design:unordered-list-outlined',
  '52': 'ant-design:edit-outlined',
  '53': 'ant-design:lock-outlined',
  '54': 'ant-design:eye-invisible-outlined',
  '59': 'ant-design:interaction-outlined',
  '591': 'ant-design:copy-outlined',
  // 漫画
  '131': 'ant-design:read-outlined',
  '132': 'ant-design:file-add-outlined',
  '133': 'ant-design:lock-outlined',
  '134': 'ant-design:audit-outlined',
  '139': 'ant-design:setting-outlined',
  '1391': 'ant-design:copy-outlined',
  '1392': 'ant-design:disconnect-outlined',
  '1393': 'ant-design:dollar-outlined',
  // 视频
  '41': 'ant-design:cloud-server-outlined',
  '42': 'ant-design:play-circle-outlined',
  '43': 'ant-design:download-outlined',
  '44': 'ant-design:video-camera-outlined',
  '45': 'ant-design:plus-square-outlined',
  '46': 'ant-design:link-outlined',
  '47': 'ant-design:lock-outlined',
  '48': 'ant-design:hourglass-outlined',
  '481': 'ant-design:pay-circle-outlined',
  '482': 'ant-design:ordered-list-outlined',
  '483': 'ant-design:close-circle-outlined',
  '484': 'ant-design:filter-outlined',
  '485': 'ant-design:file-outlined',
  '486': 'ant-design:schedule-outlined',
  '49': 'ant-design:switcher-outlined',
  '491': 'ant-design:copy-outlined',
  '495': 'ant-design:star-outlined',
  '496': 'ant-design:user-outlined',
  '497': 'ant-design:warning-outlined',
  // 网址
  '121': 'ant-design:unordered-list-outlined',
  '122': 'ant-design:plus-circle-outlined',
  '123': 'ant-design:lock-outlined',
  '124': 'ant-design:eye-invisible-outlined',
  '129': 'ant-design:interaction-outlined',
  '1291': 'ant-design:copy-outlined',
  // 用户
  '61': 'ant-design:safety-outlined',
  '62': 'ant-design:usergroup-add-outlined',
  '63': 'ant-design:user-outlined',
  '64': 'ant-design:credit-card-outlined',
  '641': 'ant-design:shopping-cart-outlined',
  '65': 'ant-design:shopping-outlined',
  '66': 'ant-design:history-outlined',
  '661': 'ant-design:security-scan-outlined',
  '67': 'ant-design:transaction-outlined',
  '68': 'ant-design:wallet-outlined',
  '69': 'ant-design:bell-outlined',
  '671': 'ant-design:bar-chart-outlined',
  '672': 'ant-design:audit-outlined',
  '673': 'ant-design:robot-outlined',
  '675': 'ant-design:history-outlined',
  '674': 'ant-design:check-circle-outlined',
  '691': 'ant-design:gift-outlined',
  '692': 'ant-design:thunderbolt-outlined',
  // 模板
  '71': 'ant-design:layout-outlined',
  '72': 'ant-design:picture-outlined',
  '73': 'ant-design:compass-outlined',
  '74': 'ant-design:skin-outlined',
  '75': 'ant-design:highlight-outlined',
  '76': 'ant-design:shop-outlined',
  '77': 'ant-design:experiment-outlined',
  // 生成
  '81': 'ant-design:control-outlined',
  '82': 'ant-design:home-outlined',
  '821': 'ant-design:mobile-outlined',
  '83': 'ant-design:environment-outlined',
  // 采集
  '93': 'ant-design:cloud-download-outlined',
  '94': 'ant-design:code-outlined',
  '95': 'ant-design:cloud-outlined',
  // 数据库
  '101': 'ant-design:database-outlined',
  '102': 'ant-design:code-outlined',
  '103': 'ant-design:swap-outlined',
  // 应用
  '111': 'ant-design:appstore-add-outlined',
  '112': 'ant-design:send-outlined',
  '113': 'ant-design:file-protect-outlined',
  '11301': 'ant-design:medicine-box-outlined',
  '114': 'ant-design:bug-outlined',
  // 直播
  '141': 'ant-design:video-camera-outlined',
  '142': 'ant-design:tags-outlined',
  // 监控
  '151': 'ant-design:dashboard-outlined',
  '152': 'ant-design:line-chart-outlined',
  '153': 'ant-design:setting-outlined',
  '154': 'ant-design:alert-outlined',
  '155': 'ant-design:exception-outlined',
  '156': 'ant-design:eye-outlined',
}

const DEFAULT_ICON = 'ant-design:file-outlined'

export function resolveModuleIcon(moduleId: string): string {
  return MODULE_ICONS[moduleId] || DEFAULT_ICON
}

export function resolveLeafIcon(leaf: MacMenuLeaf, moduleId: string): string {
  if (LEAF_ICONS[leaf.id]) {
    return LEAF_ICONS[leaf.id]
  }
  return resolveModuleIcon(moduleId)
}
