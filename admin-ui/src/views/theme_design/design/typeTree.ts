import type { TypeRow } from '@/api/type'

export type TypePickerNode = { id: string; name: string; children?: { id: string; name: string }[] }

export function buildTypePickerTree(list: TypeRow[]): TypePickerNode[] {
  const rows = list || []
  const roots = rows.filter((r) => Number(r.type_pid) === 0)
  return roots.map((root) => ({
    id: String(root.type_id),
    name: root.type_name,
    children: rows
      .filter((c) => Number(c.type_pid) === Number(root.type_id))
      .map((c) => ({ id: String(c.type_id), name: c.type_name })),
  }))
}
