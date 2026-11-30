import type { CompanionField } from './companionTabs'

export type CompanionFormState = {
  text: Record<string, string>
  typeText: Record<string, string>
  lists: Record<string, string[]>
  rows: Record<string, { image: string; link: string }[]>
  flags: Record<string, boolean>
}

/** 插件 schema `type=int`：ConfigService 只接受 JSON number，不能传字符串。 */
export function companionIntValue(raw: string, field: CompanionField): number {
  const s = String(raw ?? '').trim()
  // 小数（库里旧值、粘贴）取整，不要当成非法值退回 min —— 那会把 2.5 静默存成 0
  const parsed = s === '' ? Number.NaN : Number(s)
  if (!Number.isFinite(parsed)) {
    return typeof field.min === 'number' ? field.min : 0
  }
  let n = Math.trunc(parsed)
  if (typeof field.min === 'number' && n < field.min) {
    n = field.min
  }
  if (typeof field.max === 'number' && n > field.max) {
    n = field.max
  }
  return n
}

/** 配套 type_id：接口可能回 int、逗号串或数组，统一为 MacTypePicker 的 modelValue 字符串。 */
export function companionTypeIdText(raw: unknown, multiple: boolean): string {
  if (raw == null || raw === '' || raw === 0 || raw === '0') {
    return ''
  }
  if (multiple) {
    const tokens = Array.isArray(raw)
      ? raw.map((x) => String(x))
      : splitTypeIdTokens(String(raw))
    return tokens.filter((s) => s && s !== '0').join(',')
  }
  if (typeof raw === 'number' && Number.isFinite(raw) && raw > 0) {
    return String(raw)
  }
  const first = splitTypeIdTokens(String(raw))[0]
  if (first) {
    return first
  }
  const n = Number(raw)
  return Number.isFinite(n) && n > 0 ? String(n) : ''
}

function splitTypeIdTokens(raw: string): string[] {
  return String(raw)
    .split(/[,，\s]+/)
    .map((s) => s.trim())
    .filter((s) => s && s !== '0')
}

export function companionIntDisplay(raw: unknown): string {
  if (raw === undefined || raw === null || raw === '') {
    return ''
  }
  if (typeof raw === 'number' && Number.isFinite(raw)) {
    return String(raw)
  }
  if (typeof raw === 'string') {
    return raw.trim()
  }
  return String(raw)
}

/**
 * 主题配套 tab → PUT /admin/plugins/{slug}/config 请求体。
 * 与 ConfigService::assertType 对齐（bool / int / type_id 单选等）。
 */
export function buildCompanionPayload(
  fields: CompanionField[],
  state: CompanionFormState,
): Record<string, unknown> {
  const body: Record<string, unknown> = {}
  for (const field of fields) {
    if (field.type === 'type_id') {
      const raw = (state.typeText[field.key] ?? '').trim()
      body[field.key] = field.multiple ? raw : raw === '' ? 0 : Number(raw)
    } else if (field.type === 'int') {
      body[field.key] = companionIntValue(state.text[field.key] ?? '', field)
    } else if (field.type === 'media_rows') {
      body[field.key] = state.rows[field.key] ?? []
    } else if (field.type === 'string_list') {
      body[field.key] = state.lists[field.key] ?? []
    } else if (field.type === 'bool') {
      body[field.key] = state.flags[field.key] === true
    } else {
      body[field.key] = state.text[field.key] ?? ''
    }
  }
  return body
}
