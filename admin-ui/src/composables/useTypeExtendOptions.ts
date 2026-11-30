import { computed, ref, watch, type Ref } from 'vue'
import { fetchTypeExtend } from '@/api/type'

type AutoOption = { value: string }

/**
 * 内容编辑页按所选分类取快捷选项：子分类 → 父分类 → 全局选项字典，
 * 回退由后端 `GET /admin/types/{id}/extend` 完成。分类切换时重新取；取不到时用调用方给的全局选项。
 */
export function useTypeExtendOptions(typeId: () => number | string | null | undefined) {
  const extend = ref<Record<string, string[]>>({})

  watch(
    typeId,
    async (id) => {
      const n = Number(id || 0)
      if (n <= 0) {
        extend.value = {}
        return
      }
      try {
        const data = await fetchTypeExtend(n)
        const out: Record<string, string[]> = {}
        for (const [key, raw] of Object.entries((data?.extend || {}) as Record<string, unknown>)) {
          const list = Array.isArray(raw) ? raw.map(String) : typeof raw === 'string' ? raw.split(',') : []
          out[key] = list.map((v) => v.trim()).filter((v) => v !== '')
        }
        // 切换过快时只认最后一次选择
        if (Number(typeId() || 0) === n) extend.value = out
      } catch {
        extend.value = {}
      }
    },
    { immediate: true },
  )

  /** 该分类的 `key` 快捷选项；分类没取到时用 `fallback`（全局字典）。 */
  function optionsFor(key: string, fallback?: Ref<AutoOption[]>) {
    return computed<AutoOption[]>(() => {
      const list = extend.value[key]
      if (list && list.length) return list.map((value) => ({ value }))
      return fallback ? fallback.value : []
    })
  }

  return { extend, optionsFor }
}
