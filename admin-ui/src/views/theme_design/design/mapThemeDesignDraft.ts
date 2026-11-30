import type { ThemeDesignConfig } from '@/api/generated/models/themeDesignConfig'
import type { ThemeDesignSaveStepRequestStep } from '@/api/generated/models/themeDesignSaveStepRequestStep'
import type { ThemeDesignDraft } from '@/views/theme_design/types'

const API_COLOR_KEYS = [
  'accent',
  'accent_ink',
  'bg',
  'surface',
  'surface_2',
  'text',
  'text_muted',
  'border',
] as const

export type WizardSaveStep = ThemeDesignSaveStepRequestStep | 'preset' | 'preset_reset'

/** API 8 色 → 向导简化的 primary/accent/bg/text */
export function apiColorsToUi(colors: Record<string, string> | undefined): Record<string, string> {
  const c = colors || {}
  const accent = c.accent || '#1677ff'
  return {
    primary: accent,
    accent,
    bg: c.bg || '#ffffff',
    text: c.text || '#1f1f1f',
    ...c,
  }
}

/** 向导色板 → API attributes.colors（保留已有 8 色键，用 UI 值覆盖对应项） */
export function uiColorsToApi(ui: Record<string, string> | undefined, prev?: Record<string, string>): Record<string, string> {
  const base = { ...(prev || {}) }
  const u = ui || {}
  if (u.primary) base.accent = u.primary
  if (u.accent) base.accent = u.accent
  if (u.bg) base.bg = u.bg
  if (u.text) base.text = u.text
  for (const key of API_COLOR_KEYS) {
    if (u[key]) base[key] = u[key]
  }
  return base
}

export function apiToUi(config: ThemeDesignConfig, themeDir: string, step = 0): ThemeDesignDraft {
  const attr = config.attributes || {}
  const navbar = config.navbar || {}
  const footer = config.footer || {}
  const typeIds = (navbar.type_ids || []).map((id) => String(id))
  const footerLinks = (footer.links || [])
    .filter((l) => (l.text && String(l.text).trim()) || (l.url && String(l.url).trim()))
    .map((l) => ({ label: String(l.text || ''), url: String(l.url || '') }))
  const footerTypeIds = (footer.type_ids || []).map((id) => String(id))

  return {
    theme: themeDir,
    step,
    preset_id: (attr as { preset_id?: string }).preset_id || 'preset-clean',
    color_scheme: attr.color_scheme || 'indigo',
    header: {
      logo: attr.logo || '',
      title: '',
      chrome: 'site_nav',
    },
    nav: footerLinks.length ? footerLinks : [{ label: '', url: '/' }],
    nav_type_ids: typeIds,
    footer_type_ids: footerTypeIds,
    footer_links: footerLinks.length ? footerLinks : [{ label: '', url: '/' }],
    footer_copyright: String((attr as { footer_copyright?: string }).footer_copyright || ''),
    default_avatar: String((attr as { default_avatar?: string }).default_avatar || ''),
    colors: apiColorsToUi(attr.colors as Record<string, string>),
    font_family: attr.font_family || '',
    font_size: attr.font_size ?? 16,
    homepage_blocks: [],
  }
}

export function wizardStepToSaveStep(stepIndex: number): WizardSaveStep | null {
  if (stepIndex === 0) return 'preset'
  if (stepIndex === 1) return 'site_chrome'
  if (stepIndex === 2) return 'attributes'
  return null
}

export function uiToStepPayload(
  stepIndex: number,
  draft: ThemeDesignDraft,
  prevConfig?: ThemeDesignConfig,
): { step: WizardSaveStep; data: Record<string, unknown> } | null {
  const prevAttr = prevConfig?.attributes || {}
  const prevColors = (prevAttr.colors || {}) as Record<string, string>

  if (stepIndex === 0) {
    return {
      step: 'preset',
      data: {
        preset_id: draft.preset_id || (prevAttr as { preset_id?: string }).preset_id || 'preset-clean',
        keep_homepage: true,
      },
    }
  }

  if (stepIndex === 1) {
    const links = (draft.footer_links || draft.nav || [])
      .filter((l) => l.label.trim() || l.url.trim())
      .map((l) => ({ text: l.label.trim(), url: l.url.trim() }))
    return {
      step: 'site_chrome',
      data: {
        attributes: {
          logo: draft.header?.logo || '',
          footer_copyright: draft.footer_copyright ?? String(prevAttr.footer_copyright || ''),
          default_avatar: draft.default_avatar ?? String(prevAttr.default_avatar || ''),
        },
        navbar: {
          type_ids: (draft.nav_type_ids || []).map((id) => Number(id)).filter((n) => n > 0),
        },
        footer: {
          type_ids: (draft.footer_type_ids || []).map((id) => Number(id)).filter((n) => n > 0),
          links,
        },
      },
    }
  }

  if (stepIndex === 2) {
    const font = draft.font_family || ''
    const payload: Record<string, unknown> = {
      colors: uiColorsToApi(draft.colors, prevColors),
      font_size: draft.font_size ?? 16,
    }
    if (font && font !== 'system' && font !== 'sans' && font !== 'serif') {
      payload.font_family = font
    } else if (font === 'sans') {
      payload.font_family = "Inter, 'Noto Sans SC', system-ui, sans-serif"
    } else if (font === 'serif') {
      payload.font_family = 'Georgia, serif'
    }
    return { step: 'attributes', data: payload }
  }

  return null
}
