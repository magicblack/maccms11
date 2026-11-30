<template>
  <div id="pb-blocks-panel" class="pb-blocks-panel" data-testid="pb-component-palette">
    <div class="pb-blocks-panel__tools">
      <input
        v-model="query"
        type="search"
        class="pb-blocks-panel__search"
        :placeholder="$t('views.theme_design.pageBuilder.componentPalette.k0ce9a9')"
        autocomplete="off"
      />
      <span class="pb-blocks-panel__count">{{ paletteItems.length }} {{ $t('views.theme_design.pageBuilder.componentPalette.k526e02') }}</span>
    </div>
    <div class="gjs-blocks-c pb-blocks-panel__scroll">
      <section v-for="group in grouped" :key="group.category" class="gjs-block-category">
        <div class="gjs-title">{{ categoryLabel(group.category) }}</div>
        <div class="gjs-blocks-categories">
          <div
            v-for="item in group.items"
            :key="item.id"
            class="gjs-block"
            :class="[
              `gjs-block-kind-${item.kind || item.category || 'default'}`,
              isSelectOnly(item) ? 'pb-block-select-only' : '',
            ]"
            :data-pb-kind="item.kind || item.category || item.id"
            :draggable="!isSelectOnly(item)"
            :title="item.id"
            @dragstart="onDragStart($event, item)"
            @dragend="onDragEnd"
            @click="onItemClick(item)"
          >
            <div class="gjs-block__media" v-html="blockThumbSvg(item.kind, item.category)" />
            <div class="gjs-block-label">{{ item.name }}</div>
          </div>
        </div>
      </section>
      <p v-if="!grouped.length" class="pb-blocks-panel__empty">{{ $t('views.theme_design.pageBuilder.componentPalette.k1cb210') }}</p>
    </div>
  </div>
</template>

<script lang="ts" setup>
  import { computed, ref } from 'vue'
  import { blockThumbSvg } from './pbBlockThumb'
  import type { PbKitItem } from './types'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'PbComponentPalette' })

  const props = defineProps<{
    kit: PbKitItem[]
    /** 当前路由允许的组件 id；缺省不过滤 */
    allowedIds?: string[] | null
    /** 仅选中不可拖入的组件 id（如首页 channel_strip） */
    selectOnlyIds?: string[]
  }>()

  const emit = defineEmits<{ dragKit: [kitId: string | null]; selectChrome: [kitId: string] }>()

  const query = ref('')
  /** drop 可能先于 dragend；延迟清空，避免插入前丢失 kitId */
  let clearTimer: ReturnType<typeof setTimeout> | null = null

  function categoryLabel(cat: string) {
    const labels: Record<string, string> = {
      carousel: t('views.theme_design.pageBuilder.componentPalette.ka5987d'),
      list: t('views.theme_design.pageBuilder.componentPalette.list'),
      layout: t('views.theme_design.pageBuilder.componentPalette.k5aefca'),
      rank: t('views.theme_design.pageBuilder.componentPalette.k31a76e'),
      chrome: t('views.theme_design.pageBuilder.componentPalette.k983661'),
      detail: t('views.common.detail'),
      play: t('views.theme_design.pageBuilder.componentPalette.kb85270'),
      member: t('views.theme_design.pageBuilder.componentPalette.member'),
      hero: t('views.theme_design.pageBuilder.componentPalette.k67f7f1'),
      content: t('views.theme_design.pageBuilder.componentPalette.content'),
      other: t('views.theme_design.pageBuilder.componentPalette.other'),
    }
    return labels[cat] || cat
  }

  function isSelectOnly(item: PbKitItem) {
    if (props.selectOnlyIds?.includes(item.id)) return true
    return false
  }

  const paletteItems = computed(() => {
    const allowed = props.allowedIds
    const allowedSet = allowed && allowed.length ? new Set(allowed) : null
    const selectOnly = new Set(props.selectOnlyIds || [])

    let list = props.kit.filter((k) => {
      if (allowedSet && !allowedSet.has(k.id)) return false
      // 默认可拖：palette !== false；或受控注入（palette_inject）且在白名单内
      if (k.palette === false) {
        return !!k.palette_inject || selectOnly.has(k.id)
      }
      return true
    })

    // 白名单含 select-only 但 kit 里 palette 可能为 true —— 仍展示
    if (!list.length && props.kit.length) {
      list = props.kit.filter((k) => k.palette !== false)
    }
    return list
  })

  const filtered = computed(() => {
    const q = query.value.trim().toLowerCase()
    if (!q) return paletteItems.value
    return paletteItems.value.filter(
      (k) => k.id.toLowerCase().includes(q) || k.name.toLowerCase().includes(q),
    )
  })

  const grouped = computed(() => {
    const map = new Map<string, PbKitItem[]>()
    for (const item of filtered.value) {
      const cat = item.category || 'other'
      if (!map.has(cat)) map.set(cat, [])
      map.get(cat)!.push(item)
    }
    return [...map.entries()]
      .sort(([a], [b]) => a.localeCompare(b))
      .map(([category, items]) => ({ category, items }))
  })

  function onItemClick(item: PbKitItem) {
    if (!isSelectOnly(item)) return
    emit('selectChrome', item.id)
  }

  function onDragStart(e: DragEvent, item: PbKitItem) {
    if (isSelectOnly(item)) {
      e.preventDefault()
      return
    }
    if (clearTimer) {
      clearTimeout(clearTimer)
      clearTimer = null
    }
    document.body.classList.add('pb-palette-dragging')
    e.dataTransfer?.setData('application/x-mac-pb-kit', item.id)
    e.dataTransfer?.setData('text/plain', item.id)
    if (e.dataTransfer) e.dataTransfer.effectAllowed = 'copy'
    emit('dragKit', item.id)
  }

  function onDragEnd() {
    document.body.classList.remove('pb-palette-dragging')
    // 等 drop 处理完再清空，避免 kitId 在插入前被清掉
    clearTimer = setTimeout(() => {
      emit('dragKit', null)
      clearTimer = null
    }, 0)
  }
</script>
