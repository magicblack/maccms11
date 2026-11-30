/**
 * 关联内容输入框 ↔ 接口 `relations`。
 *
 * 输入框是 v10 的英文逗号串，项可以是 ID 也可以是名称（v10 `Vod.php:313-320`：全是数字按 ID，否则按名称匹配）。
 * 接口一项是 `{dst_mid, dst_id}`（后端校验存在）或 `{dst_mid, dst_name}`（原样保留）。
 */

export type ContentRelation = { dst_mid: number; dst_id: number; dst_name: string }
export type ContentRelationWrite = { dst_mid: number; dst_id: number } | { dst_mid: number; dst_name: string }

/** 拆逗号串：去空白、丢空项，顺序不变。 */
export function relationTokens(value: unknown): string[] {
  return String(value ?? '')
    .split(',')
    .map((s) => s.trim())
    .filter((s) => s !== '')
}

/**
 * 「选择返回」追加（v10 `static_new/js/admin_common.js` `onSelectResult`）：原文保留、已有的不重复、
 * 末尾没有逗号先补逗号再拼。返回新串和实际追加了几项。
 */
export function appendRelationIds(current: string, ids: Array<number | string>): { value: string; added: number } {
  let value = String(current ?? '')
  let added = 0
  for (const raw of ids) {
    const id = String(raw).trim()
    if (id === '') continue
    if (`,${value},`.includes(`,${id},`)) continue
    if (value.length > 0 && !value.endsWith(',')) value += ','
    value += id
    added++
  }
  return { value, added }
}

/** 读：按模块拆回输入框，`dst_id > 0` 写 ID，否则写原名称（迁移来的未匹配项）。 */
export function relationsToFields(
  relations: ContentRelation[] | undefined,
  fields: Record<string, number>,
): Record<string, string> {
  const out: Record<string, string> = {}
  for (const [field, mid] of Object.entries(fields)) {
    out[field] = (relations || [])
      .filter((r) => r.dst_mid === mid)
      .map((r) => (r.dst_id > 0 ? String(r.dst_id) : r.dst_name))
      .join(',')
  }
  return out
}

/**
 * 存：输入框 → `relations`。表单里没有的字段沿用读回时的原值；一个字段都没有时返回 `null`，调用方不提交 `relations`
 * （后端缺省＝不动库里的关联），免得别的保存入口把关联清空。
 * 读回时就是名称项（`dst_id = 0`）的原样按名称回传——迁移来的名称、已删掉内容的旧 ID 不因为站长没动过而在保存时被拒；
 * 其余正整数按 ID（后端校验存在），非数字按名称（v10 允许按名称关联）。
 */
export function relationsFromFields(
  payload: Record<string, unknown>,
  fields: Record<string, number>,
  cached: ContentRelation[] | undefined,
): ContentRelationWrite[] | null {
  if (!Object.keys(fields).some((field) => field in payload)) return null
  const out: ContentRelationWrite[] = []
  for (const [field, mid] of Object.entries(fields)) {
    const old = (cached || []).filter((r) => r.dst_mid === mid)
    if (!(field in payload)) {
      for (const r of old) out.push(r.dst_id > 0 ? { dst_mid: mid, dst_id: r.dst_id } : { dst_mid: mid, dst_name: r.dst_name })
      continue
    }
    const names = new Set(old.filter((r) => r.dst_id <= 0).map((r) => r.dst_name))
    for (const token of relationTokens(payload[field])) {
      if (names.has(token)) out.push({ dst_mid: mid, dst_name: token })
      else if (/^[1-9]\d*$/.test(token)) out.push({ dst_mid: mid, dst_id: Number(token) })
      else out.push({ dst_mid: mid, dst_name: token })
    }
  }
  return out
}
