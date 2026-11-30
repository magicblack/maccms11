/**
 * 网站默认模板（`ConfigService` `template` scope，非站群 `/admin/sites`）。
 *
 * - `active` ↔ 网站参数 UI `site.template_dir`（PC 默认模板包）
 * - `mobile_active` ↔ `site.mob_template_dir`
 * - `html_dir` ↔ `site.html_dir`（PC）
 * - `mobile_html_dir` ↔ `site.mob_html_dir`、`mobile_ads_dir` ↔ `site.mob_ads_dir`（手机模板，）
 */
import { http } from '@/adapters/http'
import { fetchTemplates, type TemplateItem } from '@/api/templateActive'

export type V11TemplateConfig = {
  active: string
  mobile_active: string
  html_dir: string
  mobile_html_dir: string
  mobile_ads_dir: string
  /** `GET /admin/config/template` 只读附带；仅需 `config.read` */
  available_templates?: TemplateItem[]
}

function parseAvailableTemplates(raw: unknown): TemplateItem[] | undefined {
  if (!Array.isArray(raw)) return undefined
  const items: TemplateItem[] = []
  for (const row of raw) {
    if (!row || typeof row !== 'object') continue
    const name = String((row as { name?: unknown }).name ?? '').trim()
    if (!name) continue
    items.push({
      name,
      is_active: Boolean((row as { is_active?: unknown }).is_active),
      builtin: Boolean((row as { builtin?: unknown }).builtin),
      in_use: Boolean((row as { in_use?: unknown }).in_use),
      site_changes: ((row as { site_changes?: TemplateItem['site_changes'] }).site_changes) ?? null,
    })
  }
  return items.length ? items : undefined
}

export async function fetchTemplateConfig(): Promise<V11TemplateConfig> {
  const raw = (await http.get<Record<string, unknown>>('/admin/config/template')) as Record<string, unknown>
  return {
    active: String(raw?.active ?? ''),
    mobile_active: String(raw?.mobile_active ?? ''),
    html_dir: String(raw?.html_dir ?? ''),
    mobile_html_dir: String(raw?.mobile_html_dir ?? ''),
    mobile_ads_dir: String(raw?.mobile_ads_dir ?? 'ads'),
    available_templates: parseAvailableTemplates(raw?.available_templates),
  }
}

export function templateItemsToSelectOptions(
  items: { name: string }[],
): { label: string; value: string }[] {
  return items.map((item) => ({ label: item.name, value: item.name }))
}

export async function saveTemplateConfig(patch: Partial<V11TemplateConfig>): Promise<V11TemplateConfig> {
  return (await http.put<V11TemplateConfig>('/admin/config/template', patch)) as V11TemplateConfig
}

/** 写入 `config.site.*` 供现有模板表单绑定 */
export function templateConfigToSiteUi(tpl: V11TemplateConfig): Record<string, string> {
  return {
    template_dir: tpl.active,
    mob_template_dir: tpl.mobile_active,
    html_dir: tpl.html_dir,
    mob_html_dir: tpl.mobile_html_dir,
    mob_ads_dir: tpl.mobile_ads_dir,
  }
}

/** 与 `templateLoaded` 快照比对，只提交改动键 */
export function siteUiToTemplatePatch(
  site: Record<string, unknown>,
  loaded: Record<string, string>,
): Partial<V11TemplateConfig> {
  const patch: Partial<V11TemplateConfig> = {}
  const pairs: [Exclude<keyof V11TemplateConfig, 'available_templates'>, string][] = [
    ['active', 'template_dir'],
    ['mobile_active', 'mob_template_dir'],
    ['html_dir', 'html_dir'],
    ['mobile_html_dir', 'mob_html_dir'],
    ['mobile_ads_dir', 'mob_ads_dir'],
  ]
  for (const [apiKey, uiKey] of pairs) {
    const cur = String(site[uiKey] ?? '').trim()
    const prev = String(loaded[uiKey] ?? '').trim()
    if (cur !== prev) patch[apiKey] = cur
  }
  return patch
}

export async function fetchTemplateSelectOptions(): Promise<{ label: string; value: string }[]> {
  const tpl = await fetchTemplateConfig()
  if (tpl.available_templates?.length) {
    return templateItemsToSelectOptions(tpl.available_templates)
  }
  const items = await fetchTemplates()
  return templateItemsToSelectOptions(items)
}
