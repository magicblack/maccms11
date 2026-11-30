/**
 * 主题设计 / 页面构建器的**本地类型**（自 `api/themeDesign.ts` 迁出）。
 *
 * v10 兼容层整层删除后，主题设计/PB 的页面与组件按用户口径「保留等以后接入」，
 * 但它们的类型原先定义在已删的 `api/themeDesign.ts` 里 —— 于是把这些纯类型
 * 搬到特性本地，避免在十几个文件里各写一份。
 * **v11 主题端点就绪后**：换成 v11 generated 类型，本文件删除。
 */
export type ThemeDesignTheme = {
  dir: string
  name: string
  preset?: string
  active?: boolean
  designable?: boolean
}

export type ThemeDesignDraft = {
  theme: string
  step: number
  preset_id?: string
  color_scheme?: string
  header?: { logo?: string; title?: string; chrome?: string }
  nav?: { label: string; url: string }[]
  nav_type_ids?: string[]
  footer_type_ids?: string[]
  footer_links?: { label: string; url: string }[]
  footer_copyright?: string
  default_avatar?: string
  colors?: Record<string, string>
  font_family?: string
  font_size?: number
  homepage_blocks?: PbBlock[]
}

export type PbKitItem = {
  id: string
  name: string
  category: string
  kind?: string
  palette?: boolean
  palette_inject?: boolean
  page_types?: string[]
  requires?: string[]
  props_schema?: Record<
    string,
    {
      type: string
      label: string
      label_key?: string
      default?: unknown
      options?: { label: string; value: string; label_key?: string }[]
      min?: number
      max?: number
      step?: number
      placeholder?: string
      option_source?: string
      mid?: number
    }
  >
}

export type PbBlock = {
  id: string
  /** kit 组件 id，如 vod_list */
  component?: string
  label: string
  enabled: boolean
  props?: Record<string, unknown>
  /** 容器槽位（columns/section/filmstrip 等），键为 slot 名 */
  slots?: Record<string, PbBlock[]>
}

export type ThemeDesignPage = {
  title?: string
  theme: string
  preview_url?: string
  draft: ThemeDesignDraft
  themes: ThemeDesignTheme[]
  presets?: { id: string; label: string; desc?: string; swatch?: string }[]
  step?: number
  type_tree?: { id: string; name: string; children?: { id: string; name: string }[] }[]
}

export type PageBuilderPage = {
  title?: string
  theme?: string
  route?: string
  blocks: PbBlock[]
  kit: PbKitItem[]
  preview_url?: string
  draft?: Pick<ThemeDesignDraft, 'header' | 'nav' | 'colors'>
}

export type PreviewHtmlResult = {
  rev: number
  html: string
  css: string[]
}

export type PreviewHtmlPayload = {
  theme: string
  route?: string
  blocks: PbBlock[]
  site_title?: string
  nav?: { label: string; url: string }[]
  colors?: { primary?: string; bg?: string; text?: string }
  selected_path?: string | null
}

export type TdAiAppliedSummary = {
  colors?: number
  font?: number
  font_size?: number
  sections?: number
  blocks?: number
  nav?: number
}

export type TdAiCoverageItem = {
  requirement: string
  status: 'implemented' | 'partial' | 'skipped' | string
  note?: string
}

export type TdAiGenerateResponse = {
  code: number
  msg: string
  applied?: TdAiAppliedSummary
  coverage?: TdAiCoverageItem[]
  new_theme?: string
  new_created?: boolean
  preview?: string
  design_url?: string
}

export type TdAiDetected = {
  colors?: Record<string, string>
  font_family?: string
  font_size?: number
  theme_name?: string
  notes?: string[]
}

export type TdAiDetectResponse = {
  code: number
  msg: string
  detected?: TdAiDetected
  mode?: string
}
