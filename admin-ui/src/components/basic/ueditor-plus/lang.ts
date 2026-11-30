/**
 * 富文本编辑器的界面语言。
 *
 * UEditorPlus 只自带 `zh-cn`、`en` 两套语言包（`public/static/UEditorPlus/lang/`）：简体、繁体中文用 `zh-cn`，
 * 其余后台语言用 `en`。繁体暂不另补 zh-tw 语言包：编辑器术语简繁差异小，补一份 18K 的第三方语言包还要随 UEditorPlus
 * 升级维护，收益不抵成本。
 */
export type UeditorLang = 'zh-cn' | 'en'

export function ueditorLangFor(locale: string): UeditorLang {
  return locale === 'zh-Hans' || locale === 'zh-Hant' ? 'zh-cn' : 'en'
}

/** 加载过的语言包：`UE.I18N` 只给新实例留目标语言，其余挪到这里，切回时还给它 */
const loaded: Record<string, unknown> = {}

/**
 * 新编辑器实例化前调用。UEditorPlus 构造时只要 `UE.I18N` 非空，就**取它的第一个键**当界面语言，忽略配置里的 `lang`
 * （`ueditor.all.js` 的 `checkCurLang()`）；所以页面里第一次挂载的编辑器用了哪种语言，此后切换后台语言再新开编辑器
 * 也还是它。这里让 `UE.I18N` 只剩目标语言：已加载过就放回，没加载过就清空，由编辑器按 `lang` 去加载语言包脚本。
 */
export function prepareUeditorI18n(ue: { I18N?: Record<string, unknown> } | undefined, lang: UeditorLang): void {
  const i18n = ue?.I18N
  if (!i18n) return
  for (const key of Object.keys(i18n)) {
    loaded[key] = i18n[key]
    delete i18n[key]
  }
  if (loaded[lang] !== undefined) i18n[lang] = loaded[lang]
}
