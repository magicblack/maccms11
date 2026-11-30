import { computed, ref } from 'vue'
import { useRouter } from 'vue-router'
import { useMenuStore } from '@/store/modules/menu'
import { transformI18n } from '@/hooks/useI18n'
import { macLeafPath, macRouteName } from '@/adapters/mac/macMenuToRoutes'

export type PaletteKind = 'menu' | 'field' | 'action'

export type PaletteItem = {
  id: string
  kind: PaletteKind
  title: string
  group?: string
  hint?: string
  keywords?: string
  run: () => void
}

type PaletteProvider = () => PaletteItem[]

const extraProviders: PaletteProvider[] = []
const openState = ref(false)

/** 页面可注册字段/动作，供以后全局搜配置项 */
export function registerPaletteProvider(provider: PaletteProvider) {
  extraProviders.push(provider)
  return () => {
    const i = extraProviders.indexOf(provider)
    if (i >= 0) extraProviders.splice(i, 1)
  }
}

export function useCommandPalette() {
  const router = useRouter()
  const menuStore = useMenuStore()

  const menuItems = computed<PaletteItem[]>(() => {
    const items: PaletteItem[] = []
    for (const mod of menuStore.modules) {
      for (const leaf of mod.items) {
        const path = `/mac/${mod.id}/${macLeafPath(leaf)}`
        items.push({
          id: `menu:${mod.id}:${leaf.id}`,
          kind: 'menu',
          title: transformI18n(leaf.title),
          hint: `${transformI18n(mod.title)} · ${leaf.controller}/${leaf.action}`,
          keywords: `${transformI18n(mod.title)} ${transformI18n(leaf.title)} ${leaf.controller} ${leaf.action}`,
          run: () => {
            menuStore.setActiveModule(mod.id)
            router.push({ name: macRouteName(mod.id, leaf) }).catch(() => {
              router.push(path)
            })
          },
        })
      }
    }
    return items
  })

  const allItems = computed(() => {
    const extra = extraProviders.flatMap((fn) => {
      try {
        return fn()
      } catch {
        return []
      }
    })
    return [...menuItems.value, ...extra]
  })

  function search(query: string, limit = 24): PaletteItem[] {
    const q = query.trim().toLowerCase()
    const pool = allItems.value
    if (!q) return pool.slice(0, limit)
    return pool
      .filter((item) => `${item.title} ${item.hint || ''} ${item.keywords || ''}`.toLowerCase().includes(q))
      .slice(0, limit)
  }

  function open() {
    openState.value = true
  }
  function close() {
    openState.value = false
  }
  function toggle() {
    openState.value = !openState.value
  }

  return {
    isOpen: openState,
    open,
    close,
    toggle,
    search,
    allItems,
  }
}
