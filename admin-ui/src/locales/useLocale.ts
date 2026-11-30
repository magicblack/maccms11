/**
 * Multi-language related operations
 */
import { unref, computed } from 'vue';
import { loadLocalePool, setHtmlPageLang } from './helper';
import { i18n } from './';
import type { LocaleType } from './config';
import type { Locale } from 'ant-design-vue/es/locale-provider';
import zhCN from 'ant-design-vue/es/locale/zh_CN';
import zhTW from 'ant-design-vue/es/locale/zh_TW';
import enUS from 'ant-design-vue/es/locale/en_US';
import jaJP from 'ant-design-vue/es/locale/ja_JP';
import koKR from 'ant-design-vue/es/locale/ko_KR';
import deDE from 'ant-design-vue/es/locale/de_DE';
import esES from 'ant-design-vue/es/locale/es_ES';
import frFR from 'ant-design-vue/es/locale/fr_FR';
import ptPT from 'ant-design-vue/es/locale/pt_PT';
import { setupDayjsLocale } from './dayjsLocale';

import { useLocaleStoreWithOut } from '@/store/modules/locale';

const ANTD_LOCALE_FALLBACK: Record<LocaleType, Locale> = {
  'zh-Hans': zhCN,
  'zh-Hant': zhTW,
  en: enUS,
  ja: jaJP,
  ko: koKR,
  de: deDE,
  es: esES,
  fr: frFR,
  pt: ptPT,
};

interface LangModule {
  message: Recordable;
  dateLocale: Recordable;
  dateLocaleName: string;
}

function setI18nLanguage(locale: LocaleType) {
  const localeStore = useLocaleStoreWithOut();

  if (i18n.mode === 'legacy') {
    i18n.global.locale = locale;
  } else {
    (i18n.global.locale as any).value = locale;
  }
  localeStore.setLocale(locale);
  setHtmlPageLang(locale);
  setupDayjsLocale(locale);
}

export function useLocale() {
  const localeStore = useLocaleStoreWithOut();
  const getLocale = computed(() => localeStore.getLocale);

  const getAntdLocale = computed<Locale>(() => {
    const key = unref(getLocale);
    const msg = i18n.global.getLocaleMessage(key) as Recordable;
    return (msg?.antdLocale as Locale) || ANTD_LOCALE_FALLBACK[key] || zhCN;
  });

  // Switching the language will change the locale of useI18n
  // And submit to configuration modification
  async function changeLocale(locale: LocaleType) {
    const globalI18n = i18n.global;
    const currentLocale = unref(globalI18n.locale);
    if (currentLocale === locale) {
      return locale;
    }

    if (loadLocalePool.includes(locale)) {
      setI18nLanguage(locale);
      return locale;
    }
    const langModule = ((await import(`./lang/${locale}.ts`)) as any).default as LangModule;
    if (!langModule) return;

    const { message } = langModule;

    globalI18n.setLocaleMessage(locale, message);
    loadLocalePool.push(locale);

    setI18nLanguage(locale);
    return locale;
  }

  return {
    getLocale,
    changeLocale,
    getAntdLocale,
  };
}
