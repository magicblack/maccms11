import { defineStore } from 'pinia';
import {
  DEFAULT_LOCALE,
  detectBrowserLocale,
  type LocaleType,
  normalizeStoredLocale,
} from '@/locales/config';
import { store } from '@/store';
import { LOCALE_KEY } from '@/enums/cacheEnum';
import { Storage } from '@/utils/Storage';

interface LocaleState {
  locale: LocaleType;
}

/**
 * 读本地存储；#1063 前的旧值（zh_CN 等）或未知值规范化后回写。
 * 从未存过时按浏览器语言选九语并写回。
 */
function readStoredLocale(): LocaleType {
  const stored = Storage.get(LOCALE_KEY, null);
  if (stored === null) {
    const detected = detectBrowserLocale();
    Storage.set(LOCALE_KEY, detected);
    return detected;
  }
  const locale = normalizeStoredLocale(stored);
  if (stored !== locale) {
    Storage.set(LOCALE_KEY, locale);
  }
  return locale;
}

export const useLocaleStore = defineStore('locale',{
  state: (): LocaleState => ({
    locale: readStoredLocale(),
  }),
  getters: {
    getLocale(): LocaleType {
      return this.locale ?? DEFAULT_LOCALE;
    },
  },
  actions: {
    setLocale(locale: LocaleType) {
      this.locale = locale;
      Storage.set(LOCALE_KEY, locale);
    },
  },
});

// Need to be used outside the setup
export function useLocaleStoreWithOut() {
  return useLocaleStore(store);
}
