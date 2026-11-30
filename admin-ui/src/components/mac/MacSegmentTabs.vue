<template>
  <nav
    ref="navRef"
    class="mac-segment-tabs"
    :class="{
      'mac-segment-tabs--end': align === 'end',
      'mac-segment-tabs--track': variant === 'track',
      'mac-segment-tabs--chip': variant === 'chip',
      'mac-segment-tabs--fit': fitContent && variant === 'track',
    }"
    :aria-label="resolvedAriaLabel"
  >
    <div
      v-if="variant === 'track'"
      class="mac-segment-tabs__indicator"
      :style="indicatorStyle"
      aria-hidden="true"
    />
    <button
      v-for="tab in tabs"
      :key="tab.id"
      type="button"
      class="mac-segment-tabs__btn"
      :class="{ 'is-active': tab.id === modelValue }"
      :data-tab-id="tab.id"
      @click="emit('update:modelValue', tab.id)"
    >
      {{ tab.label }}
    </button>
  </nav>
</template>

<script lang="ts" setup>
  import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
  import { useI18n } from '@/hooks/useI18n'

  export type SegmentTab = { id: string; label: string }

  defineOptions({ name: 'MacSegmentTabs' })

  const props = withDefaults(
    defineProps<{
      tabs: SegmentTab[]
      modelValue: string
      ariaLabel?: string
      align?: 'start' | 'end'
      /** track=顶部主分组滑块；chip=次级模块标签 */
      variant?: 'track' | 'chip'
      fitContent?: boolean
    }>(),
    {
      ariaLabel: '',
      align: 'start',
      variant: 'track',
      fitContent: true,
    },
  )

  const { t } = useI18n()

  const resolvedAriaLabel = computed(() => props.ariaLabel || t('components.panels.macSegmentTabs.defaultAriaLabel'))

  const emit = defineEmits<{
    'update:modelValue': [id: string]
  }>()

  const navRef = ref<HTMLElement | null>(null)
  const indicator = ref({ left: 0, width: 0, ready: false })

  const indicatorStyle = computed(() => ({
    transform: `translateX(${indicator.value.left}px)`,
    width: `${indicator.value.width}px`,
    opacity: indicator.value.ready ? 1 : 0,
  }))

  function syncIndicator() {
    if (props.variant !== 'track') return
    const nav = navRef.value
    if (!nav || !props.modelValue) {
      indicator.value.ready = false
      return
    }
    const btn = nav.querySelector<HTMLElement>(`[data-tab-id="${props.modelValue}"]`)
    if (!btn) {
      indicator.value.ready = false
      return
    }
    indicator.value = {
      left: btn.offsetLeft,
      width: btn.offsetWidth,
      ready: true,
    }
  }

  let resizeObserver: ResizeObserver | null = null

  onMounted(() => {
    nextTick(syncIndicator)
    window.addEventListener('resize', syncIndicator)
    const nav = navRef.value
    if (nav) {
      nav.addEventListener('scroll', syncIndicator, { passive: true })
      if (typeof ResizeObserver !== 'undefined') {
        resizeObserver = new ResizeObserver(() => syncIndicator())
        resizeObserver.observe(nav)
      }
    }
  })

  onBeforeUnmount(() => {
    window.removeEventListener('resize', syncIndicator)
    navRef.value?.removeEventListener('scroll', syncIndicator)
    resizeObserver?.disconnect()
  })

  watch(
    () => [props.modelValue, props.tabs],
    () => nextTick(syncIndicator),
    { deep: true },
  )
</script>

<style lang="less" scoped>
  @import '@/styles/mac-segment-tabs.less';
</style>
