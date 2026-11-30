/**
 * 扁平 config scope ↔ 页面嵌套 `root.key` 的共用转换。
 *
 * - bool → radio `'0'/'1'`
 * - int → 数字字符串
 * - secret：回显可为 `********`；提交掩码 = 未改（键不进 PUT）；空串 = 清空
 */
import { http } from '@/adapters/http'

export const FLAT_SCOPE_SECRET_MASK = '********'

export type FlatScopeFieldSpec = {
  /** GET/PUT /admin/config/{scope} */
  scope: string
  /** 页面嵌套根（如 `ai_seo`） */
  nestKey: string
  /** 页面标题的 i18n key，渲染时再翻译 */
  title: string
  boolKeys?: readonly string[]
  /** key → 缺省整数 */
  intKeys?: Readonly<Record<string, number>>
  /** key → 缺省字符串（含 enum） */
  stringKeys?: Readonly<Record<string, string>>
  secretKeys?: readonly string[]
}

function bool01(v: unknown): string {
  return v === true || v === 1 || v === '1' ? '1' : '0'
}

function parseBool(v: unknown): boolean {
  return v === true || v === 1 || v === '1'
}

function parseIntOr(v: unknown, fallback: number): number {
  const n = Number(v)
  return Number.isFinite(n) ? Math.trunc(n) : fallback
}

export function v11FlatToUi(
  cfg: Record<string, unknown>,
  spec: FlatScopeFieldSpec,
): Record<string, unknown> {
  const out: Record<string, unknown> = {}
  for (const k of spec.boolKeys || []) {
    out[k] = bool01(cfg[k])
  }
  for (const [k, def] of Object.entries(spec.intKeys || {})) {
    out[k] = String(cfg[k] ?? def)
  }
  for (const [k, def] of Object.entries(spec.stringKeys || {})) {
    out[k] = cfg[k] == null || cfg[k] === undefined ? def : String(cfg[k])
  }
  for (const k of spec.secretKeys || []) {
    out[k] = cfg[k] == null || cfg[k] === undefined ? '' : String(cfg[k])
  }
  return out
}

/** 页面嵌套子树 → PUT 局部体；掩码 secret 跳过，空串清空 */
export function uiFlatToV11Update(
  ui: Record<string, unknown>,
  spec: FlatScopeFieldSpec,
): Record<string, unknown> {
  const body: Record<string, unknown> = {}
  const src = ui || {}

  for (const k of spec.boolKeys || []) {
    if (k in src) body[k] = parseBool(src[k])
  }
  for (const [k, def] of Object.entries(spec.intKeys || {})) {
    if (k in src) body[k] = parseIntOr(src[k], def)
  }
  for (const k of Object.keys(spec.stringKeys || {})) {
    if (k in src) body[k] = String(src[k] ?? '')
  }
  for (const k of spec.secretKeys || []) {
    if (!(k in src)) continue
    const raw = String(src[k] ?? '')
    if (raw === FLAT_SCOPE_SECRET_MASK) continue
    body[k] = raw
  }
  return body
}

export function fetchFlatScopeForUi(spec: FlatScopeFieldSpec) {
  return http.get<Record<string, unknown>>(`/admin/config/${spec.scope}`).then((cfg) => ({
    title: spec.title,
    config: { [spec.nestKey]: v11FlatToUi(cfg || {}, spec) },
    meta: { [`v11_${spec.scope}`]: true },
  }))
}

export async function saveFlatScope(spec: FlatScopeFieldSpec, uiSubtree: Record<string, unknown>) {
  const body = uiFlatToV11Update(uiSubtree, spec)
  await http.put(`/admin/config/${spec.scope}`, body)
  return null
}
