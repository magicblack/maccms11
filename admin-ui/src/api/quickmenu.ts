/**
 * 后台快捷菜单配置 API（v11 `admin-config` 标签的 `quickmenu` scope，
 * 阶段 18「部署编排」18S 交付）。
 *
 * 对应 v10 `application/extra/quickmenu.php`（后台首页/侧栏的自定义快捷入口）：
 * - `GET /admin/config/quickmenu` → `{items: string[]}`
 * - `PUT /admin/config/quickmenu` 体 `{items: string[]}`（**局部更新**，未提交的键保持原值）
 *
 * `items` 每项是 v10 的「名称,地址」单行字符串（如 `测试远程地址菜单,//www.baidu.com/`），
 * **后端只存不解析**：地址段既可以是后台内部路由（`system/config`），也可以是外部
 * 链接，解析与跳转由前端负责。契约上限：最多 100 项、单项 ≤ 255 字符、去首尾空白
 * 后不能为空、不允许换行（违反或出现未知键一律 422 `validation_failed`）。
 *
 * 本模块只放取值与数据获取，**不放展示文案**。
 */
import {
  fetchAdminConfigScope,
  saveAdminConfigScope,
} from '@/api/adminScopedConfig'

export type V11QuickmenuConfig = {
  items: string[]
}

export function fetchQuickmenuConfig() {
  return fetchAdminConfigScope<V11QuickmenuConfig>('quickmenu')
}

/** 局部更新：只提交 `items`（该 scope 目前只有这一个键） */
export function saveQuickmenuConfig(items: string[]) {
  return saveAdminConfigScope<V11QuickmenuConfig>('quickmenu', { items })
}
