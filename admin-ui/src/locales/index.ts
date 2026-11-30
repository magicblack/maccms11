import { createI18n, type I18nOptions } from 'vue-i18n';
import { DEFAULT_LOCALE } from './config';
import { setHtmlPageLang, setLoadLocalePool } from './helper';
import { setupDayjsLocale } from './dayjsLocale';
import type { App } from 'vue';
import { useLocaleStoreWithOut } from '@/store/modules/locale';

async function createI18nOptions(): Promise<I18nOptions> {
  const localeStore = useLocaleStoreWithOut();
  const locale = localeStore.getLocale;
  const defaultLocal = await import(`./lang/${locale}.ts`);
  const message = defaultLocal.default?.message ?? {};

  setHtmlPageLang(locale);
  setupDayjsLocale(locale);
  setLoadLocalePool((loadLocalePool) => {
    loadLocalePool.push(locale);
  });

  return {
    locale,
    // legacy: false,
    fallbackLocale: DEFAULT_LOCALE, // set fallback locale
    messages: {
      [locale]: message as { [key: string]: string },
    },
    globalInjection: true,
    silentTranslationWarn: true, // true - warning off
    missingWarn: false,
    silentFallbackWarn: true,
  };
}
type Options = Awaited<ReturnType<typeof createI18nOptions>>;

// ReturnType<typeof createI18n<false, Options>>
export let i18n = createI18n({} as Options);

// setup i18n instance with global
export async function setupI18n(app: App) {
  const options = await createI18nOptions();
  i18n = createI18n(options);
  app.use(i18n);
}
