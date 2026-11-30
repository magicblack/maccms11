<template>
  <div v-if="groups && Object.keys(groups).length" class="td-pb-page-picker" data-testid="pb-page-picker">
    <button
      type="button"
      class="td-pb-page-picker__btn"
      :aria-expanded="open ? 'true' : 'false'"
      aria-haspopup="listbox"
      @click.stop="open = !open"
    >
      <span class="td-pb-page-picker__label">{{ currentLabel }}</span>
      <svg class="td-pb-page-picker__chev" width="12" height="12" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
        <path d="M4 6l4 4 4-4" />
      </svg>
    </button>
    <div v-show="open" class="td-pb-page-picker__panel" role="listbox">
      <div v-for="(items, group) in groups" :key="group" class="td-pb-page-picker__group">
        <div class="td-pb-page-picker__group-title">{{ group }}</div>
        <button
          v-for="item in items"
          :key="item.route"
          type="button"
          class="td-pb-page-picker__item"
          :class="{ 'is-active': item.route === route }"
          role="option"
          @click="pick(item.route)"
        >
          {{ item.label }}
        </button>
      </div>
    </div>
  </div>
</template>

<script lang="ts" setup>
  import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'

  export type PbPagePickerItem = { route: string; label: string; page_type?: string }
  export type PbPagePickerGroups = Record<string, PbPagePickerItem[]>

  const props = defineProps<{
    route: string
    groups: PbPagePickerGroups
  }>()

  const emit = defineEmits<{ change: [route: string] }>()

  const open = ref(false)

  const currentLabel = computed(() => {
    for (const items of Object.values(props.groups)) {
      const hit = items.find((i) => i.route === props.route)
      if (hit) return hit.label
    }
    return props.route
  })

  function pick(next: string) {
    open.value = false
    if (next !== props.route) emit('change', next)
  }

  function onDocClick(e: MouseEvent) {
    const el = e.target as HTMLElement | null
    if (el?.closest('.td-pb-page-picker')) return
    open.value = false
  }

  function onKey(e: KeyboardEvent) {
    if (e.key === 'Escape') open.value = false
  }

  onMounted(() => {
    document.addEventListener('click', onDocClick)
    document.addEventListener('keydown', onKey)
  })
  onBeforeUnmount(() => {
    document.removeEventListener('click', onDocClick)
    document.removeEventListener('keydown', onKey)
  })

  watch(
    () => props.route,
    () => {
      open.value = false
    },
  )
</script>
