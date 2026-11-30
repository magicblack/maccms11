import { lookupOrFallback } from '@/composables/lookupForbiddenNotice'
import { computed, onMounted, ref } from 'vue'
import { fetchTypeList, type TypeRow } from '@/api/type'

export type VodTypeOption = { label: string; value: number }

export function flattenVodTypeOptions(rows: TypeRow[], prefix = ''): VodTypeOption[] {
  const out: VodTypeOption[] = []
  for (const row of rows) {
    if (Number(row.type_mid) !== 1) continue
    const label = prefix ? `${prefix}${row.type_name}` : row.type_name
    out.push({ label, value: Number(row.type_id) })
    if (row.children?.length) {
      out.push(...flattenVodTypeOptions(row.children, `${label} / `))
    }
  }
  return out
}

export function useVodTypeOptions(autoLoad = true) {
  const typeOptions = ref<VodTypeOption[]>([])
  const loading = ref(false)

  async function loadTypeOptions() {
    loading.value = true
    try {
      const data = await lookupOrFallback(fetchTypeList(), { list: [], total: 0 })
      typeOptions.value = flattenVodTypeOptions(data.list || [])
    } finally {
      loading.value = false
    }
  }

  const typeLabelById = computed(() => {
    const map = new Map<number, string>()
    for (const opt of typeOptions.value) {
      map.set(opt.value, opt.label)
    }
    return map
  })

  /** 列表行 `type_id` → 分类名（`typeOptions` 来自全量 `/admin/types` 树） */
  function resolveTypeLabel(typeId: number | string | undefined | null): string {
    if (typeId == null || typeId === '') {
      return '—'
    }
    const id = Number(typeId)
    if (!Number.isFinite(id) || id < 1) {
      return '—'
    }
    return typeLabelById.value.get(id) ?? '—'
  }

  if (autoLoad) {
    onMounted(loadTypeOptions)
  }

  return { typeOptions, typeLabelById, resolveTypeLabel, loading, loadTypeOptions }
}

/** 用已有分类下拉项解析 `type_id`（文章/漫画/网址等页已加载 type_tree 时复用） */
export function resolveTypeLabelFromOptions(
  options: Array<{ label: string; value: number | string }>,
  typeId: number | string | undefined | null,
): string {
  if (typeId == null || typeId === '') {
    return '—'
  }
  const id = Number(typeId)
  if (!Number.isFinite(id) || id < 1) {
    return '—'
  }
  const hit = options.find((o) => Number(o.value) === id)
  return hit?.label ?? '—'
}

/** 列表名称列：无分类时不显示占位符 */
export function listTypeLabel(
  options: Array<{ label: string; value: number | string }>,
  typeId: number | string | undefined | null,
): string {
  const label = resolveTypeLabelFromOptions(options, typeId)
  return label === '—' ? '' : label
}
