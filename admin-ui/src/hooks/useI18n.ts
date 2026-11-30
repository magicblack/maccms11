import type { Composer } from 'vue-i18n';
import * as locales from '@/locales';

type I18nGlobalTranslation = Composer['t'];
type I18nTranslationRestParameters = [string, any];

function getKey(namespace: string | undefined, key: string) {
  if (!namespace) {
    return key;
  }
  if (key.startsWith(namespace)) {
    return key;
  }
  return `${namespace}.${key}`;
}

export function useI18n(namespace?: string): {
  t: I18nGlobalTranslation;
} {
  const i18n = locales.i18n;
  const normalFn = {
    t: (key: string) => {
      return getKey(namespace, key);
    },
  };

  if (!i18n) {
    return normalFn;
  }

  const { t } = i18n.global;

  const tFn: I18nGlobalTranslation = (key: string, ...arg: any[]) => {
    if (!key) return '';
    if (!key.includes('.') && !namespace) return key;
    return t(getKey(namespace, key), ...(arg as I18nTranslationRestParameters));
  };
  return Object.assign(i18n.global, { t: tFn });
}

/** 旧版 Layui 迁移遗留的 i18n 键（menu/xxx、admin/xxx/yyy），未命中翻译时不应原样展示 */
export function isLegacyMacI18nKey(message: string): boolean {
  return /^[a-z][\w-]*(\/[a-z][\w-]*)+$/i.test(message);
}

function translateI18nKey(key: string): string {
  const i18n = locales.i18n;
  if (!i18n?.global) {
    return '';
  }
  const { global } = i18n;
  const candidates = [key, key.replace(/\//g, '.')];
  for (let i = 0; i < candidates.length; i += 1) {
    const candidate = candidates[i];
    if (global.te(candidate)) {
      return String(global.t(candidate));
    }
  }
  return '';
}

/**
 * 国际化转换工具函数，主要用于处理动态路由的title
 * @param {string | Title18n} message message
 * @param isI18n  默认为true，获取对应的翻译文本,否则返回本身
 * @returns message
 */
export function transformI18n(message: string | Title18n = '', isI18n = true) {
  if (!message) {
    return '';
  }
  const i18n = locales.i18n;

  // 处理动态路由的title, 格式 { 'zh-Hans': '', en: '' }（键为 LocaleType）
  if (typeof message === 'object') {
    return message[i18n.global?.locale];
  }

  if (isI18n && typeof message === 'string') {
    const translated = translateI18nKey(message);
    if (translated) {
      return translated;
    }
    if (isLegacyMacI18nKey(message)) {
      return '';
    }
    return message;
  }
  return message;
}

// 主要用于配合vscode i18nn ally插件的提示。此功能仅用于路由和菜单。请在其他地方使用 vue-i18n 的 useI18n
export const t = (key: string) => key;
