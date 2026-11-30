/**
 * 网站参数「预留参数」中的扩展字段（地区/语言/年代等），v11 `/admin/options/{key}`
 */
import { http } from '@/adapters/http'
import { tr } from '@/api/i18nLabels'

export type OptionKey =
  | 'vod_area'
  | 'vod_lang'
  | 'vod_year'
  | 'vod_class'
  | 'vod_state'
  | 'vod_version'
  | 'art_class'
  | 'actor_area'
  | 'vod_weekday'

const OPTION_KEY_SET = new Set<string>([
  'vod_area',
  'vod_lang',
  'vod_year',
  'vod_class',
  'vod_state',
  'vod_version',
  'art_class',
  'actor_area',
  'vod_weekday',
])

export function fetchOptions(key: OptionKey) {
  return http.get<string[]>(`/admin/options/${key}`)
}

export async function saveOptions(key: OptionKey, values: string[]) {
  return http.put<string[]>(`/admin/options/${key}`, values)
}

export function isOptionKey(key: string): key is OptionKey {
  return OPTION_KEY_SET.has(key)
}

/** v10 配置页字段 ↔ v11 options key */
export const OPTION_CONFIG_FIELD_MAP: { configKey: string; optionKey: OptionKey; label: string }[] = [
  { configKey: 'app.vod_extend_class', optionKey: 'vod_class', get label() { return tr('api.options.vodClass') } },
  { configKey: 'app.vod_extend_state', optionKey: 'vod_state', get label() { return tr('api.options.vodState') } },
  { configKey: 'app.vod_extend_version', optionKey: 'vod_version', get label() { return tr('api.options.vodVersion') } },
  { configKey: 'app.vod_extend_area', optionKey: 'vod_area', get label() { return tr('api.options.vodArea') } },
  { configKey: 'app.vod_extend_lang', optionKey: 'vod_lang', get label() { return tr('api.options.vodLang') } },
  { configKey: 'app.vod_extend_year', optionKey: 'vod_year', get label() { return tr('api.options.vodYear') } },
  { configKey: 'app.art_extend_class', optionKey: 'art_class', get label() { return tr('api.options.artClass') } },
  { configKey: 'app.actor_extend_area', optionKey: 'actor_area', get label() { return tr('api.options.actorArea') } },
  { configKey: 'app.vod_extend_weekday', optionKey: 'vod_weekday', get label() { return tr('api.options.vodWeekday') } },
]

function splitOptionText(value: unknown): string[] {
  if (Array.isArray(value)) return value.map(String).filter(Boolean)
  return String(value ?? '')
    .split(/[,，\n]/)
    .map((s) => s.trim())
    .filter(Boolean)
}

export async function loadOptionsAsConfigFields(): Promise<Record<string, string>> {
  const out: Record<string, string> = {}
  await Promise.all(
    OPTION_CONFIG_FIELD_MAP.map(async ({ configKey, optionKey }) => {
      const field = configKey.replace(/^app\./, '')
      try {
        const values = await fetchOptions(optionKey)
        out[field] = values.join(',')
      } catch {
        out[field] = ''
      }
    }),
  )
  return out
}

export async function saveConfigFieldsToOptions(appConfig: Record<string, unknown>) {
  const tasks: Promise<unknown>[] = []
  for (const { configKey, optionKey } of OPTION_CONFIG_FIELD_MAP) {
    const field = configKey.replace(/^app\./, '')
    if (!(field in appConfig)) continue
    tasks.push(saveOptions(optionKey, splitOptionText(appConfig[field])))
  }
  await Promise.all(tasks)
}
