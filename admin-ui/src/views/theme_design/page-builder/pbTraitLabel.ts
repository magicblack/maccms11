import type { Composer } from 'vue-i18n'

const TRAIT_PREFIX = 'views.theme_design.pageBuilder.traits.'

/** v10 page_builder.html：trait_* 面板键常映射到 pb_trait_* 语言包 */
const FIELD_ALIASES: Record<string, string> = {
  trait_title: 'pb_trait_title',
  trait_more_url: 'pb_trait_more_url',
  trait_icon: 'pb_trait_icon',
  trait_variant: 'pb_trait_variant',
  trait_category: 'pb_trait_category',
  trait_count: 'pb_trait_count',
  trait_sort: 'pb_trait_sort',
  trait_by: 'pb_trait_sort',
  trait_layout: 'pb_trait_layout',
  trait_period: 'pb_trait_period',
  trait_member_visual: 'pb_trait_member_visual',
  trait_paging: 'pb_trait_paging',
  trait_refresh: 'pb_trait_refresh',
  trait_pageurl: 'pb_trait_pageurl',
  trait_relation: 'pb_trait_relation',
  trait_bind: 'pb_trait_bind',
  trait_card: 'pb_trait_card',
  trait_cover_ratio: 'pb_trait_cover_ratio',
  trait_rank_style: 'pb_trait_rank_style',
  trait_col_left: 'pb_trait_col_left',
  trait_col_right: 'pb_trait_col_right',
  trait_stack_at: 'pb_trait_stack_at',
  trait_nav_max: 'pb_trait_nav_max',
  trait_nav_search: 'pb_trait_nav_search',
  trait_icon_none: 'pb_trait_icon_none',
  trait_title_key: 'trait_string_key',
  trait_section_head_sort: 'trait_head_sort',
  trait_section_sort_route: 'trait_sort_route',
}

function candidateKeys(labelKey: string): string[] {
  const out: string[] = []
  const seen = new Set<string>()
  const push = (k: string) => {
    if (!k || seen.has(k)) return
    seen.add(k)
    out.push(k)
  }

  push(labelKey)
  const alias = FIELD_ALIASES[labelKey]
  if (alias) push(alias)

  if (labelKey.startsWith('trait_variant_')) {
    push(labelKey.replace(/^trait_variant_/, 'pb_trait_variant_'))
  }
  if (labelKey.startsWith('trait_icon_') && !labelKey.startsWith('pb_trait_icon_')) {
    push(`pb_trait_icon_${labelKey.slice('trait_icon_'.length)}`)
  }
  if (labelKey.startsWith('trait_sort_') && !labelKey.startsWith('pb_trait_sort_')) {
    push(`pb_trait_sort_${labelKey.slice('trait_sort_'.length)}`)
  }
  if (labelKey.startsWith('trait_layout_') && !labelKey.startsWith('pb_trait_layout_')) {
    push(`pb_trait_layout_${labelKey.slice('trait_layout_'.length)}`)
  }
  if (labelKey.startsWith('trait_bind_') && !labelKey.startsWith('pb_trait_bind_')) {
    push(`pb_trait_bind_${labelKey.slice('trait_bind_'.length)}`)
  }
  if (labelKey.startsWith('trait_period_') && !labelKey.startsWith('pb_trait_period_')) {
    push(`pb_trait_period_${labelKey.slice('trait_period_'.length)}`)
  }
  if (labelKey.startsWith('trait_ratio_') && !labelKey.startsWith('pb_trait_ratio_')) {
    push(`pb_trait_ratio_${labelKey.slice('trait_ratio_'.length)}`)
  }
  if (labelKey.startsWith('trait_card_') && !labelKey.startsWith('pb_trait_card_')) {
    push(`pb_trait_card_${labelKey.slice('trait_card_'.length)}`)
  }
  if (labelKey.startsWith('trait_rank_style_') && !labelKey.startsWith('pb_trait_rank_style_')) {
    push(`pb_trait_rank_style_${labelKey.slice('trait_rank_style_'.length)}`)
  }
  if (labelKey.startsWith('trait_pageurl_') && !labelKey.startsWith('pb_trait_pageurl_')) {
    push(`pb_trait_pageurl_${labelKey.slice('trait_pageurl_'.length)}`)
  }
  if (labelKey.startsWith('trait_member_visual_') && !labelKey.startsWith('pb_trait_member_visual_')) {
    push(`pb_trait_member_visual_${labelKey.slice('trait_member_visual_'.length)}`)
  }
  if (labelKey.startsWith('trait_decor_') && !labelKey.startsWith('pb_trait_decor_')) {
    push(`pb_trait_decor_${labelKey.slice('trait_decor_'.length)}`)
  }
  if (labelKey.startsWith('trait_channel_') && !labelKey.startsWith('pb_trait_channel_')) {
    push(`pb_trait_channel_${labelKey.slice('trait_channel_'.length)}`)
  }
  if (labelKey.startsWith('trait_footer_') && !labelKey.startsWith('pb_trait_footer_')) {
    push(`pb_trait_footer_${labelKey.slice('trait_footer_'.length)}`)
  }

  return out
}

/** 属性面板 trait 文案（catalog 的 label_key，如 trait_title） */
export function pbTraitLabel(
  t: Composer['t'],
  labelKey: string | undefined,
  fallback: string,
): string {
  if (!labelKey) {
    return fallback
  }
  for (const key of candidateKeys(labelKey)) {
    const i18nKey = TRAIT_PREFIX + key
    const out = t(i18nKey)
    if (typeof out === 'string' && out !== '' && out !== i18nKey) {
      return out
    }
  }
  return fallback || labelKey
}
