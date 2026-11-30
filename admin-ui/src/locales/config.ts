/**
 * 九语（规范第十一章；与后端契约 LangCode、config/lang.php allow_lang_list 同一套代码）。
 * 本文件不引入任何模块，便于在 Node 里直接单测（tests/js/admin-ui-locale.test.mjs）。
 */
export const LOCALE_CODES = ['zh-Hans', 'zh-Hant', 'en', 'ja', 'ko', 'de', 'es', 'fr', 'pt'] as const;

export type LocaleType = (typeof LOCALE_CODES)[number];

export const DEFAULT_LOCALE: LocaleType = 'zh-Hans';

/** 是否为九语之一（后端 profile.lang 等外部取值先过这一关） */
export function isLocaleType(code: unknown): code is LocaleType {
  return typeof code === 'string' && (LOCALE_CODES as readonly string[]).includes(code);
}

/**  之前浏览器本地存储里的旧代码 → 规范代码（旧值映射只放这一处） */
const LEGACY_LOCALE_CODES: Record<string, LocaleType> = {
  zh_CN: 'zh-Hans',
  zh_TW: 'zh-Hant',
  ja_JP: 'ja',
  ko_KR: 'ko',
  de_DE: 'de',
  es_ES: 'es',
  fr_FR: 'fr',
  pt_PT: 'pt',
};

/** 本地存储的语言值 → 规范代码；旧值按上表映射，未知值回退 DEFAULT_LOCALE */
export function normalizeStoredLocale(value: unknown): LocaleType {
  if (isLocaleType(value)) {
    return value;
  }
  if (typeof value === 'string' && Object.hasOwn(LEGACY_LOCALE_CODES, value)) {
    return LEGACY_LOCALE_CODES[value];
  }
  return DEFAULT_LOCALE;
}

/**
 * 浏览器语言标签 → 九语。
 * `zh-TW`/`zh-HK`/`zh-MO`/`zh-Hant*` → zh-Hant；其余 `zh*` → zh-Hans；
 * 主标签匹配 en/ja/ko/de/es/fr/pt；都不认则 DEFAULT_LOCALE。
 */
export function mapBrowserLanguageTag(tag: string): LocaleType | null {
  const raw = String(tag || '').trim();
  if (!raw) return null;
  if (isLocaleType(raw)) return raw;
  const lower = raw.toLowerCase().replace(/_/g, '-');
  if (
    lower.startsWith('zh-hant') ||
    lower.startsWith('zh-tw') ||
    lower.startsWith('zh-hk') ||
    lower.startsWith('zh-mo')
  ) {
    return 'zh-Hant';
  }
  if (lower.startsWith('zh')) {
    return 'zh-Hans';
  }
  const primary = lower.split('-')[0] ?? '';
  return isLocaleType(primary) ? primary : null;
}

/** 按 navigator.languages 顺序取第一个可映射的九语；可注入 languages 便于单测。 */
export function detectBrowserLocale(
  languages: readonly string[] | null | undefined = undefined,
): LocaleType {
  let list: readonly string[] = languages ?? [];
  if (languages === undefined && typeof navigator !== 'undefined') {
    const nav = navigator as Navigator & { userLanguage?: string };
    list =
      nav.languages && nav.languages.length > 0
        ? [...nav.languages]
        : [nav.language || nav.userLanguage || ''];
  }
  for (const tag of list) {
    const mapped = mapBrowserLanguageTag(tag);
    if (mapped) return mapped;
  }
  return DEFAULT_LOCALE;
}

export const localeList = [
  {
    lang: 'zh-Hans',
    label: '简体中文',
    icon: '🇨🇳',
    title: '语言',
  },
  {
    lang: 'zh-Hant',
    label: '繁體中文',
    icon: '🇨🇳',
    title: '語言',
  },
  {
    lang: 'en',
    label: 'English',
    icon: '🇺🇸',
    title: 'Language',
  },
  {
    lang: 'ja',
    label: '日本語',
    icon: '🇯🇵',
    title: '言語',
  },
  {
    lang: 'ko',
    label: '한국어',
    icon: '🇰🇷',
    title: '언어',
  },
  {
    lang: 'de',
    label: 'Deutsch',
    icon: '🇩🇪',
    title: 'Sprache',
  },
  {
    lang: 'es',
    label: 'Español',
    icon: '🇪🇸',
    title: 'Idioma',
  },
  {
    lang: 'fr',
    label: 'Français',
    icon: '🇫🇷',
    title: 'Langue',
  },
  {
    lang: 'pt',
    label: 'Português',
    icon: '🇵🇹',
    title: 'Idioma',
  },
] as const;
