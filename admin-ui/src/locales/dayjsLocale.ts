import dayjs from 'dayjs';
import 'dayjs/locale/zh-cn';
import 'dayjs/locale/zh-tw';
import 'dayjs/locale/en';
import 'dayjs/locale/ja';
import 'dayjs/locale/ko';
import 'dayjs/locale/de';
import 'dayjs/locale/es';
import 'dayjs/locale/fr';
import 'dayjs/locale/pt';
import type { LocaleType } from './config';

/** vue-i18n 语言 → dayjs locale 名 */
const DAYJS_LOCALE_MAP: Record<LocaleType, string> = {
  'zh-Hans': 'zh-cn',
  'zh-Hant': 'zh-tw',
  en: 'en',
  ja: 'ja',
  ko: 'ko',
  de: 'de',
  es: 'es',
  fr: 'fr',
  pt: 'pt',
};

export function setupDayjsLocale(locale: LocaleType) {
  dayjs.locale(DAYJS_LOCALE_MAP[locale] || DAYJS_LOCALE_MAP['zh-Hans']);
}
