<template>
  <div class="td-cat-picker" data-testid="td-cat-picker">
    <a-space style="margin-bottom: 12px">
      <a-button size="small" @click="selectAll">{{ $t('views.theme_design.design.steps.navbarStep.checkAll') }}</a-button>
      <a-button size="small" @click="selectTops">{{ $t('views.theme_design.design.steps.navbarStep.checkTops') }}</a-button>
      <a-button size="small" @click="selectNone">{{ $t('views.theme_design.design.steps.navbarStep.checkNone') }}</a-button>
    </a-space>
    <div class="td-catpick">
      <div v-for="group in tree" :key="group.id" class="td-pick-group">
        <a-checkbox :checked="selectedSet.has(group.id)" @update:checked="(c: boolean) => toggle(group.id, c)">
          {{ group.name }}
        </a-checkbox>
        <div v-if="group.children?.length" class="td-pick-children">
          <a-checkbox
            v-for="child in group.children"
            :key="child.id"
            :checked="selectedSet.has(child.id)"
            @update:checked="(c: boolean) => toggle(child.id, c)"
          >
            {{ child.name }}
          </a-checkbox>
        </div>
      </div>
    </div>
    <div class="td-order-wrap">
      <div class="td-order-label">{{ $t('views.theme_design.design.steps.navbarStep.selectedOrder') }}</div>
      <div class="td-order" data-testid="td-cat-order">
        <span v-if="orderedIds.length === 0" class="td-order-empty">{{ $t('views.theme_design.design.steps.navbarStep.noneSelected') }}</span>
        <span
          v-for="id in orderedIds"
          :key="id"
          class="td-chip"
          :class="{ 'td-chip-drag': dragId === id }"
          draggable="true"
          @dragstart="onDragStart(id, $event)"
          @dragover.prevent="onDragOver(id, $event)"
          @dragend="onDragEnd"
        >
          <i class="td-chip-grip">⋮⋮</i>
          <span class="td-chip-t">{{ labelOf(id) }}</span>
          <i class="td-chip-x" @click.stop="toggle(id, false)">×</i>
        </span>
      </div>
    </div>
  </div>
</template>

<script lang="ts" setup>
  import { computed, ref, watch } from 'vue'

  defineOptions({ name: 'TdCatPicker' })

  export type TdCatNode = {
    id: number
    name: string
    mid?: number
    children?: TdCatNode[]
  }

  const props = defineProps<{
    tree: TdCatNode[]
    selected: number[]
  }>()

  const emit = defineEmits<{ update: [ids: number[]] }>()

  const orderedIds = ref<number[]>([])
  const dragId = ref<number | null>(null)

  const labelMap = computed(() => {
    const map = new Map<number, string>()
    for (const g of props.tree) {
      map.set(Number(g.id), g.name)
      for (const c of g.children || []) map.set(Number(c.id), c.name)
    }
    return map
  })

  const knownIds = computed(() => new Set(labelMap.value.keys()))

  const selectedSet = computed(() => new Set(orderedIds.value))

  function labelOf(id: number) {
    return labelMap.value.get(id) || String(id)
  }

  function emitOrder(ids: number[]) {
    const next = ids.filter((id) => knownIds.value.has(id))
    orderedIds.value = next
    emit('update', [...next])
  }

  function syncFromProps(ids: number[]) {
    const incoming = (ids || []).map(Number).filter((id) => knownIds.value.has(id))
    const same =
      incoming.length === orderedIds.value.length && incoming.every((id, i) => id === orderedIds.value[i])
    if (!same) orderedIds.value = incoming
  }

  watch(
    () => [props.selected, props.tree] as const,
    () => syncFromProps(props.selected),
    { immediate: true, deep: true },
  )

  function toggle(id: number, checked: boolean) {
    const nid = Number(id)
    if (checked) {
      if (orderedIds.value.includes(nid)) return
      emitOrder([...orderedIds.value, nid])
      return
    }
    emitOrder(orderedIds.value.filter((x) => x !== nid))
  }

  function allIds(): number[] {
    const ids: number[] = []
    for (const g of props.tree) {
      ids.push(Number(g.id))
      for (const c of g.children || []) ids.push(Number(c.id))
    }
    return ids
  }

  function selectAll() {
    emitOrder(allIds())
  }

  function selectTops() {
    emitOrder(props.tree.map((g) => Number(g.id)))
  }

  function selectNone() {
    emitOrder([])
  }

  function onDragStart(id: number, e: DragEvent) {
    dragId.value = id
    try {
      e.dataTransfer!.effectAllowed = 'move'
      e.dataTransfer!.setData('text/plain', String(id))
    } catch {
      /* ignore */
    }
  }

  function onDragOver(overId: number, e: DragEvent) {
    if (dragId.value == null || dragId.value === overId) return
    const list = [...orderedIds.value]
    const from = list.indexOf(dragId.value)
    const to = list.indexOf(overId)
    if (from < 0 || to < 0) return
    const el = e.currentTarget as HTMLElement
    const rect = el.getBoundingClientRect()
    const after = e.clientX - rect.left > rect.width / 2
    list.splice(from, 1)
    let insertAt = list.indexOf(overId)
    if (after) insertAt += 1
    list.splice(insertAt, 0, dragId.value)
    orderedIds.value = list
  }

  function onDragEnd() {
    dragId.value = null
    emitOrder(orderedIds.value)
  }
</script>
