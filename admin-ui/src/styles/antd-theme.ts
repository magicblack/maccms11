import type { ThemeConfig } from 'ant-design-vue/es/config-provider/context'

/**
 * ant-design-vue ConfigProvider 主题
 * 与 tokens.css 保持同步
 *
 * 组件 token 只能用 ant-design-vue 4.x 认识的名字（见 `node_modules/ant-design-vue/es/<组件>/style/index.d.ts` 的
 * `ComponentToken` 与全局 AliasToken）。#1109 删掉了 18 个 React 版 antd 的 token 名（Layout.headerHeight/headerBg 等），
 * 它们从未生效，删除不改变外观。
 */
export const macAdminTheme: ThemeConfig = {
  token: {
    colorPrimary: '#40CC92',
    colorSuccess: '#40CC92',
    colorWarning: '#f59e0b',
    colorError: '#ef4444',
    colorInfo: '#3b82f6',
    colorText: '#1a2233',
    colorTextSecondary: '#64748b',
    colorTextTertiary: '#94a3b8',
    colorBorder: '#e8edf3',
    colorBorderSecondary: '#e8edf3',
    colorBgContainer: '#fcfdfe',
    colorBgLayout: '#f0f3f7',
    colorBgElevated: '#ffffff',
    borderRadius: 8,
    borderRadiusLG: 12,
    fontSize: 14,
    fontFamily:
      '"PingFang SC", "Hiragino Sans GB", "Microsoft YaHei", -apple-system, BlinkMacSystemFont, sans-serif',
    controlHeight: 36,
    motionDurationMid: '0.22s',
    motionEaseInOut: 'cubic-bezier(0.22, 1, 0.36, 1)',
    zIndexPopupBase: 1300,
  },
  components: {
    Menu: {
      itemMarginInline: 4,
      fontSize: 13,
      colorItemText: '#64748b',
      colorItemTextSelected: '#2db87d',
      colorItemBgSelected: '#e4f8f0',
      colorItemBgHover: '#fafefc',
    },
    Button: {
      borderRadius: 8,
      controlHeight: 36,
    },
    Table: {
      fontSize: 14,
    },
    Card: {
      borderRadiusLG: 12,
      paddingLG: 16,
    },
  },
}

export default macAdminTheme
