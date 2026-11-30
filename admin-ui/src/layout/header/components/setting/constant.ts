import { theme } from 'ant-design-vue';

const { defaultAlgorithm, darkAlgorithm } = theme;

export const themeStyle = [
  {
    labelKey: 'components.layoutGlobal.navThemeLight',
    value: 'light',
  },
  {
    labelKey: 'components.layoutGlobal.navThemeDark',
    value: 'dark',
  },
  {
    labelKey: 'components.layoutGlobal.navThemeRealDark',
    value: 'realDark',
  },
] as const;

/** 主题色 */
export const themeColor = {
  light: defaultAlgorithm,
  dark: defaultAlgorithm,
  realDark: darkAlgorithm,
} as const;
export type ThemeColor = keyof typeof themeColor;

/** 主题色 */
export const themeColors = [
  {
    titleKey: 'components.layoutGlobal.colorTechBlue',
    key: 'techBlue',
    value: '#1677FF',
  },
  {
    titleKey: 'components.layoutGlobal.colorDust',
    key: 'dust',
    value: '#F5222D',
  },
  {
    titleKey: 'components.layoutGlobal.colorVolcano',
    key: 'volcano',
    value: '#FA541C',
  },
  {
    titleKey: 'components.layoutGlobal.colorSunset',
    key: 'sunset',
    value: '#FAAD14',
  },
  {
    titleKey: 'components.layoutGlobal.colorCyan',
    key: 'cyan',
    value: '#13C2C2',
  },
  {
    titleKey: 'components.layoutGlobal.colorGreen',
    key: 'green',
    value: '#52C41A',
  },
  {
    titleKey: 'components.layoutGlobal.colorGeekblue',
    key: 'geekblue',
    value: '#2F54EB',
  },
  {
    titleKey: 'components.layoutGlobal.colorPurple',
    key: 'purple',
    value: '#722ED1',
  },
] as const;

/** 导航模式（布局方式） */
export const layouts = [
  {
    labelKey: 'components.layoutGlobal.layoutSidemenu',
    value: 'sidemenu',
  },
  {
    labelKey: 'components.layoutGlobal.layoutTopmenu',
    value: 'topmenu',
  },
] as const;

/** 界面显示相关 */
export const uiSettings = [
  {
    labelKey: 'components.layoutGlobal.uiCacheTabs',
    value: 'cacheTabs',
  },
] as const;
